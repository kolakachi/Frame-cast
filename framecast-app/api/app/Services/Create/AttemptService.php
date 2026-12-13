<?php

namespace App\Services\Create;

use App\Models\Workspace;
use App\Services\CreditService;
use App\Services\Developer\OperationAccounting;
use Illuminate\Support\Facades\{Context, DB};
use Illuminate\Support\Str;

/** Durable start before any external call. Replayed starts never grant execution. */
class AttemptService
{
    public function begin(string $runId, string $lease, string $key, string $kind, string $requestHash): array
    {
        return DB::transaction(function () use ($runId, $lease, $key, $kind, $requestHash) {
            $run = $this->leased($runId, $lease, false);
            abort_unless(Workspace::whereKey($run->workspace_id)->where('status', 'active')->exists(), 403);
            $old = DB::table('composition_attempts')->where('run_id', $runId)->where('attempt_key', $key)->first();
            if ($old) {
                abort_unless($old->kind === $kind && hash_equals($old->request_hash, $requestHash), 409, 'Attempt key already used for another request.');
                return ['id' => $old->id, 'may_execute' => false, 'status' => $old->status];
            }
            abort_unless(OperationAccounting::enabled(), 503, 'Operation accounting is required.');
            $input = json_decode($run->input_json, true);
            $policy = $input['execution_policy'][$kind] ?? null;
            abort_unless(is_array($policy), 422, 'This operation was not quoted.');
            $credits = $policy['credits']; $cost = $policy['cost_limit_microusd'];
            abort_unless(is_int($credits) && $credits >= 0 && is_int($cost) && $cost >= 0, 422);
            // A plan item is held at its own quoted price, which is the most it can be charged (PlanMediaService caps the
            // charge there), not at the dearest item in the catalogue: three Omni shots held at 330 each outgrew a 925
            // allowance and every retry stopped before collecting the clips (2026-11-01, ws 79).
            if ($kind === 'plan_media' && preg_match('/^plan-media-(\d+)$/D', $key, $m)
                && ($own = (int) ($input['plan_media'][(int) $m[1]]['credits'] ?? 0)) > 0) $credits = min($credits, $own);
            abort_unless(($input['mode'] === 'fixture' && $credits === 0 && $cost === 0 && $policy['provider'] === 'offline')
                || ($input['mode'] === 'agent' && PilotPolicy::enabled()), 503, 'Paid execution remains disabled.');
            abort_if(DB::table('composition_attempts')->where('run_id', $runId)->where('kind', $kind)->count() >= $policy['max_calls'], 409, 'Quoted attempt limit reached.');
            $pending = (int) DB::table('composition_attempts')->where('operation_id', $run->operation_id)->whereIn('status', ['started', 'unknown'])->sum('credit_limit');
            $op = DB::table('api_operations')->where('id', $run->operation_id)->lockForUpdate()->firstOrFail();
            abort_unless($op->status === 'running' && $op->workspace_id == $run->workspace_id, 409, 'Operation is not running.');
            // A build runs past its quote while the balance lasts (owner, 2026-11-10): the allowance grows to what this
            // call needs when the balance can hold it; when it cannot, the build stops with its last checked draft (402).
            if ($op->spent_credits + $pending + $credits > $op->authorized_credits)
                abort_unless(self::widen($op, $op->spent_credits + $pending + $credits), 402, 'Not enough credits left to continue.');
            $id = (string) Str::uuid();
            DB::table('composition_attempts')->insert(['id' => $id, 'run_id' => $runId, 'operation_id' => $run->operation_id,
                'attempt_key' => $key, 'request_hash' => $requestHash, 'kind' => $kind, 'provider' => $policy['provider'], 'model' => $policy['model'],
                'status' => 'started', 'credit_limit' => $credits, 'cost_limit_microusd' => $cost, 'created_at' => now(), 'updated_at' => now()]);
            // Existing accounting recovery must see this external dependency too.
            OperationAccounting::queued($run->operation_id, 'create-call-'.$id);
            return ['id' => $id, 'may_execute' => true, 'status' => 'started'];
        });
    }

