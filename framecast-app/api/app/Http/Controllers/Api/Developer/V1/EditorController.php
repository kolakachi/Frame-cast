<?php

namespace App\Http\Controllers\Api\Developer\V1;

use App\Http\Controllers\Api\V1\Project\ProjectController;
use App\Models\ApiQuote;
use App\Models\ExportJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\User;
use App\Services\CreditService;
use App\Services\Developer\EditOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Editing through the API: read a project, read what may be changed,
 * propose a set of changes against a revision, apply them with the
 * revision as a precondition, export.
 *
 * A proposal is a quote of kind "edit": it freezes the validated changes
 * and their summed cost and expires in 10 minutes; apply claims it like
 * any quote (in-flight cap, key cap, balance), refuses if the project has
 * changed since, then executes the changes one by one through the
 * dashboard's own controllers and reports each result, partial failures
 * included. Proposals are free.
 */
class EditorController extends DeveloperController
{
    use ClaimsQuotes;

    public function __construct(private readonly CreditService $credits)
    {
    }

    public function project(Request $request, int $videoId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) {
            return $this->fail('not_found', 'Video not found.', 404);
        }
        $show = EditOperations::run(fn () => app(ProjectController::class)->show(EditOperations::inner($request, [], 'GET'), $videoId));
        if ($show instanceof JsonResponse) {
            return $show;
        }
        $scenes = collect($show['scenes'] ?? [])->map(function (array $s) {
            $igs = (array) ($s['image_generation_settings_json'] ?? $s['image_generation_settings'] ?? []);
            $s['animation_history'] = array_values((array) ($igs['animation_history'] ?? []));
            $s['readiness'] = [
                'narration_stale' => (bool) (data_get($s, 'voice_settings_json.is_outdated') ?? data_get($s, 'voice_settings.is_outdated')),
                'animation_stale' => (bool) ($igs['animation_outdated'] ?? false),
                'has_script' => trim((string) ($s['script_text'] ?? '')) !== '',
                'has_visual' => ! empty($s['visual_asset_id']),
                'has_voice' => ! empty(data_get($s, 'voice_settings_json.audio_asset_id') ?? data_get($s, 'voice_settings.audio_asset_id')),
                'has_animation' => ! empty($igs['animation_video_asset_id']),
                'in_progress' => ! empty($igs['in_progress']) || ! empty($igs['animation_in_progress']),
                'last_error' => $igs['last_error'] ?? $igs['animation_last_error'] ?? null,
                'locked_fields' => $s['locked_fields_json'] ?? $s['locked_fields'] ?? [],
            ];

            return $s;
        })->values();

        $latest = ExportJob::query()->where('project_id', $project->getKey())->latest('id')->first();
        $freshness = null;
        if ($latest && $latest->status === 'completed') {
            $f = EditOperations::run(fn () => app(ProjectController::class)->exportFreshness(EditOperations::inner($request, [], 'GET'), $videoId, (int) $latest->getKey()));
            $freshness = $f instanceof JsonResponse ? null : $f;
        }

