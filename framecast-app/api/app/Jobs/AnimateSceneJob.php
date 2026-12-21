<?php

namespace App\Jobs;

use App\Events\GenerationProgressed;
use App\Models\Asset;
use App\Models\Scene;
use App\Services\CruiseControl\CruiseActionRunService;
use App\Services\Generation\Video\I2VAdapter;
use App\Services\Generation\Video\PredictionStillRunning;
use App\Services\Media\StorageService;
use App\Traits\TracksJobFailure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Image-to-video animation job (rung 4).
 *
 * Takes a scene's current still image, sends it to the chosen i2v model on Replicate,
 * polls until the clip is ready, downloads it into B2, and swaps the scene's visual
 * asset to the new video. Regenerating the image (existing flow) reverts.
 */
class AnimateSceneJob implements ShouldQueue
{
    use Queueable;
    use TracksJobFailure;

    public int $tries = 2;

    /** A clip still unfinished this long after its prediction started is cancelled and refunded. */
    public const MAX_PREDICTION_HOURS = 3;
    public int $timeout = 600; // i2v polls can run up to 6 min on premium

    public function __construct(
        public readonly int $sceneId,
        public readonly int $projectId,
        public readonly string $tier = 'quick',          // quick | balanced | premium | seedance_lite | seedance_pro | veo_fast | seedance_25
        public readonly int $durationSeconds = 6,        // 3–10
        public readonly ?string $motionPrompt = null,
        // Set by ReapStuckGenerationsJob to RESUME a prediction whose original
        // worker died mid-poll: skip creating a new prediction, re-attach to
        // this one, and run the normal download/finalize. No re-charge.
        public readonly ?string $resumePredictionId = null,
        // User-chosen quality (resolution for i2v / mode for Kling). Null =
        // the tier's default. Drives both the credit cost and the model input.
        // Kept LAST so existing positional callers (resume) are unaffected.
        public readonly ?string $quality = null,
        /**
         * Other scenes built on the SAME source still, which should receive
         * this very clip instead of paying to animate an identical image.
         *
         * Animating N scenes that share one image N times produces N copies of
         * the same video for N times the credits. Only valid for i2v — a
         * spokesperson clip is lip-synced to one scene's audio and can never
         * be shared.
         *
         * @var array<int>
         */
        public readonly array $shareWithSceneIds = [],
        /**
         * Still to animate, when it isn't simply the scene's current visual.
         *
         * Two cases: a RE-animate, where the scene's visual is already the
         * video from last time and the real source is the preserved original;
         * and a user-chosen image applied across scenes that have no still of
         * their own. Without this the job re-derived the source from
         * visual_asset_id and would hand a VIDEO to an image-to-video model.
         */
        public readonly ?int $sourceAssetId = null,
        // The still the clip ends on (a storyboard's end frame); only for tiers whose model takes one.
        public readonly ?int $endAssetId = null,
        // The editor ran ClipPrecheck before charging; anything else (the classic editor, Cruise, the API) is checked here.
        public readonly bool $prechecked = false,
        // How the clip uses images (owner, 2026-11-16): none (words alone) or reference (images it follows, not frames)
        // have no start frame; start / start_end as before. Null = read from the scene (a resume), else start.
        public readonly ?string $imageMode = null,
        public readonly array $referenceAssetIds = [],
        // The clip's own sound (Veo, Seedance 2.5; owner, 2026-11-17). Null = read from the scene (a resume).
        public readonly ?bool $withSound = null,
        // Beta: the narration Seedance 2.5 makes the referenced person speak (reference_audios).
        public readonly ?int $speakAudioAssetId = null,
        // The audio is a sample of the speaker's voice, not the dialogue: the lines come from the prompt. Null = the scene's.
        public readonly ?bool $voiceSample = null,
        // Several voice samples, one per speaker in the order the prompt names them (audio 1, audio 2). Null = the scene's.
        public readonly ?array $voiceSampleAssetIds = null,
    ) {
        $this->onQueue('visual');
    }

