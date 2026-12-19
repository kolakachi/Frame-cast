<?php

namespace App\Jobs;

use App\Events\GenerationProgressed;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Models\User;
use App\Services\CruiseControl\CruiseActionRunService;
use App\Services\Notification\NotificationService;
use App\Services\Generation\TTS\TTSAdapter;
use App\Services\Media\MediaTranscriptionService;
use App\Services\CreditService;
use App\Services\WorkspaceUsageService;
use App\Traits\TracksJobFailure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class GenerateTTSJob implements ShouldQueue, \App\Services\Developer\RepeatableAfterCharge
{
    use Queueable;
    use TracksJobFailure;

    public int $timeout = 900;

    public function __construct(
        public readonly int $projectId,
        /** @var array<int>|null */
        public readonly ?array $sceneIds = null,
        public readonly bool $shouldFinalizeProject = true,
    ) {
        $this->onQueue('generation');
    }

    public function handle(TTSAdapter $tts, NotificationService $notifications, MediaTranscriptionService $transcription, WorkspaceUsageService $usageService): void
    {
        GenerationProgressed::dispatch($this->projectId, 'tts', 'processing', null, $this->progressMeta());

        $project = Project::query()->find($this->projectId);

        if (! $project) {
            return;
        }

        $creator = $project->created_by_user_id
            ? User::query()->with('workspace')->find($project->created_by_user_id)
            : null;

        if ($creator && $usageService->hasReachedVoiceLimit($creator)) {
            $ctx = $usageService->voiceLimitContext($creator);
            if ($this->shouldFinalizeProject) {
                $project->forceFill(['status' => 'failed'])->save();
                $notifications->create(
                    (int) $project->workspace_id,
                    'Voice limit reached',
                    "Project #{$project->getKey()} could not generate voice audio — your workspace has used {$ctx['used']} of {$ctx['limit']} voice minutes on the {$ctx['plan']} plan.",
                    'error',
                    $creator ? (int) $creator->getKey() : null,
                    ['project_id' => $project->getKey(), 'limit_context' => $ctx],
                );
            }
            app(\App\Services\UgcPassTakeService::class)->releaseProject($this->projectId);
            $this->markVoiceError($project, "Voice limit reached for the current workspace plan.");
            GenerationProgressed::dispatch($this->projectId, 'tts', 'failed', 'Voice limit reached for the current workspace plan.', $this->progressMeta());
            app(CruiseActionRunService::class)->markStageFailed(
                $this->projectId,
                'tts',
                'Voice limit reached for the current workspace plan.',
                $this->singleSceneId(),
            );

            return;
        }

        $scenesQuery = Scene::query()
            ->where('project_id', $project->getKey())
            ->orderBy('scene_order');
        if (is_array($this->sceneIds) && $this->sceneIds !== []) {
            $scenesQuery->whereIn('id', $this->sceneIds);
        }
        $scenes = $scenesQuery->get();

        if ($scenes->isEmpty()) {
            // No voiceable scenes (e.g. a future voiceless one-shot, or a
            // scene-scoped re-record whose scenes were deleted). Still
            // finalize so the project doesn't strand at 'generating' on the
            // progress view — the status flip used to live ONLY past the
            // per-scene loop, which this early return skipped.
            $this->finalizeIfNeeded($project, $notifications);
            GenerationProgressed::dispatch($this->projectId, 'tts', 'completed', null, $this->progressMeta());
            return;
        }

        $total = $scenes->count();
        $done  = 0;

        foreach ($scenes as $scene) {
            // Silent UGC reactions have an independent headline, never a voice read.
            if (data_get($scene->image_generation_settings_json, 'ugc_kind') === 'reaction') {
                continue;
            }
            $existingVoiceSettings = $scene->voice_settings_json ?? [];
            $existingAudioAssetId = (int) data_get($existingVoiceSettings, 'audio_asset_id', 0);
            $voiceIsOutdated = (bool) data_get($existingVoiceSettings, 'is_outdated', false);

            if ($existingAudioAssetId > 0 && ! $voiceIsOutdated && Asset::query()->whereKey($existingAudioAssetId)->exists()) {
                continue;
            }

            // Gemini 3.1 Flash is the default engine — fall back to its default
            // voice when a scene has none set.
            $voiceId = (string) data_get($scene->voice_settings_json, 'voice_id', \App\Services\Generation\TTS\GeminiVoices::DEFAULT_VOICE);
            $speed = (float) data_get($scene->voice_settings_json, 'speed', 1.0);
            $provider = (string) data_get($scene->voice_settings_json, 'provider', '');
            $language = $project->primary_language ?: 'en';
            $sceneText = (string) ($scene->script_text ?: '');

            // A wordless scene (a silent text-led card) has nothing to
            // synthesise. Sending '' to the engine came back as a content
            // flag, failed the job, and marked the whole take failed.
            if (trim($sceneText) === '' || ! data_get($existingVoiceSettings, 'enabled', true)) {
                $done++;
                continue;
            }

            try {
                // Names said as saved (2026-10-28): the workspace's pronunciation list and any "say X as Y" in the
                // brief respell the spoken text only; the script and its captions keep the real spelling.
                $pronunciations ??= $this->pronunciations($project);
                $audio = $tts->synthesize($pronunciations ? \App\Services\Ugc\PronunciationMap::apply($sceneText, $pronunciations) : $sceneText, $language, $voiceId, $speed, [
                    // Engine routing + voice direction. The router falls back to
                    // inferring the engine from the voice id when provider is absent;
                    // voice_prompt is the Gemini delivery direction; clone_audio_url
                    // is the Chatterbox reference sample (zero-shot cloning).
                    'provider'        => $provider,
                    'voice_prompt'    => (string) data_get($scene->voice_settings_json, 'voice_prompt', ''),
                    'clone_audio_url' => $this->cloneAudioUrl((int) $project->workspace_id, $voiceId, $provider),
                    'usage_context' => [
                        'workspace_id' => $project->workspace_id,
                        'project_id' => $project->getKey(),
                        'user_id' => $project->created_by_user_id,
                        'scene_id' => $scene->getKey(),
                    ],
                ]);
            } catch (\App\Services\Generation\TTS\TtsRefused $refused) {
                // A refusal is final: the same words are refused again. Failing permanently (not throwing for a retry)
                // lets an API operation settle for the scenes already voiced and release the rest of its hold; a
                // throw after a charge fenced the whole operation with its credits held (2026-10-09, op …p0jyh2sc).
                $e = new \RuntimeException('Scene '.$scene->scene_order.': '.$refused->getMessage(), 0, $refused);
                if ($this->job) { $this->fail($e); return; }
                throw $e;
            }

            // Credit cost + COGS follow the engine that actually ran, reported
            // via provider_key (replicate:*chatterbox* = clone, replicate:*gemini*
            // = Gemini, else OpenAI).
            [$ttsCost, $ttsOp, $ttsCogs] = $this->ttsBilling((string) ($audio['provider_key'] ?? ''));
            // Engine label for the ledger metadata — mirrors ttsBilling's classification.
            $ttsEngine = str_contains((string) ($audio['provider_key'] ?? ''), 'chatterbox') ? 'chatterbox'
                : (str_contains((string) ($audio['provider_key'] ?? ''), 'gemini') ? 'gemini' : 'openai');

            $asset = null;

            DB::transaction(function () use ($project, $scene, $sceneText, $audio, $speed, $language, &$asset): void {
                $asset = Asset::query()->create([
                    'workspace_id' => $project->workspace_id,
                    'channel_id' => $project->channel_id,
                    'asset_type' => 'audio',
                    'title' => 'TTS audio for project '.$project->getKey().' scene '.$scene->scene_order,
                    'description' => mb_substr($sceneText, 0, 180),
                    'storage_url' => $audio['audio_url'],
                    'duration_seconds' => $audio['duration_seconds'],
                    'mime_type' => 'audio/mpeg',
                    'transcription_status' => 'queued',
                    'tags' => ['tts', $audio['provider_key']],
                    'metadata_json' => [
                        'caption_timing_status' => 'queued',
                    ],
                    'usage_count' => 1,
                    'status' => 'active',
                    'created_by_user_id' => $project->created_by_user_id,
                ]);

                $voiceSettings = $scene->voice_settings_json ?? [];
                $pk = (string) $audio['provider_key'];
                $voiceSettings['provider_key'] = $pk;
                $voiceSettings['provider'] = str_contains($pk, 'chatterbox')
                    ? 'replicate:chatterbox'
                    : (str_contains($pk, 'gemini') ? 'google' : 'openai');
                $voiceSettings['voice_id'] = $audio['provider_voice_id'];
                $voiceSettings['speed'] = $speed;
                $voiceSettings['language'] = $language;
                $voiceSettings['audio_asset_id'] = $asset->getKey();
                $voiceSettings['is_outdated'] = false;
                $voiceSettings['last_error'] = null;

                // If this scene is a talking spokesperson, its clip was
                // lip-synced to the OLD voice — the new audio no longer matches
                // the lips. Flag it outdated so the editor prompts a re-render.
                $imgSettings = $scene->image_generation_settings_json ?? [];
                if (
                    ($imgSettings['animation_tier'] ?? null) === 'spokesperson'
                    && ! empty($imgSettings['animation_video_asset_id'])
                    && (int) ($imgSettings['animation_source_audio_asset_id'] ?? 0) !== (int) $asset->getKey()
                ) {
                    $imgSettings['animation_outdated'] = true;
                    $scene->image_generation_settings_json = $imgSettings;
                }

                // A shot-list scene keeps the length it was written with, unless its line runs longer.
                $planned = (float) (($scene->image_generation_settings_json ?? [])['planned_duration'] ?? 0);
                $scene->forceFill([
                    // A scene playing only its clip's sound runs as long as the clip, whatever the narration's length.
                    'duration_seconds' => ($voiceSettings['clip_sound'] ?? 'off') === 'only' ? $scene->duration_seconds : max((float) $audio['duration_seconds'], $planned),
                    'voice_settings_json' => $voiceSettings,
                    'image_generation_settings_json' => $scene->image_generation_settings_json,
                    'status' => $this->shouldFinalizeProject ? $scene->status : 'edited',
                ])->save();
            });

            if ($asset) {
                // The spoken line is known exactly — it is what we just sent to
                // the voice model — so it, not the recogniser, decides the
                // caption text.
                $this->attachCaptionTiming($asset, $transcription, (string) $scene->script_text);
            }

            // One-shot spokesperson: voice is ready — fire the talking-video job
            // if the image is also ready (idempotent guard inside).
            rescue(fn () => \App\Jobs\GenerateTalkingVideoJob::maybeDispatchForScene($scene));
            // A spoken line whose clip is already made: sync the character's mouth to this voice (LipSyncSceneJob).
            rescue(fn () => \App\Jobs\LipSyncSceneJob::maybeDispatch($scene), report: false);

            app(CreditService::class)->deductQuietly(
                (int) $project->workspace_id,
                $ttsCost,
                $ttsOp,
                [
                    'project_id' => $project->getKey(),
                    'scene_id'   => $scene->getKey(),
                    'user_id'    => $project->created_by_user_id,
                    'upstream_cost_usd' => $ttsCogs,
                    'metadata'   => ['voice_id' => $voiceId, 'language' => $language, 'engine' => $ttsEngine],
                ],
            );
            $done++;
            GenerationProgressed::dispatch($this->projectId, 'tts', 'processing', null, [
                ...$this->progressMeta((int) $scene->getKey()),
                'done' => $done, 'total' => $total,
            ]);
        }

        $this->finalizeIfNeeded($project, $notifications);

        GenerationProgressed::dispatch($this->projectId, 'tts', 'completed', null, $this->progressMeta());
        if ($sceneId = $this->singleSceneId()) {
            app(CruiseActionRunService::class)->markStageCompleted($this->projectId, 'tts', $sceneId);
        }

        if ($this->shouldFinalizeProject && $project->series_id) {
            SummarizeEpisodeJob::dispatch($project->getKey());
        }
    }

    /**
     * Flip the project to ready_for_review and notify — the single place
     * that finalizes a one-shot/brief generation. Called both after the
     * per-scene voice loop AND on the no-voiceable-scenes early return, so
     * completion never depends on there being audio to generate. Idempotent:
     * re-running just re-saves the same status.
     */
    private function finalizeIfNeeded(Project $project, NotificationService $notifications): void
    {
        if (! $this->shouldFinalizeProject) {
            return;
        }

        DB::transaction(function () use ($project): void {
            $project->forceFill(['status' => 'ready_for_review'])->save();
        });

        // The narration's real length against the target window (2026-10-28). Nothing is trimmed to fit: a video that
        // runs long keeps all of its narration and says so, so the user can shorten it on purpose if they need to.
        try { $length = $this->lengthCheck($project); } catch (\Throwable) { $length = []; } // a note, never a reason to fail

        $notifications->create(
            (int) $project->workspace_id,
            'Generation complete',
            'Project #'.$project->getKey().' is ready for review.'.($length['note'] ?? ''),
            'success',
            $project->created_by_user_id ? (int) $project->created_by_user_id : null,
            [
                'project_id' => $project->getKey(),
                'status' => 'ready_for_review',
            ],
        );
    }

    /** written => spoken: the workspace's saved pronunciations, then any stated in the brief's own words. */
    private function pronunciations(Project $project): array
    {
        try {
            $saved = DB::table('create_pronunciations')->where('workspace_id', $project->workspace_id)->pluck('spoken', 'written')->all();
        } catch (\Throwable) {
            $saved = [];
        }
        $brief = \App\Services\Ugc\PronunciationMap::fromBrief((string) ($project->source_content_raw ?? ''));

        return array_filter(array_merge($saved, $brief), fn ($v, $k) => trim((string) $k) !== '' && trim((string) $v) !== '', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Total narration seconds against the target's window (a fifth under to a quarter over, ScenePacing::wordRange),
     * recorded on the project as length_check. Returns it, with a note for the user when it falls outside.
     *
     * @return array{target:int,seconds:float,within:bool,note?:string}|array{}
     */
    private function lengthCheck(Project $project): array
    {
        $target = (int) ($project->duration_target_seconds ?: 0);
        if ($target <= 0) return [];
        $ids = Scene::query()->where('project_id', $project->getKey())->get()
            ->map(fn (Scene $s) => (int) data_get($s->voice_settings_json, 'audio_asset_id'))->filter()->values()->all();
        if ($ids === []) return [];
        $seconds = round((float) Asset::query()->whereIn('id', $ids)->sum('duration_seconds'), 1);
        if ($seconds <= 0) return [];
        $within = $seconds >= $target * 0.8 && $seconds <= $target * 1.25;
        $check = ['target' => $target, 'seconds' => $seconds, 'within' => $within];
        if (! $within) {
            $check['note'] = $seconds > $target
                ? sprintf(' It runs about %d s, longer than the %d s asked for, because nothing was cut: shorten a scene in the editor if you need it tighter.', (int) round($seconds), $target)
                : sprintf(' It runs about %d s, shorter than the %d s asked for: add a scene in the editor if you want it longer.', (int) round($seconds), $target);
        }
        $project->forceFill(['visual_brief' => array_merge((array) ($project->refresh()->visual_brief ?? []), ['length_check' => array_diff_key($check, ['note' => 1])])])->save();

        return $check;
    }

    private function attachCaptionTiming(Asset $asset, MediaTranscriptionService $transcription, string $scriptText = ''): void
    {
        $asset->forceFill([
            'transcription_status' => 'processing',
            'metadata_json' => array_merge($asset->metadata_json ?? [], [
                'caption_timing_status' => 'processing',
            ]),
        ])->save();

        try {
            $result = $transcription->transcribeAssetWithTimestamps($asset);
            $words = $result['words'] ?? [];
            $segments = $result['segments'] ?? [];

            // Recognition is used for timing only. Rendering its words directly
            // let a dropped word vanish from the captions while the voice still
            // said it, and let an invented one appear that was never written.
            if (trim($scriptText) !== '') {
                $words = \App\Services\Media\CaptionAlignment::align(
                    $scriptText,
                    $words,
                    (float) ($asset->duration_seconds ?? 0),
                );
                // Segment text comes from the same recognition pass, so it can
                // disagree with the realigned words. The renderer prefers
                // words; drop segments rather than keep a second, wrong copy.
                $segments = [];
            }

            $metadata = array_merge($asset->metadata_json ?? [], [
                'transcription_provider' => $result['provider_key'],
                'transcription_model' => $result['model'],
                'transcribed_at' => now()->toIso8601String(),
                'caption_timing_status' => count($words) > 0 ? 'completed' : 'unavailable',
                'caption_timing' => [
                    'source' => $result['provider_key'],
                    'model' => $result['model'],
                    'words' => $words,
                    'segments' => $segments,
                    'generated_at' => now()->toIso8601String(),
                ],
            ]);

            $asset->forceFill([
                'transcript_text' => $result['transcript'],
                'transcription_status' => 'completed',
                'transcription_error' => null,
                'metadata_json' => $metadata,
            ])->save();
        } catch (Throwable $exception) {
            $asset->forceFill([
                'transcription_status' => 'failed',
                'transcription_error' => $exception->getMessage(),
                'metadata_json' => array_merge($asset->metadata_json ?? [], [
                    'caption_timing_status' => 'failed',
                    'caption_timing_error' => $exception->getMessage(),
                ]),
            ])->save();
        }
    }

    public function failed(\Throwable $exception): void
    {
        app(\App\Services\UgcPassTakeService::class)->releaseProject($this->projectId);

        $this->recordFailureTrace($exception, 'project', $this->projectId, null, $this->projectId);

        if ($this->shouldFinalizeProject) {
            Project::query()
                ->whereKey($this->projectId)
                ->update([
                    'status' => 'failed',
                ]);
        }

        $project = Project::query()->find($this->projectId);
        if ($project) {
            $this->markVoiceError($project, mb_substr($exception->getMessage(), 0, 500));
        }

        GenerationProgressed::dispatch($this->projectId, 'tts', 'failed', $exception->getMessage(), $this->progressMeta());
        app(CruiseActionRunService::class)->markStageFailed($this->projectId, 'tts', $exception->getMessage(), $this->singleSceneId());
    }

    /**
     * Resolve a cloned voice's reference sample to a Replicate-fetchable URL.
     * Chatterbox is zero-shot, so synthesis needs the sample every call. Returns
     * null for non-cloned voices (Gemini/OpenAI ignore it).
     *
     * @return string|null
     */
    private function cloneAudioUrl(int $workspaceId, string $voiceId, string $provider): ?string
    {
        if (! str_contains($provider, 'chatterbox') && ! str_starts_with(strtolower($voiceId), 'clone-')) {
            return null;
        }

        $profile = \App\Models\VoiceProfile::query()
            ->where('workspace_id', $workspaceId)
            ->where('provider_voice_key', $voiceId)
            ->where('is_cloned', true)
            ->first();
        if (! $profile || ! $profile->source_asset_id) {
            return null;
        }

        $sample = Asset::query()->find($profile->source_asset_id);
        if (! $sample || ! $sample->storage_url) {
            return null;
        }

        $storage = app(\App\Services\Media\StorageService::class);
        $raw = (string) $sample->storage_url;

        return $storage->extractPath($raw) !== null ? $storage->url($raw) : $raw;
    }

    /**
     * [credit cost, ledger op, COGS usd] for the engine that ran, keyed off the
     * adapter's provider_key.
     *
     * @return array{0:int,1:string,2:?float}
     */
    private function ttsBilling(string $providerKey): array
    {
        return CreditService::ttsBillingFor($providerKey);
    }

    /**
     * @return array<string, int>
     */
    private function progressMeta(?int $sceneId = null): array
    {
        $meta = [];
        $targetSceneId = $sceneId ?? $this->singleSceneId();
        if ($targetSceneId !== null) {
            $meta['scene_id'] = $targetSceneId;
        }

        return $meta;
    }

    private function singleSceneId(): ?int
    {
        if (! is_array($this->sceneIds) || count($this->sceneIds) !== 1) {
            return null;
        }

        return (int) $this->sceneIds[0];
    }

    private function markVoiceError(Project $project, string $error): void
    {
        $query = Scene::query()->where('project_id', $project->getKey());
        if (is_array($this->sceneIds) && $this->sceneIds !== []) {
            $query->whereIn('id', $this->sceneIds);
        }

        $query->get()->each(function (Scene $scene) use ($error): void {
            $voiceSettings = is_array($scene->voice_settings_json) ? $scene->voice_settings_json : [];
            $voiceSettings['last_error'] = $error;
            $scene->forceFill([
                'voice_settings_json' => $voiceSettings,
            ])->save();
        });
    }
}