        return response()->json(['data' => [
            'revision' => self::revision($project),
            'whole_video' => self::wholeVideo($project),
            'project' => $show['project'] ?? [],
            'scenes' => $scenes,
            'hook_options' => $show['hook_options'] ?? [],
            // Cast whose reference picture fights the video's style (a 3D render in a realistic film).
            'warnings' => \App\Services\Generation\Image\StyleLeak::warnings($project),
            'latest_export' => $latest ? ['id' => $latest->getKey(), 'status' => $latest->status, 'aspect_ratio' => $latest->aspect_ratio, 'completed_at' => $latest->completed_at?->toIso8601String(), 'freshness' => $freshness] : null,
        ], 'meta' => []]);
    }

    public function schema(Request $request, int $videoId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) {
            return $this->fail('not_found', 'Video not found.', 404);
        }
        $whole = self::wholeVideo($project);
        $ops = [];
        foreach (EditOperations::catalogue() as $name => $meta) {
            $available = ! ($whole && $meta['scene']) && ! ($whole && in_array($name, ['reorder_scenes', 'add_scene', 'add_segments', 'rerecord_all', 'restyle_all', 'animate_all'], true));
            $ops[] = $meta + ['name' => $name, 'available' => $available, 'reason' => $available ? null : 'This take is a single generated video; its scenes cannot be edited. Revise it in its creation flow.'];
        }
        $ws = (int) $project->workspace_id;

        return response()->json(['data' => [
            'revision' => self::revision($project),
            'operations' => $ops,
            'scene_settings' => EditOperations::SCENE_SETTINGS,
            'settings_schema' => \App\Services\Developer\EditorSettings::discovery(),
            'enums' => [
                'aspect_ratios' => ['9:16', '1:1', '16:9'], 'rewrite_modes' => EditOperations::REWRITE_MODES, 'animate_tiers' => EditOperations::ANIMATE_TIERS,
                'visual_styles' => LookupController::visualStyles(),
                'caption_settings' => ['enabled', 'style_key', 'highlight_mode', 'position', 'font', 'highlight_color', 'color', 'size', 'preset_id', 'animation', 'highlight_style', 'panel_color', 'backdrop', 'ugc_headline'],
                'motion_settings' => ['effect', 'intensity', 'fit'],
            ],
            'plan' => [
                'tier' => $this->credits->planTier($ws),
                'custom_characters' => (bool) $this->credits->limitFor($ws, 'custom_characters'),
                'max_duration_seconds' => $this->credits->maxDurationSeconds($ws),
            ],
            'rules' => [
                'Proposals are free and expire in 10 minutes; apply needs the proposal id and the same revision.',
                'A scene with locked_fields refuses changes to those fields.',
                'Changing a script marks its narration stale; regenerate_voice re-records it.',
                'Exports are separate: export_video after applying; older exports are listed with freshness.',
            ],
        ], 'meta' => []]);
    }

    /**
     * Start planning a scene's segments (SegmentPlanner): free, a few a minute. The plan is ready in a minute or two;
     * read it with segmentPlan. Nothing is made until add_segments is proposed and applied.
     */
    public function planSegments(Request $request, int $videoId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) return $this->fail('not_found', 'Video not found.', 404);
        if (self::wholeVideo($project)) return $this->fail('whole_video_edit_unsupported', 'This take is a single generated video; scenes cannot be added.', 422);
        $input = $this->validated($request, [
            'script' => ['required', 'string', 'min:20', 'max:12000'],
            'cast' => ['nullable', 'array', 'max:8'],
            'cast.*.character_id' => ['required', 'integer'],
            'cast.*.voice_sample_asset_id' => ['nullable', 'integer'],
            'extras' => ['nullable', 'array', 'max:4'],
            'extras.*.key' => ['required', 'string', 'max:40'],
            'extras.*.asset_id' => ['required', 'integer'],
            'extras.*.text' => ['required', 'string', 'max:300'],
            'extras.*.kind' => ['nullable', 'in:group,place'],
            'look' => ['required', 'string', 'max:400'],
            'place' => ['nullable', 'string', 'max:600'],
            'light' => ['nullable', 'string', 'max:300'],
            'sound' => ['nullable', 'string', 'max:300'],
            'quality' => ['nullable', 'in:'.implode(',', array_keys(CreditService::VIDEO_PRICING[\App\Services\Developer\SegmentPlanner::TIER]['options'] ?? ['480p' => 1]))],
            'narrator_voice_id' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'revise_plan_id' => ['nullable', 'string', 'max:40'],
        ]);
        try {
            app(\App\Services\Developer\SegmentPlanner::class)->validate($project, $input);
        } catch (\InvalidArgumentException $e) {
            return $this->fail('validation_failed', $e->getMessage(), 422);
        }
        $limit = 'segment-plans:'.$project->workspace_id;
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($limit, 20)) {
            return $this->fail('rate_limited', 'Too many plans this hour; try again in '.\Illuminate\Support\Facades\RateLimiter::availableIn($limit).' s.', 429);
        }
        \Illuminate\Support\Facades\RateLimiter::hit($limit, 3600);
        $planId = \App\Services\Developer\SegmentPlanner::start($project, $input);

        return response()->json(['data' => ['plan_id' => $planId, 'status' => 'planning', 'next' => 'Read it with get_segment_plan in a minute or two.'], 'meta' => []], 202);
    }

    public function segmentPlan(Request $request, int $videoId, string $planId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) return $this->fail('not_found', 'Video not found.', 404);
        $plan = \App\Services\Developer\SegmentPlanner::find((int) $project->workspace_id, $planId);
        if (! $plan || (int) $plan['project_id'] !== (int) $project->getKey()) return $this->fail('plan_not_found', 'No such segment plan for this video (plans are kept a day).', 404);
        if (($plan['status'] ?? '') === 'planning' && ! empty($plan['started_at'])
            && \Illuminate\Support\Carbon::parse($plan['started_at'])->lt(now()->subMinutes(\App\Services\Developer\SegmentPlanner::STALE_MINUTES))) {
            $plan = ['status' => 'failed', 'error' => 'Planning stopped before it finished. Plan again.'] + $plan;
        }
        if (($plan['status'] ?? '') === 'ready') {
            // Prices as they are now.
            foreach ($plan['segments'] as &$s) $s['credits'] = \App\Services\Developer\SegmentPlanner::segmentPrice($s, (string) $plan['quality'], $plan['narrator_voice_id'] ?? null);
            unset($s);
            $plan['credits'] = array_sum(array_column($plan['segments'], 'credits'));
            $plan['next'] = $plan['line_fit']['ok']
                ? 'Show the user the segments, warnings and credits; on their yes, propose_edits with {op: "add_segments", plan_id} and apply it.'
                : 'The plan fails its line-fit check: plan_segments again with revise_plan_id and notes that fix the issues.';
        }

        return response()->json(['data' => $plan, 'meta' => []]);
    }

    public function propose(Request $request, int $videoId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $project = $this->find($request, $videoId);
        if (! $project) {
            return $this->fail('not_found', 'Video not found.', 404);
        }
        $input = $this->validated($request, [
            'revision' => ['required', 'string', 'max:64'],
            'changes' => ['required', 'array', 'min:1', 'max:30'],
            'changes.*.op' => ['required', 'in:'.implode(',', array_keys(EditOperations::catalogue()))],
        ]);
        if ($input['revision'] !== ($current = self::revision($project))
            && ! self::unchangedFor($project, $input['revision'], self::scopeOf((array) $request->input('changes')))) {
            return $this->fail('revision_conflict', 'The project changed since you read it. Read it again and propose against the current revision.', 409, ['current_revision' => $current]);
        }
        $whole = self::wholeVideo($project);
        $sceneIds = Scene::query()->where('project_id', $project->getKey())->pluck('id')->map(fn ($i) => (int) $i)->all();

        $validated = [];
        $total = 0;
        // The raw changes: validated() keeps only the keys it checked, and each
        // op's own inputs are validated per op below.
        foreach ((array) $request->input('changes') as $i => $change) {
            $op = $change['op'];
            $meta = EditOperations::catalogue()[$op];
            if ($whole && ($meta['scene'] || in_array($op, ['reorder_scenes', 'add_scene', 'add_segments', 'rerecord_all', 'restyle_all', 'animate_all'], true))) {
                return $this->fail('whole_video_edit_unsupported', "Change {$i} ({$op}): this take is a single generated video; scenes cannot be edited.", 422, ['change' => $i]);
            }
            $allowed = array_unique(array_map(fn ($key) => explode('.', $key)[0], array_keys(EditOperations::rules($op))));
            if ($unknown = array_diff(array_keys($change), ['op'], $allowed)) return $this->fail('validation_failed', 'Unknown operation inputs: '.implode(', ', $unknown), 422, ['change' => $i]);
            $v = Validator::make($change, EditOperations::rules($op));
            if ($v->fails()) {
                return $this->fail('validation_failed', "Change {$i} ({$op}): ".collect($v->errors()->all())->first(), 422, ['change' => $i, 'errors' => $v->errors()->toArray()]);
            }
            $c = $v->validated();
            if ($op === 'use_narration') {
                $audio = \App\Models\Asset::query()->whereKey($c['asset_id'])->where('workspace_id', $project->workspace_id)->where('asset_type', 'audio')->first();
                if (! $audio) return $this->fail('invalid_audio', 'Audio not found in this workspace.', 422);
                if ($c['mode'] === 'audio_and_script') {
                    if ($audio->transcription_status !== 'completed' || trim((string) $audio->transcript_text) === '') return $this->fail('transcription_not_ready', 'Wait for a completed, nonempty transcript or choose audio_only.', 422);
                    $c['transcript_text'] = $audio->transcript_text;
                }
            }
            if ($op === 'add_segments') {
                $plan = \App\Services\Developer\SegmentPlanner::find((int) $project->workspace_id, (string) $c['plan_id']);
                if (! $plan || (int) $plan['project_id'] !== (int) $project->getKey() || ($plan['status'] ?? '') !== 'ready') return $this->fail('plan_not_found', "Change {$i}: this segment plan is not ready, has expired or belongs to another video. Read it with get_segment_plan, or plan again.", 404, ['change' => $i]);
                if (! $plan['line_fit']['ok']) return $this->fail('line_fit_failed', "Change {$i}: the plan fails its line-fit check; plan again with notes that fix these.", 422, ['change' => $i, 'issues' => $plan['line_fit']['issues']]);
            }
            if ($op === 'swap_visual' && ! empty($c['visual_asset_id']) && ! empty($c['query'])) return $this->fail('validation_failed', 'Choose a library asset or a stock query, not both.', 422);
            if (! empty($c['scene_id']) && ! in_array((int) $c['scene_id'], $sceneIds, true)) {
                return $this->fail('invalid_scene', "Change {$i} ({$op}): scene {$c['scene_id']} is not in this video.", 422, ['change' => $i]);
            }
            if (! empty($c['line_scene_ids']) && array_diff(array_map('intval', $c['line_scene_ids']), $sceneIds)) {
                return $this->fail('invalid_scene', "Change {$i} ({$op}): line_scene_ids include scenes not in this video.", 422, ['change' => $i]);
            }
            if (! empty($c['scene_ids']) && array_diff(array_map('intval', $c['scene_ids']), $sceneIds)) {
                return $this->fail('invalid_scene', "Change {$i} ({$op}): scene_ids include scenes not in this video.", 422, ['change' => $i]);
            }
            if ($op === 'update_scene') {
                $unknown = array_diff(array_keys($c['settings']), EditOperations::SCENE_SETTINGS);
                if ($unknown) {
                    return $this->fail('validation_failed', "Change {$i}: unknown scene settings: ".implode(', ', $unknown), 422, ['change' => $i]);
                }
            }
            if ($op === 'update_scene' && ! empty($c['settings']['voice_profile_id']) && ! DB::table('voice_profiles')->where('id', $c['settings']['voice_profile_id'])->where('workspace_id', $project->workspace_id)->exists()) return $this->fail('invalid_voice_profile', 'Voice profile is not in this workspace.', 422);
            $settingsErrors = \App\Services\Developer\EditorSettings::validate($op === 'update_scene' ? $c['settings'] : ($op === 'update_project' ? $c : []));
            if ($settingsErrors) return $this->fail('validation_failed', 'Invalid or unsupported settings; consult settings_schema.', 422, ['errors' => $settingsErrors, 'change' => $i]);
            if (in_array($op, ['generate_image', 'restyle_all'], true)) {
                if (! empty($c['model_key']) && ! array_key_exists($c['model_key'], \App\Services\Generation\Image\ImageAdapterFactory::AVAILABLE)) return $this->fail('validation_failed', 'Unknown image model; use list_image_models.', 422);
            }
            if (in_array($op, ['animate', 'animate_all'], true)) {
                $qualities = array_keys(CreditService::VIDEO_PRICING[$c['tier']]['options'] ?? []);
                if (! empty($c['quality']) && ! in_array($c['quality'], $qualities, true)) return $this->fail('validation_failed', 'Invalid quality for tier; use settings_schema.animation.', 422);
                if (! empty($c['lipsync_engine']) && ($c['tier'] !== 'spokesperson' || ! array_key_exists($c['lipsync_engine'], (array) config('services.lipsync.engines')))) return $this->fail('validation_failed', 'Invalid lip-sync engine or tier.', 422);
            }
            $scene = ! empty($c['scene_id']) ? Scene::query()->find($c['scene_id']) : null;
            if ($scene) {
                $affected = match ($op) {
                    'update_scene' => array_keys($c['settings']),
                    'rewrite_scene' => ['script_text'],
                    'use_narration' => $c['mode'] === 'audio_and_script' ? ['voice_settings_json', 'script_text'] : ['voice_settings_json'],
                    'use_dialogue' => ['voice_settings_json'],
                    'clip_sound' => ['voice_settings_json'],
                    'regenerate_voice' => ['voice_settings_json', 'voice_profile_id'],
                    'generate_image', 'edit_image', 'swap_visual', 'animate', 'use_animation_history', 'revert_animation' => ['visual_asset_id', 'image_generation_settings_json'],
                    default => [],
                };
                if (array_intersect((array) $scene->locked_fields_json, $affected)) return $this->fail('scene_locked', 'Unlock the relevant fields in a separate approved edit first.', 422, ['scene_id' => $scene->id]);
            }
            if (isset(\App\Services\Developer\BulkEdits::CONTROLLERS[$op])) {
                if (count($request->input('changes')) !== 1) return $this->fail('bulk_requires_separate_proposal', 'Quote a bulk action on its own, after prior edits finish.', 422);
                if (\App\Services\Developer\OperationAccounting::enabled()) {
                    $priorQuotes = ApiQuote::query()->where('workspace_id', $project->workspace_id)->where(fn ($q) => $q->where('project_id', $project->id)->orWhere('payload_json->project_id', $project->id))->pluck('id');
                    if (DB::table('api_operations')->whereIn('quote_id', $priorQuotes)->whereIn('status', ['running', 'needs_attention'])->exists()) return $this->fail('previous_operation_unresolved', 'Wait for or reconcile prior work on this project before starting bulk work.', 409);
                }
                $preview = \App\Services\Developer\BulkEdits::preview($op, $request, $project, $c);
                if ($preview instanceof JsonResponse) return $preview;
                $c['preview'] = $preview;
            }
            $cost = EditOperations::price($op, $project, $scene, $c);
            if ($cost > 0 && $op !== 'regenerate_music') {
                foreach ($validated as $earlier) {
                    if (! isset($earlier['scene_id']) || ! isset($c['scene_id']) || (int) $earlier['scene_id'] === (int) $c['scene_id']) {
                        return $this->fail('dependent_changes_require_staging', 'Apply the earlier changes first, wait for their results, then read the project and quote this paid action again.', 422, ['change' => $i]);
                    }
                }
            }

            $total += $cost;
            $validated[] = ['op' => $op] + $c + ['credits_max' => $cost];
        }

        $quote = ApiQuote::query()->create([
            'id' => ApiQuote::newId(), 'workspace_id' => (int) $user->workspace_id, 'api_key_id' => $request->attributes->get('api_key_id'),
            'created_by_user_id' => $user->getKey(),
            // What the changes depend on, fingerprinted now: apply checks only that (scope), so a clip landing on another
            // scene does not refuse them (2026-12-20: thirty renders refused every proposal while they ran).
            'payload_json' => ['__kind' => 'edit', 'project_id' => $project->getKey(), 'revision' => $input['revision'], 'changes' => $validated,
                'scope_scenes' => $scope = self::scopeOf($validated), 'scope_fingerprint' => self::fingerprint($project, $scope)],
            'credits_min' => $total, 'credits_max' => $total, 'expires_at' => now()->addMinutes(ApiQuote::TTL_MINUTES),
        ]);
        $balance = $this->credits->balance((int) $user->workspace_id);

        return response()->json(['data' => [
            'proposal_id' => $quote->getKey(), 'revision' => $input['revision'], 'changes' => $validated,
            'credits' => ['max' => $total], 'balance' => $balance, 'can_afford' => $balance >= $total,
            'expires_at' => $quote->expires_at->toIso8601String(),
        ], 'meta' => []], 201);
    }

    public function apply(Request $request, int $videoId, string $proposalId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspaceId = (int) $user->workspace_id;
        $project = $this->find($request, $videoId);
        if (! $project) {
            return $this->fail('not_found', 'Video not found.', 404);
        }
        $input = $this->validated($request, ['idempotency_key' => ['nullable', 'string', 'max:128']]);
        $idempotencyKey = $this->idempotencyKeyFrom($request, $input) ?? $proposalId;

        $claim = $this->claimQuote($proposalId, $workspaceId, $idempotencyKey, $request->attributes->get('api_key_id'), 'edit', $this->credits, ['project_id' => $videoId]);
        if ($claim instanceof JsonResponse) {
            return $claim;
        }
        /** @var ApiQuote $quote */
        $quote = $claim['quote'];
        $f = $quote->payload_json;
        if (array_key_exists('replay', $claim)) {
            return response()->json(['data' => $f['result'] ?? ['applied' => [], 'revision' => self::revision($project)], 'meta' => []], 200);
        }
        // Changed since the proposal? Only what its changes depend on counts (scope); a proposal from before scopes
        // existed needs the whole video unchanged.
        $scoped = array_key_exists('scope_fingerprint', $f);
        $fingerprint = fn () => $scoped ? self::fingerprint($project, $f['scope_scenes'] ?? null) : self::revision($project);
        if ($scoped ? $f['scope_fingerprint'] !== $fingerprint() : $f['revision'] !== self::revision($project)) {
            $this->releaseQuote($quote);

            return $this->fail('revision_conflict', 'The project changed after this proposal was made. Read it again and propose again.', 409, ['current_revision' => self::revision($project)]);
        }

        $results = [];
        // The fingerprint is re-checked before every change, not only once
        // up front: a dashboard or worker write that lands between two of our
        // changes stops the rest (A4). Our own change moves the fingerprint,
        // so the expectation is refreshed after each one.
        $expected = $fingerprint();
        foreach ($f['changes'] as $i => $change) {
            $op = $change['op'];
            if ($fingerprint() !== $expected) {
                $results[] = ['index' => $i, 'op' => $op, 'ok' => false, 'status' => 409, 'error' => ['code' => 'revision_conflict', 'message' => 'The project changed while this proposal was being applied. Read it again and propose the remaining changes.']];
                $this->checkpoint($quote, $results, null);
                break;
            }
            $scene = isset($change['scene_id']) ? Scene::query()->find($change['scene_id']) : null;
            if (EditOperations::price($op, $project->fresh(), $scene, $change) > (int) ($change['credits_max'] ?? 0)) {
                $results[] = ['index' => $i, 'op' => $op, 'ok' => false, 'status' => 409, 'error' => ['code' => 'price_changed', 'message' => 'Read the current project and request a new quote before spending.']];
                $this->checkpoint($quote, $results, null);
                break;
            }
            $this->checkpoint($quote, $results, (int) $i);
            $out = EditOperations::execute($op, $request, $project, $change);
            if ($out instanceof JsonResponse) {
                $err = $out->getData(true)['error'] ?? [];
                $results[] = ['index' => $i, 'op' => $op, 'ok' => false, 'status' => $out->getStatusCode(), 'error' => ['code' => $err['code'] ?? 'refused', 'message' => $err['message'] ?? '']];
            } else {
                $results[] = ['index' => $i, 'op' => $op, 'ok' => true, 'result' => self::trim($out)];
            }
            $expected = $fingerprint();
            $this->checkpoint($quote, $results, null);
        }
        $this->checkpoint($quote, $results, null);
        $project = $project->fresh();
        $result = ['proposal_id' => $quote->getKey(), 'revision' => self::revision($project), 'applied' => $results,
            'failed' => count(array_filter($results, fn ($r) => ! $r['ok'])), 'next' => 'Read the project again for the new state; export_video when ready.'];
        $quote->forceFill(['project_id' => $project->getKey(), 'payload_json' => $quote->payload_json + ['result' => $result]])->save();

        return response()->json(['data' => $result, 'meta' => []], 200);
    }

    public function export(Request $request, int $videoId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) {
            return $this->fail('not_found', 'Video not found.', 404);
        }
        $input = $this->validated($request, [
            'aspect_ratios' => ['nullable', 'array', 'max:4'], 'aspect_ratios.*' => ['in:9:16,1:1,4:5,16:9'],
            'language' => ['nullable', 'string', 'max:16'], 'watermark_enabled' => ['nullable', 'boolean'],
        ]);
        $out = EditOperations::run(fn () => app(ProjectController::class)->export(EditOperations::inner($request, array_filter($input, fn ($v) => $v !== null)), $videoId));
        if ($out instanceof JsonResponse) {
            return $out;
        }
        $jobs = collect($out['export_jobs'] ?? [])->map(fn ($j) => ['id' => $j['id'], 'aspect_ratio' => $j['aspect_ratio'], 'status' => $j['status']])->values();

        return response()->json(['data' => ['exports' => $jobs, 'skipped_aspect_ratios' => $out['skipped_aspect_ratios'] ?? [], 'next' => 'Poll get_video_status; get_video_result returns the selected completed export only when fresh or explicitly accepted as stale.'], 'meta' => []], 202);
    }

    public function exports(Request $request, int $videoId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) {
            return $this->fail('not_found', 'Video not found.', 404);
        }
        $out = EditOperations::run(fn () => app(ProjectController::class)->exports(EditOperations::inner($request, [], 'GET'), $videoId));
        if ($out instanceof JsonResponse) {
            return $out;
        }

        return response()->json(['data' => ['exports' => collect($out['export_jobs'] ?? [])->map(function ($j) use ($project) {
            $export = ExportJob::query()->where('project_id', $project->id)->find($j['id']);
            return array_intersect_key($j, array_flip(['id', 'aspect_ratio', 'language', 'status', 'progress_percent', 'failure_reason', 'completed_at']))
                + ['source_fingerprint' => $export?->source_fingerprint,
                    'freshness' => $export ? app(\App\Services\Export\ExportFreshnessService::class)->check($project, $export) : null];
        })->values()], 'meta' => []]);
    }

    public function retryQuote(Request $request, int $videoId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) return $this->fail('not_found', 'Video not found.', 404);
        if ($project->status !== 'failed' || self::wholeVideo($project)) {
            return $this->fail('retry_unsupported', 'Only failed composable generation can use this retry. Quote specific scene edits or use the UGC creation flow otherwise.', 409);
        }
        if (\App\Services\Developer\OperationAccounting::enabled()) {
            $quoteIds = ApiQuote::query()->where('workspace_id', $project->workspace_id)->where(fn ($q) => $q->where('project_id', $project->id)->orWhere('payload_json->project_id', $project->id))->pluck('id');
            if (DB::table('api_operations')->whereIn('quote_id', $quoteIds)->whereIn('status', ['running', 'needs_attention'])->exists()) {
                return $this->fail('previous_operation_unresolved', 'Inspect and resolve the previous operation before authorizing a retry.', 409);
            }
        }
        $estimate = $this->credits->estimateProject(
            (string) ($project->source_type ?: 'prompt'), $project->source_content_raw,
            (string) ($project->visual_generation_mode ?: 'stock'), (string) ($project->ai_image_quality ?: 'medium'),
            (int) ($project->duration_target_seconds ?: 60), data_get($project->visual_brief, 'animate_tier'),
            data_get($project->visual_brief, 'animate_quality'), data_get($project->visual_brief, 'animation_pacing'),
            data_get($project->voice_settings_json, 'voice_id')
        );
        $max = (int) $estimate['credits_max'];
        $quote = ApiQuote::create(['id' => ApiQuote::newId(), 'workspace_id' => $project->workspace_id,
            'api_key_id' => $request->attributes->get('api_key_id'), 'created_by_user_id' => $request->user()->id,
            'payload_json' => ['__kind' => 'retry', 'project_id' => $project->id, 'revision' => self::revision($project)],
            'credits_min' => 0, 'credits_max' => $max, 'expires_at' => now()->addMinutes(ApiQuote::TTL_MINUTES)]);
        return response()->json(['data' => ['quote_id' => $quote->id, 'credits' => ['max' => $max],
            'expires_at' => $quote->expires_at->toIso8601String(), 'note' => 'Conservative full-generation ceiling; only actual successful charges are billed.']], 201);
    }

    public function retry(Request $request, int $videoId): JsonResponse
    {
        $project = $this->find($request, $videoId);
        if (! $project) {
            return $this->fail('not_found', 'Video not found.', 404);
        }
        $input = $this->validated($request, ['quote_id' => ['required', 'string', 'max:32'], 'idempotency_key' => ['nullable', 'string', 'max:128']]);
        $claim = $this->claimQuote($input['quote_id'], (int) $project->workspace_id,
            $this->idempotencyKeyFrom($request, $input) ?? $input['quote_id'], $request->attributes->get('api_key_id'),
            'retry', $this->credits, ['project_id' => $videoId]);
        if ($claim instanceof JsonResponse) return $claim;
        $quote = $claim['quote'];
        if (array_key_exists('replay', $claim)) return response()->json(['data' => $quote->payload_json['result'], 'meta' => []]);
        if (self::revision($project) !== $quote->payload_json['revision']) {
            $this->releaseQuote($quote);
            return $this->fail('revision_conflict', 'The project changed after retry was quoted.', 409);
        }
        $method = $project->status === 'failed' ? 'retryGeneration' : 'resumeFailed';
        $out = EditOperations::run(fn () => app(ProjectController::class)->{$method}(EditOperations::inner($request, []), $videoId));

        if ($out instanceof JsonResponse) { $this->releaseQuote($quote); return $out; }
        $result = ['retried' => true, 'via' => $method, 'quote_id' => $quote->id];
        $quote->forceFill(['project_id' => $videoId, 'payload_json' => $quote->payload_json + ['result' => $result]])->save();
        return response()->json(['data' => $result, 'meta' => []], 202);
    }

    // ── internals ─────────────────────────────────────────────────────────

    /**
     * The video's state as an edit sees it: settings and scenes without render bookkeeping (VOLATILE), so ten renders
     * ticking along do not refuse every proposal while they run (2026-12-20); a clip landing still moves it.
     */
    public static function revision(Project $project): string
    {
        $parts = self::parts($project, null);
        $revision = 'r_'.self::hashParts($parts);
        // Remembered so a proposal made against this revision later can be checked against only what it touches.
        Cache::put(self::revisionKey($project, $revision), $parts, now()->addHours(6));

        return $revision;
    }

    /**
     * Whether what the changes touch (the project's settings and their scenes) is the same now as at the given revision:
     * a render starting or a clip landing on another scene does not refuse a proposal (2026-12-21: starting one scene's
     * render refused the next scene's proposal). Changes that depend on the whole video (scope null) need the revision.
     */
    public static function unchangedFor(Project $project, string $revision, ?array $scope): bool
    {
        if ($scope === null) return false;
        $then = Cache::get(self::revisionKey($project, $revision));
        if (! is_array($then)) return false;
        $now = self::parts($project, null);
        if ($then['p'] !== $now['p']) return false;
        foreach ($scope as $id) {
            if (! isset($now['s'][$id]) || ($then['s'][$id] ?? null) !== $now['s'][$id]) return false;
        }

        return true;
    }

    private static function revisionKey(Project $project, string $revision): string
    {
        return 'editor:revision:'.$project->getKey().':'.$revision;
    }

    /** Render bookkeeping: progress, prediction ids, attempts, errors and times change while work runs, not what an edit
     *  depends on. */
    private const VOLATILE = '/(^|_)(in_progress|prediction_id|progress|refunded|cancel_requested|attempts?|last_error|regenerating|share_with|route|running_since|still_rendering|token)$|_at$/';

    /**
     * The scenes a proposal's changes depend on; null when any change depends on the whole video (adding, reordering,
     * bulk work over every scene, hooks).
     *
     * @return int[]|null
     */
    public static function scopeOf(array $changes): ?array
    {
        $ids = [];
        foreach ($changes as $c) {
            $own = array_merge(isset($c['scene_id']) ? [$c['scene_id']] : [], (array) ($c['scene_ids'] ?? []), (array) ($c['line_scene_ids'] ?? []));
            // Project settings, and new segments added after the rest, depend on no scene.
            if ($own === [] && ! in_array($c['op'] ?? '', ['update_project', 'add_segments'], true)) return null;
            array_push($ids, ...array_map('intval', $own));
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /** The project's settings and the given scenes (all when null), without render bookkeeping (VOLATILE). */
    public static function fingerprint(Project $project, ?array $sceneIds): string
    {
        return 'f_'.self::digest($project, $sceneIds);
    }

    private static function digest(Project $project, ?array $sceneIds): string
    {
        return self::hashParts(self::parts($project, $sceneIds));
    }

    /** @param array{p: string, s: array<int, string>} $parts */
    private static function hashParts(array $parts): string
    {
        // Scene order is kept (the list of [id, hash] pairs), so reordering moves the digest.
        $pairs = array_map(fn ($id, $h) => [$id, $h], array_keys($parts['s']), array_values($parts['s']));

        return substr(hash('sha256', json_encode([$parts['p'], $pairs], JSON_THROW_ON_ERROR)), 0, 48);
    }

    /**
     * The project's settings and each scene, hashed apart, without render bookkeeping (VOLATILE).
     *
     * @return array{p: string, s: array<int, string>}
     */
    private static function parts(Project $project, ?array $sceneIds): array
    {
        $strip = function (mixed $v) use (&$strip): mixed {
            if (! is_array($v)) return $v;
            $out = [];
            foreach ($v as $k => $x) {
                if (is_string($k) && preg_match(self::VOLATILE, $k)) continue;
                $x = $strip($x);
                // Empty and missing are the same: settings holding only bookkeeping were null before a render began.
                if (is_string($k) && ($x === null || $x === [])) continue;
                $out[$k] = $x;
            }
            if (! array_is_list($out)) ksort($out);

            return $out;
        };
        // Status, the generation tracker and the history pointer move as work runs and edits are recorded, not what an
        // edit depends on.
        $attrs = fn ($model) => $strip(array_diff_key($model->attributesToArray(), array_flip(['status', 'generation_status_json', 'current_revision_id'])));
        $hash = fn ($model) => hash('sha256', json_encode($attrs($model), JSON_THROW_ON_ERROR));
        $scenes = [];
        foreach (Scene::query()->where('project_id', $project->getKey())->when($sceneIds !== null, fn ($q) => $q->whereIn('id', $sceneIds))
            ->orderBy('scene_order')->orderBy('id')->get() as $scene) {
            $scenes[(int) $scene->getKey()] = $hash($scene);
        }

        return ['p' => $hash($project->fresh() ?? $project), 's' => $scenes];
    }

    public static function wholeVideo(Project $project): bool
    {
        return in_array(data_get($project->visual_brief, 'ugc_format'), ['one_shot', 'restyle'], true);
    }

    /** The video's edit history: what undo and redo would do next, and the latest edits with who made them. */
    public function history(Request $request, int $videoId): JsonResponse
    {
        if (! $this->find($request, $videoId)) return $this->fail('not_found', 'Video not found.', 404);
        return response()->json(['data' => \App\Services\Editor\EditHistory::status($videoId)]);
    }

    /** Undo the latest edit (by anyone). Free: no credits move and generated files are kept. */
    public function undo(Request $request, int $videoId): JsonResponse
    {
        return $this->historyStep($request, $videoId, 'undo');
    }

    public function redo(Request $request, int $videoId): JsonResponse
    {
        return $this->historyStep($request, $videoId, 'redo');
    }

    private function historyStep(Request $request, int $videoId, string $step): JsonResponse
    {
        if (! $this->find($request, $videoId)) return $this->fail('not_found', 'Video not found.', 404);
        try {
            $expect = $request->input('edit_id');
            $label = \App\Services\Editor\EditHistory::$step($videoId, is_scalar($expect) && ctype_digit((string) $expect) ? (int) $expect : null);
        } catch (\DomainException $e) {
            return $this->fail('history_unavailable', $e->getMessage(), 409);
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            return $this->fail('history_unavailable', 'That step could not be put back. Nothing was changed.', 409);
        }
        return response()->json(['data' => [($step === 'undo' ? 'undone' : 'redone') => $label] + \App\Services\Editor\EditHistory::status($videoId)]);
    }

    private function find(Request $request, int $videoId): ?Project
    {
        /** @var User $user */
        $user = $request->user();

        return Project::query()->whereKey($videoId)->where('workspace_id', $user->workspace_id)->first();
    }

    /** Keep results small: ids and status, not whole serialized scenes. */
    private static function trim(array $out): array
    {
        $keep = [];
        foreach ($out as $k => $v) {
            if (is_array($v) && isset($v['id'])) {
                $keep[$k] = array_intersect_key($v, array_flip(['id', 'status', 'scene_order', 'script_text', 'estimated_cost']));
            } elseif (in_array($k, ['scenes', 'skipped'], true) || ! is_array($v) || count($v) <= 8) {
                $keep[$k] = $v;
            }
        }

        return $keep;
    }
}