    public function handle(I2VAdapter $adapter): void
    {
        $scene = Scene::query()->with(['project'])->find($this->sceneId);
        if (! $scene) {
            return;
        }

        GenerationProgressed::dispatch($this->projectId, 'animation', 'processing', null, ['scene_id' => $this->sceneId]);

        // Mark animation as in-progress so the editor can show distinct loading state.
        // Cost is length- AND quality-based (resolution/mode); animation_cost is
        // what we'd refund if the user cancels.
        $quality = \App\Services\CreditService::videoQuality($this->tier, $this->quality);
        $withSound = $this->withSound ?? (bool) data_get($scene->image_generation_settings_json, 'animation_with_sound', false);
        // A spoken line on a model that speaks it (NativeSpeech): the clip says the line itself, so it is made with sound.
        $native = \App\Services\Generation\Video\NativeSpeech::speaks($scene, $this->tier);
        if ($native) $withSound = true;
        $cost = \App\Services\CreditService::animationCost($this->tier, $quality, $this->durationSeconds, $withSound);
        // A resume keeps what the first attempt charged and stamped: that is what a refund returns.
        $this->stampAnimationState($scene, $this->resumePredictionId ? [
            'animation_in_progress'   => true,
            'animation_last_error'    => null,
        ] : [
            'animation_in_progress'   => true,
            'animation_last_error'    => null,
            'animation_started_at'    => now()->toIso8601String(),
            'animation_tier'          => $this->tier,
            'animation_duration'      => $this->durationSeconds,
            'animation_quality'       => $quality,
            'animation_cost'          => $cost,
        ]);
        // Timed from now, however long it waited in the queue (QUEUE-REAP).
        \App\Support\SceneRun::started($scene, \App\Support\SceneRun::ANIMATION);

        // Charge up-front (reserve) here — the SINGLE billing point for EVERY
        // animation path (manual editor, Cruise, one-shot, chained). Animation
        // used to be charged only on the manual path, so Cruise/one-shot clips
        // — the priciest op, ~75% of spend — were generated for free. Resume
        // re-dispatches were already paid on the first attempt, so skip them.
        // Refunded in catch() on failure, so a failed clip is free and a retry
        // (tries=2) nets to exactly one charge.
        $charged = false;
        if (! $this->resumePredictionId) {
            $charged = app(\App\Services\CreditService::class)->deduct(
                (int) $scene->project->workspace_id,
                $cost,
                "animate:{$this->tier}",
                [
                    'project_id' => $this->projectId,
                    'scene_id'   => $this->sceneId,
                    'user_id'    => $scene->project->created_by_user_id,
                    // COGS by tier × quality × duration (10s = 2×).
                    'upstream_cost_usd' => \App\Services\CreditService::animationCogsUsd($this->tier, $quality, $this->durationSeconds, $withSound),
                    'metadata'   => ['tier' => $this->tier, 'duration_seconds' => $this->durationSeconds, 'quality' => $quality, 'with_sound' => $withSound],
                ],
            );
            if (! $charged) {
                $this->stampAnimationState($scene, [
                    'animation_in_progress' => false,
                    'animation_last_error'  => 'Not enough credits to animate this scene.',
                ]);
                GenerationProgressed::dispatch($this->projectId, 'animation', 'failed', 'Not enough credits to animate this scene.', ['scene_id' => $this->sceneId]);
                app(CruiseActionRunService::class)->markStageFailed($this->projectId, 'animation', 'Not enough credits to animate this scene.', $this->sceneId);

                return;
            }
        }

        try {
            $settings0 = $scene->image_generation_settings_json ?? [];
            $mode = $this->imageMode ?? (string) (data_get($settings0, 'animation_image_mode') ?: 'start');
            $noFrames = in_array($mode, ['none', 'reference'], true) && \App\Services\Generation\Video\ReplicateI2VAdapter::takesNoImage($this->tier);
            $refIds = $this->referenceAssetIds ?: (array) data_get($settings0, 'animation_reference_asset_ids', []);
            $references = $mode === 'reference' && $refIds ? Asset::query()->whereIn('id', $refIds)->get()->filter(fn ($a) => $a->storage_url)->values() : collect();
            $speakId = $this->speakAudioAssetId ?? (int) data_get($settings0, 'animation_speak_audio_asset_id', 0);
            $speakAudio = $speakId && $mode === 'reference' && $references->isNotEmpty() ? Asset::query()->find($speakId) : null;
            // HappyWan says the voiceover itself, every voice in it (a whole exchange in one clip): the clip is made with
            // sound, and that sound is the scene's. Its prompt already says who says what, so no single-line prompt.
            $saysTrack = $speakAudio && \App\Services\Generation\Video\NativeSpeech::applies($this->tier);
            if ($saysTrack) {
                $withSound = true;
                $native = false;
            }
            $sourceAsset = $noFrames ? null : ($this->sourceAssetId
                ? Asset::query()->find($this->sourceAssetId)
                : ($scene->visual_asset_id ? Asset::query()->find($scene->visual_asset_id) : null));
            if (! $noFrames && (! $sourceAsset || ! $sourceAsset->storage_url)) {
                throw new RuntimeException('Scene has no source image to animate.');
            }
            // Re-animate: the scene's visual is last run's video. Fall back to
            // the preserved original here rather than trusting every caller to
            // pass one — Cruise's animate tool and the retry path don't, and
            // handing a video to an image-to-video model fails at the provider.
            if ($sourceAsset && $this->isVideoAsset($sourceAsset)) {
                $originalId = (int) (data_get($scene->image_generation_settings_json, 'animation_original_image_asset_id') ?? 0);
                $original   = $originalId ? Asset::query()->find($originalId) : null;
                if ($original && $original->storage_url && ! $this->isVideoAsset($original)) {
                    $sourceAsset = $original;
                }
            }
            if ($sourceAsset && $this->isVideoAsset($sourceAsset)) {
                throw new RuntimeException('Animation needs a still image, but this scene has only a video.');
            }

            if ($this->resumePredictionId) {
                // Resume: re-attach to the prediction the dead worker (or our own wait) left running.
                $began = data_get($scene->image_generation_settings_json, 'animation_prediction_started_at');
                if ($began && \Carbon\Carbon::parse($began)->diffInMinutes(now()) > self::MAX_PREDICTION_HOURS * 60) {
                    if (method_exists($adapter, 'cancel')) $adapter->cancel($this->resumePredictionId);
                    throw new RuntimeException('The video model did not finish this clip in '.self::MAX_PREDICTION_HOURS.' hours, so we stopped it. You were not charged; try again or pick another model.');
                }
                $videoUrl = $adapter->pollExisting($this->resumePredictionId);
                if ($videoUrl === null) {
                    // Still cooking at Replicate — leave it in_progress; the
                    // next reaper sweep resumes again. Don't clear or fail.
                    return;
                }
                $result = [
                    'provider_key'     => $adapter->providerKey(),
                    'model_slug'       => 'resumed',
                    'video_url'        => $videoUrl,
                    'duration_seconds' => $this->durationSeconds,
                    'width'            => null,
                    'height'           => null,
                ];
            } else {
                $imageUrl = $sourceAsset ? $this->publicUrlFor($sourceAsset) : '';
                $endAsset = $sourceAsset && $this->endAssetId && \App\Services\Generation\Video\ReplicateI2VAdapter::takesEndFrame($this->tier)
                    ? Asset::query()->find($this->endAssetId) : null;

                // Send the chosen quality under the model's input name
                // ('resolution' for i2v, 'kling_mode' for premium/Kling).
                $qualityParam = \App\Services\CreditService::videoQualityParam($this->tier);
                $options = [
                    'aspect_ratio' => $scene->project->aspect_ratio ?? '9:16',
                    $qualityParam  => $quality,
                    'with_sound'   => $withSound,
                    // Persist the prediction id the instant Replicate hands
                    // it over, so a mid-poll worker death is resumable.
                    'on_prediction_created' => function (string $pid) use ($scene): void {
                        $this->stampAnimationState($scene, [
                            'animation_prediction_id'         => $pid,
                            'animation_prediction_started_at' => now()->toIso8601String(),
                            // A resume rebuilds the job from these, so siblings still get the clip.
                            'animation_share_with'            => $this->shareWithSceneIds,
                            'animation_refunded'              => false,
                        ]);
                    },
                ];
                $motion = $this->checkedPrompt($scene, $sourceAsset, $endAsset);
                // The voiceover the person speaks (Beta): through Replicate's file store, an audio link it can always read.
                // HappyWan is reached through OpenRouter, which cannot read Replicate's file store: it gets the stored file's link.
                if ($speakAudio) $options['reference_audio_url'] = \App\Services\Generation\Video\NativeSpeech::applies($this->tier)
                    ? $this->audioUrlFor($speakAudio) : \App\Services\Generation\ReplicateFiles::copy($speakAudio, 'scene voiceover');
                $sampleIds = array_map('intval', $this->voiceSampleAssetIds ?? (array) data_get($settings0, 'animation_voice_sample_asset_ids', []));
                $samples = count($sampleIds) > 1 && $saysTrack
                    ? Asset::query()->whereIn('id', $sampleIds)->get()->sortBy(fn ($a) => array_search((int) $a->id, $sampleIds, true))->values() : collect();
                if ($samples->count() > 1) $options['reference_audio_urls'] = $samples->map(fn ($a) => $this->audioUrlFor($a))->all();
                // The character says the line in the clip (NativeSpeech). In our voice by default: the line is voiced
                // first, if it is not yet, and sent as the clip's audio reference. Without it, the model picks a voice.
                if ($native) {
                    $ourVoice = ! $speakAudio && \App\Services\Generation\Video\NativeSpeech::voice($scene) === 'ours' ? $this->ourVoiceFor($scene) : null;
                    if ($ourVoice) $options['reference_audio_url'] = $this->audioUrlFor($ourVoice);
                    $motion = \App\Services\Generation\Video\NativeSpeech::prompt($scene, $motion, $ourVoice !== null || $speakAudio !== null);
                    $this->stampAnimationState($scene, ['spoken_by_clip' => $ourVoice ? 'ours' : 'model']);
                }
                // Pictures of named people: only they look like them; the boatman, sailors and crowd are other people.
                if ($references->isNotEmpty() && ! str_contains($motion, \App\Services\Generation\Image\ScenePrompt::EXTRAS_WITH_CAST)) {
                    $motion = rtrim($motion).' '.\App\Services\Generation\Image\ScenePrompt::EXTRAS_WITH_CAST;
                }
                if ($saysTrack) {
                    $motion = ($this->voiceSample ?? (bool) data_get($settings0, 'animation_voice_sample'))
                        ? \App\Services\Generation\Video\NativeSpeech::samplePrompt($motion, max(1, $samples->count()))
                        : \App\Services\Generation\Video\NativeSpeech::trackPrompt($motion);
                    $this->stampAnimationState($scene, ['spoken_by_clip' => 'ours']);
                }
                // A character's Seedance 2.5 clip goes as pencil drawings, which Seedance renders as real people instead of
                // declining the photoreal still (SeedanceSketch, owner 2026-12-15). Without a drawing it goes the usual way.
                $sketch = $sourceAsset && ! $endAsset && \App\Services\Generation\Video\SeedanceSketch::applies($scene, $this->tier, $mode)
                    ? app(\App\Services\Generation\Video\SeedanceSketch::class)->references($scene, $sourceAsset, (string) $options['aspect_ratio'])
                    : null;
                if ($sketch !== null) {
                    $this->stampAnimationState($scene, ['seedance_sketch' => $sketch['saved'], 'animation_route' => 'seedance_sketch']);
                    $result = $adapter->animate('', \App\Services\Generation\Video\SeedanceSketch::prompt($sketch['names'], $motion, (string) $scene->visual_prompt),
                        $this->tier, $this->durationSeconds, $options + ['sketch_references' => $sketch['refs']]);
                } else try {
                    $result = $adapter->animate($imageUrl, $motion, $this->tier, $this->durationSeconds,
                        $options + ($endAsset ? ['end_image_url' => $this->publicUrlFor($endAsset)] : [])
                        + ($references->isNotEmpty() ? ['reference_image_urls' => $references->map(fn ($a) => $this->publicUrlFor($a))->all()] : []));
                } catch (RuntimeException $e) {
                    // The provider could not fetch our image from storage (seen in production: a connection error to
                    // B2). Nothing was made or billed: hand it the image through its own file store and start once more.
                    if (! self::inputFetchFailed($e->getMessage())) throw $e;
                    $result = $adapter->animate($sourceAsset ? $this->providerCopy($sourceAsset) : '', $motion, $this->tier, $this->durationSeconds,
                        $options + ($endAsset ? ['end_image_url' => $this->providerCopy($endAsset)] : [])
                        + ($references->isNotEmpty() ? ['reference_image_urls' => $references->map(fn ($a) => $this->providerCopy($a))->all()] : []));
                }
            }

            // The user may have cancelled while Replicate was running. Bail before
            // downloading or swapping the asset — credits were already refunded by
            // the cancel endpoint.
            $freshSettings = $scene->fresh()->image_generation_settings_json ?? [];
            if (! empty($freshSettings['animation_cancel_requested'])) {
                return;
            }

            // Download the produced video from Replicate's CDN into our storage.
            // A pencil-sketch clip OpenRouter served only with our key was already downloaded to a temp file (SeedanceSketch).
            if (\App\Services\Generation\Video\OpenRouterVideoAdapter::isOwnDownload((string) $result['video_url'])) {
                $videoBytes = (string) file_get_contents((string) $result['video_url']);
                @unlink((string) $result['video_url']);
            } else {
                $videoBytes = Http::timeout(120)->get($result['video_url'])->body();
            }
            if ($videoBytes === '') {
                throw new RuntimeException('Replicate returned a video URL but the file was empty.');
            }

            $path = sprintf(
                'workspaces/%s/assets/i2v/%s.mp4',
                $scene->project->workspace_id,
                Str::uuid(),
            );
            $storageUrl = app(StorageService::class)->put($path, $videoBytes);

            $asset = Asset::query()->create([
                'workspace_id'       => $scene->project->workspace_id,
                'channel_id'         => $scene->project->channel_id,
                'asset_type'         => 'video',
                'title'              => "AI Animated — {$this->tier} — Scene {$scene->scene_order}",
                'description'        => $this->motionPrompt ?: 'i2v animation',
                'storage_url'        => $storageUrl,
                'thumbnail_url'      => $sourceAsset?->storage_url, // reuse source still as thumb (none for a clip from words)
                'duration_seconds'   => $result['duration_seconds'],
                'mime_type'          => 'video/mp4',
                'tags'               => array_values(array_filter(['ai_animated', $result['provider_key'], $this->tier, $withSound ? 'with_sound' : null, $native || ! empty($saysTrack) ? 'speaks_line' : null])),
                'source'             => 'ai_generated',
                'usage_count'        => 1,
                'status'             => 'active',
                'created_by_user_id' => $scene->project->created_by_user_id,
            ]);

            // Track the previous still so the user can revert. Only set if the current
            // asset is an image — re-animation should preserve the *first* original still,
            // not whatever video the last animation produced.
            $currentVisual   = $scene->visual_asset_id ? Asset::query()->find($scene->visual_asset_id) : null;
            $previousImageId = ($currentVisual && $currentVisual->asset_type === 'image')
                ? $currentVisual->getKey()
                : (($sourceAsset?->asset_type === 'image') ? $sourceAsset->getKey() : null);
            $existingOriginal = data_get($scene->image_generation_settings_json, 'animation_original_image_asset_id');
            $originalToStore = $existingOriginal ?: $previousImageId;

            // Swap the scene's visual to the new video. visual_type stays 'ai_image' so the
            // user can regenerate the still later via the existing flow — the asset_type
            // ('video') is what drives renderer + preview behaviour.
            // The scene's sound and length follow the clip (owner, 2026-11-17). A clip made with sound plays it: under the
            // narration, or as the scene's only sound when there is none. A clip speaking the voiceover keeps the
            // narration playing (the lips follow it). A scene without narration, or playing only the clip, runs as long
            // as the clip.
            $fill = ['visual_asset_id' => $asset->getKey()];
            $voice = $scene->voice_settings_json ?? [];
            // A scene with a line is narrated even when its voice is not made yet: stills chain their clips and voices
            // come after every still, so a clip with sound often lands first, and treating its scene as unvoiced set it to
            // play only the clip (owner, 2026-12-19: the line went missing from the export).
            $narrated = ! empty($voice['audio_asset_id']) || trim((string) $scene->script_text) !== '';
            // The clip says the line (or the whole voiceover, on HappyWan): its sound is the scene's sound, and our voice
            // track stays silent under it. A Seedance clip speaking the voiceover is silent: the narration plays.
            if (! empty($saysTrack) || $native) $voice['clip_sound'] = 'only';
            elseif (! empty($speakAudio)) $voice['clip_sound'] = 'off';
            elseif ($withSound) $voice['clip_sound'] = $narrated ? 'under' : 'only';
            if ((! $narrated || ($voice['clip_sound'] ?? 'off') === 'only') && \Illuminate\Support\Facades\Schema::hasColumn('scenes', 'duration_seconds')) {
                $fill['duration_seconds'] = (float) $result['duration_seconds'];
            }
            if ($voice !== ($scene->voice_settings_json ?? [])) $fill['voice_settings_json'] = $voice;
            $scene->forceFill($fill)->save();
            // Its words, for captions when the clip's own sound is the scene's voice.
            if ($withSound) rescue(fn () => \App\Jobs\TranscribeAssetJob::dispatch($asset->getKey())->onQueue('generation'), report: false);

            // Append to a capped history so users can compare past animations.
            $fresh = $scene->fresh();
            $history = data_get($fresh->image_generation_settings_json, 'animation_history', []);
            if (! is_array($history)) $history = [];
            array_unshift($history, [
                'asset_id'      => $asset->getKey(),
                'tier'          => $this->tier,
                'duration'      => $this->durationSeconds,
                'motion_prompt' => $this->motionPrompt,
                'completed_at'  => now()->toIso8601String(),
            ]);
            $history = array_slice($history, 0, 3); // keep last 3

            $this->stampAnimationState($fresh, [
                'animation_in_progress'             => false,
                'animation_last_error'              => null,
                'animation_completed_at'            => now()->toIso8601String(),
                'animation_video_asset_id'          => $asset->getKey(),
                'animation_original_image_asset_id' => $originalToStore,
                'animation_history'                 => $history,
                'animation_prediction_id'           => null, // done — nothing to resume
                'animation_still_rendering'         => false,
            ]);

            $this->shareClipWith($asset, $scene);

            // A spoken line: the character's mouth is synced to the scene's voice once both exist (LipSyncSceneJob). A clip
            // that says its line itself is left as made (LipSyncSceneJob::pending skips it).
            rescue(fn () => LipSyncSceneJob::maybeDispatch($scene), report: false);

            // A clip collected after the wait ran out lands while the user may be elsewhere: tell them.
            if ($this->resumePredictionId && data_get($scene->image_generation_settings_json, 'animation_still_rendering')) {
                rescue(fn () => app(\App\Services\Notification\NotificationService::class)->create(
                    (int) $scene->project->workspace_id,
                    'Your animated scene is ready',
                    'Scene '.$scene->scene_order.' of project #'.$this->projectId.' finished animating.',
                    'success',
                    $scene->project->created_by_user_id ? (int) $scene->project->created_by_user_id : null,
                    ['project_id' => $this->projectId, 'scene_id' => $this->sceneId],
                ), report: false);
            }

            // Multi-scene aware: count scenes with completed animation. Emit
            // 'processing' with done/total until all scenes finish; then
            // 'completed'. Keeps the progress page's animation stage honest
            // for one-shot multi-scene (otherwise it'd tick complete after
            // the first scene finishes animating).
            // NON-FATAL from here on. The clip is stored, assigned and stamped
            // successful — nothing below may flip this scene into "failed".
            // Observed in production: the completion broadcast threw (reverb
            // restarting mid-deploy), the catch treated it as an animation
            // failure, stamped a Pusher error onto a scene whose video had
            // landed, and REFUNDED the charge for work that was delivered.
            rescue(function (): void {
                $aniTotal = Scene::query()->where('project_id', $this->projectId)->count();
                $aniDone  = Scene::query()->where('project_id', $this->projectId)
                    ->whereRaw("(image_generation_settings_json->>'animation_video_asset_id') IS NOT NULL")
                    ->count();
                $aniStatus = ($aniDone >= $aniTotal) ? 'completed' : 'processing';
                GenerationProgressed::dispatch($this->projectId, 'animation', $aniStatus, null, [
                    'scene_id' => $this->sceneId,
                    'done'     => $aniDone,
                    'total'    => $aniTotal,
                ]);
            }, report: false);
            rescue(fn () => app(CruiseActionRunService::class)->markStageCompleted($this->projectId, 'animation', $this->sceneId), report: false);

            // Resume safety net: resumed runs never re-run TTS (which is what
            // normally flips status), so if this was the last in-flight piece,
            // mark the project ready — otherwise it stays 'generating' forever.
            rescue(fn () => app(\App\Services\Generation\PipelineStatusService::class)->maybeMarkReady($this->projectId));
        } catch (PredictionStillRunning $e) {
            // Slow, not failed: the provider is still making it. Keep the charge and the
            // prediction; the reaper re-attaches until it lands (or the ceiling cancels it).
            $this->stampAnimationState($scene->fresh() ?: $scene, [
                'animation_in_progress'   => true,
                'animation_prediction_id' => $e->predictionId,
                'animation_still_rendering' => true,
                'animation_last_error'    => null,
            ]);
            GenerationProgressed::dispatch($this->projectId, 'animation', 'processing', 'The video model is busy; this clip is still rendering and will appear here when it is done.', ['scene_id' => $this->sceneId, 'still_rendering' => true]);

            return;
        } catch (\Throwable $e) {
            // The clip failed — refund what we charged up-front so a failed
            // animation costs nothing. (On a retry the next attempt re-charges;
            // deduct + refund-on-fail nets to one charge on eventual success.)
            if ($charged) {
                app(\App\Services\CreditService::class)->refund(
                    (int) $scene->project->workspace_id,
                    $cost,
                    "animate:{$this->tier}",
                );
            } elseif ($this->resumePredictionId && ! data_get($scene->fresh()?->image_generation_settings_json, 'animation_refunded')) {
                // A resumed clip was paid for by the attempt that started it, which kept the
                // charge while the provider worked. It failed after all: refund it, once.
                $paid = (int) data_get($scene->image_generation_settings_json, 'animation_cost', 0);
                if ($paid > 0) {
                    app(\App\Services\CreditService::class)->refund((int) $scene->project->workspace_id, $paid, "animate:{$this->tier}");
                }
                $this->stampAnimationState($scene->fresh() ?: $scene, ['animation_refunded' => true]);
            }

            // Animation safety rejections from Replicate (Kling/Hailuo/Wan
            // each have their own content filters) get logged to
            // moderation_events the same way image gen rejections do.
            $msg = strtolower($e->getMessage());
            if (str_contains($msg, 'policy') || str_contains($msg, 'safety') || str_contains($msg, 'content') || str_contains($msg, 'nsfw')) {
                rescue(fn () => app(\App\Services\Moderation\ModerationService::class)->recordRejection(
                    $e->getMessage(),
                    [
                        'workspace_id' => $scene->project->workspace_id ?? null,
                        'user_id'      => $scene->project->created_by_user_id ?? null,
                        'project_id'   => $this->projectId,
                        'scene_id'     => $this->sceneId,
                        'operation'    => 'animate:' . ($this->tier ?? 'unknown'),
                        'prompt'       => $this->motionPrompt ?? null,
                        'reference_asset_id' => $scene->visual_asset_id,
                        'metadata'     => ['tier' => $this->tier ?? null],
                    ],
                ));
            }

            $this->stampAnimationState($scene->fresh() ?: $scene, [
                'animation_in_progress'     => false,
                'animation_last_error'      => mb_substr($e->getMessage(), 0, 1000),
                'animation_still_rendering' => false,
                'animation_prediction_id'   => null,
            ]);
            // Siblings waiting on this clip were locked by the caller and will
            // never get one. Release them here or they spin forever.
            $this->releaseSharedScenes(mb_substr($e->getMessage(), 0, 1000));
            GenerationProgressed::dispatch($this->projectId, 'animation', 'failed', $e->getMessage(), ['scene_id' => $this->sceneId]);
            app(CruiseActionRunService::class)->markStageFailed($this->projectId, 'animation', $e->getMessage(), $this->sceneId);
            // A failed clip is finished work too: with nothing else in flight the project leaves "generating". Only
            // the success path did this, so one failed animation left a project generating for good (2026-10-10).
            rescue(fn () => app(\App\Services\Generation\PipelineStatusService::class)->maybeMarkReady($this->projectId), report: false);
            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        app(\App\Services\UgcPassTakeService::class)->releaseProject($this->projectId);

        $this->recordFailureTrace($exception, 'scene', $this->sceneId, null, $this->projectId);
        // The charge was refused before anything started (the video's approved credits are spent): nothing runs at a
        // provider and nothing was billed, so the scene is freed with the reason, not left "animating" (2026-12-18).
        if ($exception instanceof \App\Services\Developer\OperationBudgetExceeded) {
            rescue(function () {
                $scene = Scene::query()->find($this->sceneId);
                if (! $scene) return;
                $why = "This video's approved credits don't cover this clip, so it was not made. You were not charged; animate the scene again to approve it.";
                $this->stampAnimationState($scene, ['animation_in_progress' => false, 'animation_last_error' => $why]);
                GenerationProgressed::dispatch($this->projectId, 'animation', 'failed', $why, ['scene_id' => $this->sceneId]);
            }, report: false);
        }
        // A job failed before it ran (its operation was fenced, retries ran out before a start) leaves its own scene
        // locked with nothing at a provider: free it with the reason (2026-12-21: scene 1782 sat "animating").
        rescue(function () use ($exception) {
            $scene = Scene::query()->find($this->sceneId);
            $g = $scene?->image_generation_settings_json ?? [];
            if (! $scene || ! data_get($g, 'animation_in_progress') || data_get($g, 'animation_prediction_id')) return;
            $why = 'This clip did not start, so you were not charged for it. Animate the scene again.';
            $this->stampAnimationState($scene, ['animation_in_progress' => false, 'animation_last_error' => data_get($g, 'animation_last_error') ?: $why]);
            GenerationProgressed::dispatch($this->projectId, 'animation', 'failed', $why, ['scene_id' => $this->sceneId]);
        }, report: false);
        // Covers the paths the catch block can't: retries exhausted, timeout,
        // worker killed. Without it a shared batch leaves scenes stuck
        // "animating" with no job left to finish them.
        $this->releaseSharedScenes(mb_substr($exception->getMessage(), 0, 1000));
        rescue(fn () => app(\App\Services\Generation\PipelineStatusService::class)->maybeMarkReady($this->projectId), report: false);
    }

    /** Clear the in_progress lock on scenes that were waiting on a shared clip. */
    private function releaseSharedScenes(string $error): void
    {
        if ($this->shareWithSceneIds === []) {
            return;
        }

        rescue(function () use ($error): void {
            Scene::query()
                ->whereIn('id', $this->shareWithSceneIds)
                ->where('project_id', $this->projectId)
                ->get()
                ->each(function (Scene $sibling) use ($error): void {
                    if ((int) $sibling->getKey() === $this->sceneId) {
                        return;
                    }
                    $this->stampAnimationState($sibling, [
                        'animation_in_progress' => false,
                        'animation_last_error'  => $error,
                    ]);
                    GenerationProgressed::dispatch($this->projectId, 'animation', 'failed', $error, ['scene_id' => $sibling->getKey()]);
                });
        }, report: false);
    }

    /**
     * Build a public, signed URL Replicate can fetch from.
     *
     * Replicate's i2v input validator sniffs the image format from the URL
     * path (extension), NOT from the response Content-Type header. So
     * `/media/assets/651` returns `Invalid image format ''` even though the
     * file is a valid PNG with the right MIME. We prefer the direct B2
     * public URL (which keeps the `.png` in the path) and only fall back to
     * the signed Laravel route when the asset is stored somewhere we can't
     * expose publicly.
     */
    /**
     * The motion prompt to buy with: as given when the editor already checked it, else after ClipPrecheck has looked at
     * it with the start (and end) frame. Frame problems are noted only; the user chose these pictures.
     */
    private function checkedPrompt(Scene $scene, ?Asset $start, ?Asset $end): string
    {
        $prompt = (string) $this->motionPrompt;
        if ($this->prechecked || trim($prompt) === '') return $prompt;
        $images = [];
        foreach ([[$start, 'start'], [$end, 'end']] as [$asset, $role]) {
            $bytes = $asset?->storage_url ? rescue(fn () => app(StorageService::class)->get((string) $asset->storage_url), null, false) : null;
            if (is_string($bytes) && $bytes !== '') $images[] = ['bytes' => $bytes, 'role' => $role];
        }

        return app(\App\Services\Generation\ClipPrecheck::class)->check($prompt, $images, 'editor', [
            'workspace_id' => (int) ($scene->project?->workspace_id ?? 0) ?: null, 'seconds' => $this->durationSeconds, 'ref' => 'scene:'.$scene->getKey(),
        ])['prompt'];
    }

    /**
     * The scene's voice, made now if it is not yet (stills chain their clips before the voices are made). Null when it
     * cannot be made: the clip then goes ahead with the model's own voice rather than failing.
     */
    private function ourVoiceFor(Scene $scene): ?Asset
    {
        $current = fn (): int => data_get($scene->voice_settings_json, 'is_outdated') ? 0 : (int) data_get($scene->voice_settings_json, 'audio_asset_id');
        if (! $current() || ! Asset::query()->whereKey($current())->exists()) {
            rescue(fn () => GenerateTTSJob::dispatchSync($this->projectId, [$scene->getKey()], false));
            $scene->refresh();
        }
        $asset = $current() ? Asset::query()->find($current()) : null;

        return $asset && $asset->storage_url ? $asset : null;
    }

    /** An audio file's link a provider can read: the stored file itself (its extension intact), else a signed link. */
    private function audioUrlFor(Asset $asset): string
    {
        $storage = app(StorageService::class);
        $raw = (string) $asset->storage_url;
        if ($storage->extractPath($raw) === null) return $raw;
        try {
            $url = $storage->url($raw);
            if (filter_var($url, FILTER_VALIDATE_URL)) return $url;
        } catch (\Throwable) {
        }

        return URL::temporarySignedRoute('media.assets.content', now()->addHours(2), ['assetId' => $asset->getKey()]);
    }

    private function publicUrlFor(Asset $asset): string
    {
        $storage = app(StorageService::class);
        $rawStorageUrl = (string) $asset->storage_url;

        // Already a plain HTTP URL → pass through.
        if ($storage->extractPath($rawStorageUrl) === null) {
            return $rawStorageUrl;
        }

        // Resolve to a public B2/MinIO URL with the original extension intact.
        try {
            $publicUrl = $storage->url($rawStorageUrl);
            if (filter_var($publicUrl, FILTER_VALIDATE_URL)
                && preg_match('/\.(png|jpe?g|webp)(\?|$)/i', $publicUrl)) {
                return $publicUrl;
            }
        } catch (\Throwable) {
            // Fall through to the signed-route fallback.
        }

        // Last resort: signed Laravel route. Replicate may reject if it
        // can't sniff the extension; that's the bug this function avoids
        // when the public URL path is available.
        return URL::temporarySignedRoute(
            'media.assets.content',
            now()->addHours(2),
            ['assetId' => $asset->getKey()],
        );
    }

    /**
     * Merge animation-related keys into the scene's image_generation_settings_json
     * without trampling unrelated keys.
     *
     * @param array<string,mixed> $delta
     */
    /**
     * Hand the finished clip to the sibling scenes that share its source still.
     *
     * They were locked as in_progress by the caller so the UI shows them
     * working; this is where that lock is released. Each keeps its OWN
     * animation_original_image_asset_id, so reverting stays per scene.
     */
    private function shareClipWith(Asset $asset, Scene $origin): void
    {
        if ($this->shareWithSceneIds === []) {
            return;
        }

        $siblings = Scene::query()
            ->whereIn('id', $this->shareWithSceneIds)
            ->where('project_id', $this->projectId)   // never cross a project
            ->get();

        foreach ($siblings as $sibling) {
            if ($sibling->getKey() === $origin->getKey()) {
                continue;
            }

            $existingOriginal = data_get($sibling->image_generation_settings_json, 'animation_original_image_asset_id');
            $currentAsset     = $sibling->visual_asset_id ? Asset::query()->find($sibling->visual_asset_id) : null;
            $ownStillId       = ($currentAsset && $currentAsset->asset_type === 'image') ? $currentAsset->getKey() : null;

            $sibling->forceFill(['visual_asset_id' => $asset->getKey()])->save();

            $this->stampAnimationState($sibling->fresh(), [
                'animation_in_progress'             => false,
                'animation_last_error'              => null,
                'animation_completed_at'            => now()->toIso8601String(),
                'animation_video_asset_id'          => $asset->getKey(),
                'animation_original_image_asset_id' => $existingOriginal ?: $ownStillId,
                'animation_prediction_id'           => null,
                // Recorded so the clip's provenance is visible rather than it
                // just appearing on a scene that was never animated.
                'animation_shared_from_scene_id'    => $origin->getKey(),
            ]);

            GenerationProgressed::dispatch($this->projectId, 'animation', 'completed', null, ['scene_id' => $sibling->getKey()]);
        }

        $asset->forceFill(['usage_count' => 1 + $siblings->count()])->save();
    }

    private function isVideoAsset(Asset $asset): bool
    {
        return $asset->asset_type === 'video'
            || str_starts_with((string) $asset->mime_type, 'video/');
    }

    /** A failure fetching the input image (a connection or download error naming our storage), not a model refusal. */
    public static function inputFetchFailed(string $message): bool
    {
        return (bool) preg_match('/(HTTPSConnectionPool|NewConnectionError|Max retries exceeded|failed to download|could not download|Failed to fetch|Read timed out).*?(backblazeb2|b2|\/media\/|storage|amazonaws|\.png|\.jpg|\.webp)|(backblazeb2|\/media\/assets).*?(timed out|connection|refused|404|403)/is', $message);
    }

    /** The source image uploaded to Replicate's own file store, for a model that could not fetch it from ours. */
    private function providerCopy(Asset $asset): string
    {
        return \App\Services\Generation\ReplicateFiles::copy($asset, 'scene image');
    }

    private function stampAnimationState(Scene $scene, array $delta): void
    {
        $settings = is_array($scene->image_generation_settings_json)
            ? $scene->image_generation_settings_json
            : [];
        foreach ($delta as $k => $v) {
            $settings[$k] = $v;
        }
        $scene->forceFill(['image_generation_settings_json' => $settings])->save();
    }
}