    public function bindPrediction(string $runId, string $lease, string $id, string $prediction): void
    {
        DB::transaction(function () use ($runId,$lease,$id,$prediction) {
            // A call already under way may still report its id while the build is stopping.
            $this->leased($runId,$lease,false,true);
            $a=DB::table('composition_attempts')->where('run_id',$runId)->where('id',$id)->lockForUpdate()->firstOrFail();
            abort_unless($a->status==='started' && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$prediction),409);
            abort_if($a->prediction_id && $a->prediction_id!==$prediction,409,'Prediction already bound.');
            DB::table('composition_attempts')->where('id',$id)->update(['prediction_id'=>$prediction,'updated_at'=>now()]);
        });
    }

    public function settle(string $runId, string $lease, string $id, array $result, ?VerifiedAttemptReceipt $verified = null): array
    {
        $hash = hash('sha256', json_encode([$result['status'], $result['prediction_id'] ?? null, $result['cost_microusd'] ?? null]));
        return DB::transaction(function () use ($runId, $lease, $id, $result, $hash, $verified) {
            // Match CreditService's pool-before-operation lock order.
            $unlocked = DB::table('composition_runs')->where('id', $runId)->firstOrFail();
            $workspace = Workspace::findOrFail($unlocked->workspace_id);
            Workspace::whereIn('id', array_unique([$workspace->id, $workspace->parent_workspace_id ?: $workspace->id]))->orderBy('id')->lockForUpdate()->get();
            $run = $this->leased($runId, $lease, true);
            $attempt = DB::table('composition_attempts')->where('run_id', $runId)->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($attempt->result_hash) {
                abort_unless(hash_equals($attempt->result_hash, $hash), 409, 'A different receipt is already recorded.');
                return ['status' => $attempt->status, 'charged_credits' => (int) $attempt->charged_credits, 'cost_microusd'=>$attempt->cost_microusd===null?null:(int)$attempt->cost_microusd, 'prediction_id'=>$attempt->prediction_id, 'replayed' => true];
            }
            abort_unless(in_array($run->status, ['running', 'cancel_requested'], true) && now()->lessThan($run->lease_expires_at), 409, 'Settlement requires a current lease.');
            $status = $result['status'];
            $cost = $result['cost_microusd'] ?? null;
            abort_unless(in_array($status, ['succeeded', 'failed', 'unknown'], true), 422);
            // Known usage of any size: the hold is a placeholder, not a ceiling (owner, 2026-11-10).
            abort_unless($status === 'unknown' || (is_int($cost) && $cost >= 0), 422, 'Known usage must be a whole number of microdollars; otherwise report unknown.');
            $prediction = $result['prediction_id'] ?? $attempt->prediction_id;
            abort_if($attempt->prediction_id && $prediction !== $attempt->prediction_id,409,'Receipt prediction does not match the bound attempt.');
            if ($attempt->provider !== 'offline' && $status !== 'unknown') {
                abort_unless($verified && $verified->attemptId === $id && $verified->status === $status
                    && $verified->predictionId === $prediction && $verified->costMicrousd === $cost, 409, 'Verified provider state and billing evidence are required. Hold retained.');
            }
            // A call that never left (RD-30: no dispatch claim, prediction or saved response) has no provider ID to show; it
            // settles failed at zero. Without this its verified receipt was refused and the hold stayed open (ws 1, 2026-12-13).
            $neverSent = $status === 'failed' && $cost === 0 && empty($attempt->dispatched_at) && empty($attempt->prediction_id) && empty($attempt->provider_response_json);
            abort_unless($attempt->provider === 'offline' || $status === 'unknown' || $neverSent || (is_string($prediction) && strlen($prediction) > 0), 422, 'Provider receipt ID is required.');
            $credits = $verified && str_starts_with($verified->evidence,'pilot-tariff:') && in_array($attempt->kind,['agent','critic','plan_media'],true) ? min((int)$attempt->credit_limit,(int)ceil($cost/4000)) : ($status === 'unknown' ? 0 : (($status === 'succeeded' || $cost > 0) ? (int) $attempt->credit_limit : 0));
            // The builder and its reviewer at cost, the build rounded once (fair credits 2.1).
            if ($verified && str_starts_with($verified->evidence, 'pilot-tariff:') && in_array($attempt->kind, ['agent', 'critic'], true) && $status !== 'unknown')
                $credits = CostEstimate::buildCharge($runId, $id, (int) $cost, (int) $attempt->credit_limit);
            // A repair round corrects our own work after the final check blocked it: recorded at its cost, never charged (todo D).
            if (str_starts_with((string) $attempt->attempt_key, 'repair')) $credits = 0;
            // Released after 24 hours under review (CreditHolds): the user was told those credits came back, so a late
            // reconciliation records the provider's cost as ours and charges nothing.
            if (\App\Services\Developer\CreditHolds::marksExpiry()
                && DB::table('api_operations')->where('id', $run->operation_id)->whereNotNull('hold_expired_at')->exists()) $credits = 0;
            // Charged at real cost, which may be above the call's hold: the allowance grows to cover it, and a charge the
            // balance cannot pay is cut to what is left (WyvStudio covers the rest; the balance never goes below zero).
            if ($credits > 0) $credits = self::cover($run->operation_id, $credits);
            $previous = Context::getHidden(OperationAccounting::CONTEXT);
            try {
                Context::addHidden(OperationAccounting::CONTEXT, $run->operation_id);
                abort_unless(OperationAccounting::enabled() && app(CreditService::class)->deductQuietly((int) $run->workspace_id, $credits, 'create_'.$attempt->kind,
                    ['upstream_cost_usd' => $cost === null ? null : $cost / 1000000,
                        'metadata' => ['composition_run_id' => $runId, 'composition_attempt_id' => $id,'cost_evidence'=>$verified?->evidence]]), 409, 'Usage could not be settled. Hold retained.');
            } finally {
                Context::forgetHidden(OperationAccounting::CONTEXT);
                if ($previous !== null) Context::addHidden(OperationAccounting::CONTEXT, $previous);
            }
            DB::table('composition_attempts')->where('id', $id)->update(['status' => $status, 'cost_microusd' => $status === 'unknown' ? null : $cost,
                'charged_credits' => $credits, 'prediction_id' => $prediction, 'result_hash' => $hash, 'updated_at' => now()]);
            if ($status === 'unknown') {
                DB::table('composition_runs')->where('id', $runId)->update(['status' => 'needs_attention', 'stage' => 'Reconciling external work', 'updated_at' => now()]);
                DB::table('api_operations')->where('id', $run->operation_id)->update(['status' => 'needs_attention', 'updated_at' => now()]);
            } else {
                DB::table('api_operation_jobs')->where('id', 'create-call-'.$id)->update(['status' => $status === 'succeeded' ? 'completed' : 'failed', 'updated_at' => now()]);
            }
            return ['status' => $status, 'charged_credits' => $credits, 'cost_microusd'=>$status==='unknown'?null:$cost, 'prediction_id'=>$prediction, 'replayed' => false];
        });
    }

    /** What the pool can still hold for this operation: its balance less what its other operations hold. */
    private static function free(object $op): int
    {
        return Workspace::findOrFail($op->pool_workspace_id)->creditsBalance() - OperationAccounting::reserved((int) $op->pool_workspace_id, $op->id);
    }

    /** Grow a locked operation's allowance to $total when the balance can hold the unspent part. */
    private static function widen(object $op, int $total): bool
    {
        $need = $total - (int) $op->spent_credits;
        if ($need > self::free($op)) return false;
        DB::table('api_operations')->where('id', $op->id)->update(['authorized_credits' => $total,
            'reserved_credits' => max((int) $op->reserved_credits, $need), 'updated_at' => now()]);
        return true;
    }

    /** The part of a charge the balance can pay, with the operation's allowance grown to take it. Inside settle's locks. */
    private static function cover(string $operationId, int $credits): int
    {
        $op = DB::table('api_operations')->where('id', $operationId)->lockForUpdate()->firstOrFail();
        $credits = min($credits, max(0, self::free($op)));
        if ($op->spent_credits + $credits > $op->authorized_credits)
            DB::table('api_operations')->where('id', $op->id)->update(['authorized_credits' => $op->spent_credits + $credits,
                'reserved_credits' => max((int) $op->reserved_credits, $credits), 'updated_at' => now()]);
        return $credits;
    }

    private function leased(string $id, string $token, bool $settling, bool $stopping = false): object
    {
        $run = DB::table('composition_runs')->where('id', $id)->lockForUpdate()->firstOrFail();
        abort_unless($run->lease_hash && hash_equals($run->lease_hash, hash('sha256', $token)), 403);
        $live = $run->status === 'running' || ($stopping && $run->status === 'cancel_requested');
        abort_unless(($settling || ($live && now()->lessThan($run->lease_expires_at)))
            && \App\Services\Create\ConversationService::workspaceAllowed((int) $run->workspace_id), 409, 'Attempt lease is no longer current.');
        return $run;
    }

    public static function unresolved(string $runId): bool
    {
        return DB::table('composition_attempts')->where('run_id', $runId)->whereIn('status', ['started', 'unknown'])->exists();
    }
}
