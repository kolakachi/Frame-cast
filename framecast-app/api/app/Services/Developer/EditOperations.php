<?php

namespace App\Services\Developer;

use App\Http\Controllers\Api\V1\Project\ProjectController;
use App\Http\Controllers\Api\V1\Scene\SceneController;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Services\CreditService;
use App\Services\Generation\Image\ImageAdapterFactory;
use App\Services\Generation\TTS\GeminiVoices;
use App\Services\Generation\TTS\RoutingTTSAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The editor operations an assistant may propose, one entry each: the
 * inputs it takes, what it costs (the same arithmetic the dashboard
 * controllers use before they charge), whether it needs a scene, and how
 * it executes — always by delegating to the dashboard's own controller
 * method as the same user, so validation, locking, in-progress guards and
 * accounting are the editor's. This class prices and routes; it never
 * charges.
 */
class EditOperations
{
    public const SCENE_SETTINGS = [
        'label', 'script_text', 'duration_seconds', 'scene_type', 'visual_type', 'visual_asset_id', 'character_id', 'character_ids',
        'sound_asset_id', 'sound_settings_json', 'visual_prompt', 'transition_rule', 'voice_profile_id', 'voice_settings_json',
        'caption_settings_json', 'visual_style', 'custom_visual_style', 'motion_settings_json', 'image_generation_settings_json', 'locked_fields_json',
    ];

    public const REWRITE_MODES = ['shorten', 'expand', 'stronger_hook', 'more_punchy', 'more_educational', 'more_salesy', 'simplify', 'scarier', 'more_dramatic', 'more_documentary'];

    public const ANIMATE_TIERS = ['quick', 'balanced', 'premium', 'seedance_lite', 'seedance_pro', 'veo_fast', 'seedance_25', 'happywan', 'spokesperson'];

    /**
     * @return array<string, array{scene: bool, family: string, spends: bool, description: string, inputs: array<string, string>}>
     */
    public static function catalogue(): array
    {
        return [
            'update_scene' => ['scene' => true, 'family' => 'script_and_structure', 'spends' => false, 'description' => 'Change any scene setting: script, label, duration, visual type/asset/prompt/style, character, voice profile and settings, captions, sound, motion, transition.', 'inputs' => ['scene_id' => 'int', 'settings' => 'object of scene settings']],
            'reorder_scenes' => ['scene' => false, 'family' => 'script_and_structure', 'spends' => false, 'description' => 'Set the scene order.', 'inputs' => ['scene_ids' => 'int[] in the new order']],
            'add_scene' => ['scene' => false, 'family' => 'script_and_structure', 'spends' => false, 'description' => 'Insert a scene (after a scene, or at the end).', 'inputs' => ['after_scene_id' => 'int?', 'script_text' => 'string?', 'label' => 'string?', 'visual_type' => 'string?', 'visual_prompt' => 'string?', 'visual_style' => 'string?', 'duration_seconds' => 'int?', 'character_id' => 'int?', 'character_ids' => 'int[]? up to 3: everyone in the shot, each keeps their own sheet', 'visual_asset_id' => 'int?']],
            'duplicate_scene' => ['scene' => true, 'family' => 'script_and_structure', 'spends' => false, 'description' => 'Duplicate a scene after itself.', 'inputs' => ['scene_id' => 'int']],
            'rewrite_scene' => ['scene' => true, 'family' => 'script_and_structure', 'spends' => false, 'description' => 'DIRECT APPLY: generate and replace the script when the proposal is approved; no candidate preview. To review first, supply your reviewed text using update_scene.', 'inputs' => ['scene_id' => 'int', 'mode' => implode('|', self::REWRITE_MODES)]],
            'use_animation_history' => ['scene' => true, 'family' => 'visuals', 'spends' => false, 'description' => 'Restore an owned clip from this scene animation history without generation.', 'inputs' => ['scene_id' => 'int', 'asset_id' => 'int from animation_history']],
            'rerecord_all' => ['scene' => false, 'family' => 'bulk', 'spends' => true, 'description' => 'Re-record eligible scenes with their own voices; preview lists all costs and skips.', 'inputs' => ['scene_ids' => 'int[] optional; absent means all eligible']],
            'restyle_all' => ['scene' => false, 'family' => 'bulk', 'spends' => true, 'description' => 'Restyle eligible scenes using their own prompts. No shared prompt override.', 'inputs' => ['scene_ids' => 'int[]?', 'style' => 'visual style', 'model_key' => 'string?', 'custom_visual_style' => 'string?']],
            'animate_all' => ['scene' => false, 'family' => 'bulk', 'spends' => true, 'description' => 'Animate eligible scenes; identical source stills share one paid render except spokesperson.', 'inputs' => ['scene_ids' => 'int[]?', 'tier' => 'animation tier', 'source_asset_id' => 'int? replaces selected stills', 'quality' => 'tier option?', 'duration_seconds' => '2..30? (held to the model\'s own lengths)', 'motion_prompt' => 'string?', 'consent' => 'bool?']],
            'use_narration' => ['scene' => true, 'family' => 'narration', 'spends' => false, 'description' => 'Attach workspace audio. audio_only keeps script; audio_and_script requires completed transcription and freezes it in this proposal.', 'inputs' => ['scene_id' => 'int', 'asset_id' => 'int', 'mode' => 'audio_only|audio_and_script']],
            'use_dialogue' => ['scene' => true, 'family' => 'narration', 'spends' => false, 'description' => 'Make this scene\'s voiceover from other scenes\' lines, in speaking order: a dialogue track, every line in its own character\'s voice, for one clip that holds a whole exchange (animate with image_mode reference and speak_voiceover on HappyWan). Free: the voices are already made. The result gives each line\'s start and end second, to write the clip\'s cuts against.', 'inputs' => ['scene_id' => 'int, the scene the track goes on', 'line_scene_ids' => 'int[] 1..12, the scenes whose lines are said, in order; each needs its voice made', 'gap_seconds' => 'number? 0..2, the pause between lines (default 0.5)']],
            'regenerate_voice' => ['scene' => true, 'family' => 'narration', 'spends' => true, 'description' => 'Re-record the scene\'s narration with its current voice and script.', 'inputs' => ['scene_id' => 'int']],
            'swap_visual' => ['scene' => true, 'family' => 'visuals', 'spends' => false, 'description' => 'Replace the visual with a library asset, or search stock by query.', 'inputs' => ['scene_id' => 'int', 'visual_asset_id' => 'int?', 'query' => 'string?', 'visual_type' => 'string?']],
            'generate_image' => ['scene' => true, 'family' => 'visuals', 'spends' => true, 'description' => 'Generate an AI still from the scene\'s visual prompt (and character, if set).', 'inputs' => ['scene_id' => 'int', 'model_key' => 'string?', 'style' => 'string?', 'prompt_override' => 'string?']],
            'edit_image' => ['scene' => true, 'family' => 'visuals', 'spends' => true, 'description' => 'Edit the scene\'s image with an instruction.', 'inputs' => ['scene_id' => 'int', 'instruction' => 'string', 'model_key' => 'string?']],
            'add_segments' => ['scene' => false, 'family' => 'visuals', 'spends' => true, 'description' => 'Make a segment plan (plan_segments) into scenes, one per segment, each animated on HappyWan with its planned prompt, pictures and voice samples, and its narration voiced. Refused while the plan fails its line-fit check.', 'inputs' => ['plan_id' => 'string from plan_segments', 'after_scene_id' => 'int? insert after this scene (default: at the end)']],
            'animate' => ['scene' => true, 'family' => 'visuals', 'spends' => true, 'description' => 'Animate the scene\'s still into a motion clip (or a lip-synced spokesperson).', 'inputs' => ['scene_id' => 'int', 'tier' => implode('|', self::ANIMATE_TIERS), 'duration_seconds' => '2..30? (held to the model\'s own lengths)', 'motion_prompt' => 'string?', 'lipsync_engine' => 'string?', 'quality' => 'string?', 'with_sound' => 'bool? the clip makes its own sound (ambience, effects) on models that do; a spoken line on HappyWan always has it', 'image_mode' => 'start|none|reference? reference = made from pictures it keeps the people or place of (character sheets), no still', 'reference_asset_ids' => 'int[]? workspace images, with image_mode reference: up to 9 on HappyWan, 4 on the others', 'speak_voiceover' => 'bool? with image_mode reference on HappyWan or Seedance 2.5: the people say the scene\'s voiceover on screen, every voice in it (a whole exchange in one clip; write who says what, and the cut seconds, in motion_prompt)', 'voice_sample_asset_id' => 'int? an audio asset, 5 to 15 s of the speaker\'s voice, with image_mode reference on HappyWan: the people say the lines written in motion_prompt in that voice. Reuse the same sample in every take to keep a character\'s voice steady. Not with speak_voiceover', 'voice_sample_asset_ids' => 'int[]? 2..4 voice samples for a clip with several speakers, in the order motion_prompt names them (audio 1 = the first speaker named, audio 2 the second); each person says their lines in their own voice', 'consent' => 'bool?']],
            'cancel_animation' => ['scene' => true, 'family' => 'visuals', 'spends' => false, 'description' => 'Cancel an animation in progress.', 'inputs' => ['scene_id' => 'int']],
            'revert_animation' => ['scene' => true, 'family' => 'visuals', 'spends' => false, 'description' => 'Go back to the still.', 'inputs' => ['scene_id' => 'int']],
            'clip_sound' => ['scene' => true, 'family' => 'music_and_sound', 'spends' => false, 'description' => 'What a video scene plays: off = its voiceover only (the clip muted), under = the clip\'s own sound quietly under the voiceover, only = the clip\'s sound instead of the voiceover. off keeps a clip\'s picture with the exact voiceover when the clip re-spoke the lines.', 'inputs' => ['scene_id' => 'int', 'mode' => 'off|under|only']],
            'regenerate_music' => ['scene' => true, 'family' => 'music_and_sound', 'spends' => true, 'description' => 'Generate a new music bed for the scene from a mood.', 'inputs' => ['scene_id' => 'int', 'mood' => 'string', 'duration_seconds' => '3..30?']],
            'update_project' => ['scene' => false, 'family' => 'project_settings', 'spends' => false, 'description' => 'Change title, aspect ratio, channel, brand kit, music track and music settings.', 'inputs' => ['title' => 'string?', 'aspect_ratio' => '9:16|1:1|16:9?', 'channel_id' => 'int?', 'brand_kit_id' => 'int?', 'music_asset_id' => 'int?', 'music_settings_json' => 'object?']],
            'generate_hooks' => ['scene' => false, 'family' => 'project_settings', 'spends' => false, 'description' => 'Re-roll ranked hook options from the script.', 'inputs' => []],
        ];
    }

    /** @return array<string, array<int, mixed>> laravel rules for a change of this op */
    public static function rules(string $op): array
    {
        $sid = ['required', 'integer'];

        return match ($op) {
            'update_scene' => ['scene_id' => $sid, 'settings' => ['required', 'array', 'min:1']],
            'reorder_scenes' => ['scene_ids' => ['required', 'array', 'min:1'], 'scene_ids.*' => ['integer', 'distinct']],
            'add_scene' => ['after_scene_id' => ['nullable', 'integer'], 'script_text' => ['nullable', 'string', 'max:5000'], 'label' => ['nullable', 'string', 'max:120'], 'visual_type' => ['nullable', 'string', 'max:64'], 'visual_prompt' => ['nullable', 'string', 'max:2000'], 'visual_style' => ['nullable', 'string', 'max:64'], 'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:120'], 'character_id' => ['nullable', 'integer'], 'character_ids' => ['nullable', 'array', 'max:3'], 'character_ids.*' => ['integer', 'distinct'], 'visual_asset_id' => ['nullable', 'integer'], 'scene_type' => ['nullable', 'string', 'max:32']],
            'duplicate_scene', 'regenerate_voice', 'cancel_animation', 'revert_animation' => ['scene_id' => $sid],
            'clip_sound' => ['scene_id' => $sid, 'mode' => ['required', 'string', 'in:off,under,only']],
            'use_narration' => ['scene_id' => $sid, 'asset_id' => ['required', 'integer'], 'mode' => ['required', 'in:audio_only,audio_and_script']],
            'use_dialogue' => ['scene_id' => $sid, 'line_scene_ids' => ['required', 'array', 'min:1', 'max:12'], 'line_scene_ids.*' => ['integer'], 'gap_seconds' => ['nullable', 'numeric', 'min:0', 'max:2']],
            'use_animation_history' => ['scene_id' => $sid, 'asset_id' => ['required', 'integer']],
            'rerecord_all' => ['scene_ids' => ['sometimes', 'array'], 'scene_ids.*' => ['integer', 'distinct']],
            'restyle_all' => ['scene_ids' => ['sometimes', 'array'], 'scene_ids.*' => ['integer', 'distinct'], 'style' => ['required', 'string'], 'model_key' => ['nullable', 'string'], 'custom_visual_style' => ['nullable', 'string', 'max:500']],
            'animate_all' => array_diff_key(self::rules('animate'), ['scene_id' => true, 'lipsync_engine' => true, 'image_mode' => true, 'reference_asset_ids' => true, 'reference_asset_ids.*' => true, 'speak_voiceover' => true, 'voice_sample_asset_id' => true, 'voice_sample_asset_ids' => true, 'voice_sample_asset_ids.*' => true]) + ['motion_prompt' => ['nullable', 'string', 'max:1000']] + ['scene_ids' => ['sometimes', 'array'], 'scene_ids.*' => ['integer', 'distinct'], 'source_asset_id' => ['nullable', 'integer']],
            'rewrite_scene' => ['scene_id' => $sid, 'mode' => ['required', 'in:'.implode(',', self::REWRITE_MODES)]],
            'swap_visual' => ['scene_id' => $sid, 'visual_asset_id' => ['nullable', 'integer'], 'query' => ['nullable', 'string', 'max:200'], 'visual_type' => ['nullable', 'string', 'max:64']],
            'generate_image' => ['scene_id' => $sid, 'style' => ['nullable', 'string', 'max:64'], 'prompt_override' => ['nullable', 'string', 'max:1000'], 'model_key' => ['nullable', 'string', 'max:40']],
            'edit_image' => ['scene_id' => $sid, 'instruction' => ['required', 'string', 'max:2000'], 'model_key' => ['nullable', 'string', 'max:40']],
            'add_segments' => ['plan_id' => ['required', 'string', 'max:40'], 'after_scene_id' => ['nullable', 'integer']],
            'animate' => ['scene_id' => $sid, 'tier' => ['required', 'in:'.implode(',', self::ANIMATE_TIERS)], 'duration_seconds' => ['nullable', 'integer', 'min:2', 'max:30'], 'motion_prompt' => ['nullable', 'string', 'max:4000'], 'lipsync_engine' => ['nullable', 'string', 'max:32'], 'quality' => ['nullable', 'string', 'max:16'], 'with_sound' => ['nullable', 'boolean'], 'image_mode' => ['nullable', 'in:start,none,reference'], 'reference_asset_ids' => ['nullable', 'array', 'max:9'], 'reference_asset_ids.*' => ['integer'], 'speak_voiceover' => ['nullable', 'boolean'], 'voice_sample_asset_id' => ['nullable', 'integer'], 'voice_sample_asset_ids' => ['nullable', 'array', 'max:4'], 'voice_sample_asset_ids.*' => ['integer', 'distinct'], 'consent' => ['nullable', 'boolean']],
            'regenerate_music' => ['scene_id' => $sid, 'mood' => ['required', 'string', 'min:2', 'max:100'], 'duration_seconds' => ['nullable', 'integer', 'min:3', 'max:30']],
            'update_project' => ['title' => ['nullable', 'string', 'max:255'], 'aspect_ratio' => ['nullable', 'in:9:16,1:1,16:9'], 'channel_id' => ['nullable', 'integer'], 'brand_kit_id' => ['nullable', 'integer'], 'music_asset_id' => ['nullable', 'integer'], 'music_settings_json' => ['nullable', 'array']],
            'generate_hooks' => [],
            default => throw new \InvalidArgumentException("Unknown operation {$op}"),
        };
    }

    /** Credits this change will cost at most, the way the dashboard prices it before charging. */
    public static function price(string $op, Project $project, ?Scene $scene, array $c): int
    {
        return match ($op) {
            'rerecord_all', 'restyle_all', 'animate_all' => (int) ($c['preview']['total_cost'] ?? 0),
            'regenerate_voice' => CreditService::ttsCostForEngine(RoutingTTSAdapter::engineFor((string) data_get($scene?->voice_settings_json, 'voice_id', GeminiVoices::DEFAULT_VOICE), (array) ($scene?->voice_settings_json ?? [])))
                + self::spokenResync($scene, null),
            'generate_image' => app(ImageAdapterFactory::class)->generationCost($c['model_key'] ?? null, (bool) ($scene?->character_id && \App\Models\Character::query()->whereKey($scene->character_id)->where('workspace_id', $project->workspace_id)->whereNotNull('reference_asset_id')->exists())),
            'edit_image' => app(ImageAdapterFactory::class)->referenceGenerationCost(($c['model_key'] ?? null) ?: \App\Jobs\EditSceneImageJob::EDIT_MODEL),
            'animate' => (function () use ($c, $scene) {
                // The clip's real length on its model (HappyWan and Seedance take any second in their range, others 5 or
                // 10): pricing it as 5 or 10 under-quoted a 7 s HappyWan clip, and the job then refused it (2026-12-19).
                $seconds = \App\Services\Generation\Video\ReplicateI2VAdapter::lengthFor((string) $c['tier'], (int) ($c['duration_seconds'] ?? 5));
                // A clip saying the scene's voiceover runs at least as long as it (as the editor renders it).
                if (! empty($c['speak_voiceover'])) {
                    $audioId = data_get($scene?->voice_settings_json, 'audio_asset_id');
                    $spoken = (float) (($audioId ? Asset::query()->find($audioId)?->duration_seconds : null) ?: $scene?->duration_seconds ?: 0);
                    $seconds = \App\Services\Generation\Video\ReplicateI2VAdapter::lengthFor((string) $c['tier'], max(4, (int) ceil($spoken), (int) ($c['duration_seconds'] ?? 0)));
                }
                if ($c['tier'] === 'spokesperson') {
                    $audioId = data_get($scene?->voice_settings_json, 'audio_asset_id');
                    $audio = $audioId ? Asset::query()->find($audioId) : null;
                    $voiceoverSeconds = (float) ($audio?->duration_seconds ?: $scene?->duration_seconds ?: 8);

                    return (int) CreditService::spokespersonCost($voiceoverSeconds, $c['lipsync_engine'] ?? data_get($scene?->image_generation_settings_json, 'lipsync_engine'));
                }

                return CreditService::animationCost($c['tier'], CreditService::videoQuality($c['tier'], $c['quality'] ?? null), $seconds, (bool) ($c['with_sound'] ?? false))
                    + self::spokenResync($scene, (float) $seconds, (string) $c['tier']);
            })(),
            'add_segments' => SegmentPlanner::priceOf(SegmentPlanner::find((int) $project->workspace_id, (string) $c['plan_id']) ?? []),
            'regenerate_music' => CreditService::AI_MUSIC,
            // Making a line spoken lip-syncs the clip the scene already has.
            'update_scene' => data_get($c, 'settings.voice_settings_json.delivery') === 'spoken' && data_get($scene?->voice_settings_json, 'delivery') !== 'spoken'
                ? self::spokenResync($scene?->replicate()->forceFill(['voice_settings_json' => ['delivery' => 'spoken'] + (array) $scene->voice_settings_json]), null) : 0,
            default => 0,
        };
    }

    /**
     * A spoken scene's new voice or new clip is lip-synced again (LipSyncSceneJob), so its price includes that sync: for
     * the new clip's length, else the scene's. Nothing for narration, or before the scene has both a clip and a voice, or
     * for a clip from a model that says the line itself (NativeSpeech: never lip-synced).
     */
    private static function spokenResync(?Scene $scene, ?float $clipSeconds, ?string $tier = null): int
    {
        if (! $scene || data_get($scene->voice_settings_json, 'delivery') !== 'spoken') return 0;
        if ($tier !== null && \App\Services\Generation\Video\NativeSpeech::applies($tier)) return 0;
        if (! data_get($scene->voice_settings_json, 'audio_asset_id') && $clipSeconds === null) return 0;
        $visual = $scene->visual_asset_id ? Asset::query()->find($scene->visual_asset_id) : null;
        if ($tier === null && \App\Services\Generation\Video\NativeSpeech::madeSpeaking($visual)) return 0;
        if ($clipSeconds === null && (! $visual || $visual->asset_type !== 'video')) return 0;

        $audioId = (int) data_get($scene->voice_settings_json, 'audio_asset_id');
        $voiceSeconds = $audioId ? (float) (Asset::query()->find($audioId)?->duration_seconds ?? 0) : 0.0;

        return \App\Jobs\LipSyncSceneJob::cost(max((float) ($clipSeconds ?? $visual?->duration_seconds ?? 0), (float) $scene->duration_seconds, $voiceSeconds));
    }

    /**
     * Execute one validated change as this user. Returns the dashboard's
     * decoded `data`, or its error response untouched.
     *
     * @return array<string, mixed>|JsonResponse
     */
    public static function execute(string $op, Request $outer, Project $project, array $c): array|JsonResponse
    {
        $sceneController = fn () => app(SceneController::class);
        $projectController = fn () => app(ProjectController::class);
        $req = fn (array $payload, string $method = 'POST') => self::inner($outer, $payload, $method);
        $sid = (int) ($c['scene_id'] ?? 0);

        if (isset(BulkEdits::CONTROLLERS[$op])) return BulkEdits::execute($op, $outer, $project, $c);
        if ($op === 'add_segments') return self::addSegments($outer, $project, $c);

        return self::run(fn () => match ($op) {
            'use_narration' => $sceneController()->update($req(['voice_settings_json' => ['audio_asset_id' => $c['asset_id'], 'custom_audio' => true]] + ($c['mode'] === 'audio_and_script' ? ['script_text' => $c['transcript_text']] : []), 'PATCH'), $sid),
            'use_dialogue' => (function () use ($c, $project, $sceneController, $req, $sid) {
                $track = app(\App\Services\Generation\Video\DialogueTrack::class)->build($project, array_map('intval', $c['line_scene_ids']), (float) ($c['gap_seconds'] ?? 0.5));
                $response = $sceneController()->update($req(['voice_settings_json' => ['audio_asset_id' => $track['asset_id'], 'custom_audio' => true]], 'PATCH'), $sid);
                if ($response->getStatusCode() >= 400) return $response;
                $body = $response->getData(true);
                $body['data'] = (array) ($body['data'] ?? []) + ['dialogue' => $track];

                return response()->json($body, $response->getStatusCode());
            })(),
            'update_scene' => $sceneController()->update($req($c['settings'], 'PATCH'), $sid),
            'reorder_scenes' => $sceneController()->reorder($req(['project_id' => $project->getKey(), 'scene_ids' => $c['scene_ids']], 'PATCH')),
            'add_scene' => $sceneController()->store($req(array_filter(['project_id' => $project->getKey(), 'insert_after_scene_id' => $c['after_scene_id'] ?? null] + $c, fn ($v) => $v !== null))),
            'duplicate_scene' => $sceneController()->duplicate($req([]), $sid),
            'rewrite_scene' => $sceneController()->rewrite($req(['mode' => $c['mode'], 'apply' => true]), $sid, app(\App\Services\Generation\AI\AIGenerationAdapter::class)),
            'regenerate_voice' => $sceneController()->regenerateVoice($req([]), $sid, app(\App\Services\Generation\TTS\TTSAdapter::class), app(\App\Services\Media\MediaTranscriptionService::class)),
            'swap_visual' => ! empty($c['visual_asset_id'])
                ? $sceneController()->update($req(array_filter(['visual_asset_id' => $c['visual_asset_id'], 'visual_type' => $c['visual_type'] ?? null], fn ($v) => $v !== null), 'PATCH'), $sid)
                : $sceneController()->swapVisual($req(array_filter(['query' => $c['query'] ?? null, 'visual_type' => $c['visual_type'] ?? null], fn ($v) => $v !== null)), $sid, app(\App\Services\Generation\Visual\VisualProviderAdapter::class)),
            'generate_image' => $sceneController()->generateImage($req(array_filter(array_intersect_key($c, array_flip(['model_key', 'style', 'prompt_override'])), fn ($v) => $v !== null)), $sid),
            'edit_image' => $sceneController()->editImage($req(array_filter(['instruction' => $c['instruction'], 'model_key' => $c['model_key'] ?? null], fn ($v) => $v !== null)), $sid),
            'animate' => $sceneController()->animate($req(array_filter(array_intersect_key($c, array_flip(['tier', 'duration_seconds', 'motion_prompt', 'lipsync_engine', 'quality', 'with_sound', 'image_mode', 'reference_asset_ids', 'speak_voiceover', 'voice_sample_asset_id', 'voice_sample_asset_ids', 'consent'])), fn ($v) => $v !== null)), $sid),
            'cancel_animation' => $sceneController()->cancelAnimation($req([]), $sid),
            'use_animation_history' => $sceneController()->useAnimationFromHistory($req(['asset_id' => $c['asset_id']]), $sid),
            'revert_animation' => $sceneController()->revertAnimation($req([]), $sid),
            'clip_sound' => $sceneController()->clipSound($req(['mode' => $c['mode']]), $sid),
            'regenerate_music' => $sceneController()->regenerateMusic($req(array_filter(['mood' => $c['mood'], 'duration_seconds' => $c['duration_seconds'] ?? null], fn ($v) => $v !== null)), $sid),
            'update_project' => $projectController()->update($req(array_intersect_key($c, array_flip(['title', 'aspect_ratio', 'channel_id', 'brand_kit_id', 'music_asset_id', 'music_settings_json'])), 'PATCH'), $project->getKey()),
            'generate_hooks' => $projectController()->generateHooks($req([]), $project->getKey()),
            default => throw new \InvalidArgumentException("Unknown operation {$op}"),
        });
    }

    /**
     * A segment plan made into scenes: each segment becomes a scene (after the last one made), its narration is voiced,
     * and it is animated on HappyWan with the planned prompt, pictures and voice samples. A segment that fails says why;
     * the others go on.
     *
     * @return array<string, mixed>|JsonResponse
     */
    private static function addSegments(Request $outer, Project $project, array $c): array|JsonResponse
    {
        $plan = SegmentPlanner::find((int) $project->workspace_id, (string) $c['plan_id']);
        if (! $plan || (int) $plan['project_id'] !== (int) $project->getKey()) {
            return response()->json(['error' => ['code' => 'plan_not_found', 'message' => 'This segment plan has expired or belongs to another video. Plan again.']], 404);
        }
        $after = $c['after_scene_id'] ?? null;
        $made = [];
        foreach ($plan['segments'] as $s) {
            $row = ['index' => $s['index'], 'title' => $s['title']];
            $scene = self::execute('add_scene', $outer, $project, array_filter([
                'after_scene_id' => $after, 'label' => $s['title'] ?: 'Segment '.$s['index'], 'script_text' => $s['narration'],
                'visual_type' => 'ai_image', 'visual_prompt' => \Illuminate\Support\Str::limit($s['situation'], 1900, ''), 'duration_seconds' => (int) $s['duration'],
                'character_ids' => array_slice($s['character_ids'], 0, 3) ?: null,
            ], fn ($v) => $v !== null && $v !== ''));
            $sceneId = (int) data_get($scene, 'scene.id', data_get($scene, 'id', 0));
            if ($scene instanceof JsonResponse || ! $sceneId) {
                $made[] = $row + ['ok' => false, 'step' => 'add_scene', 'error' => $scene instanceof JsonResponse ? ($scene->getData(true)['error'] ?? []) : ['message' => 'No scene was made.']];
                continue;
            }
            $after = $sceneId;
            $row['scene_id'] = $sceneId;
            if ($s['narration']) {
                if (! empty($plan['narrator_voice_id'])) self::execute('update_scene', $outer, $project, ['scene_id' => $sceneId, 'settings' => ['voice_settings_json' => ['voice_id' => $plan['narrator_voice_id']]]]);
                $voice = self::execute('regenerate_voice', $outer, $project, ['scene_id' => $sceneId]);
                if ($voice instanceof JsonResponse) $row['voice_error'] = $voice->getData(true)['error'] ?? [];
            }
            $refs = (array) $s['reference_asset_ids'];
            $samples = (array) $s['voice_sample_asset_ids'];
            $clip = self::execute('animate', $outer, $project, array_filter([
                'scene_id' => $sceneId, 'tier' => SegmentPlanner::TIER, 'quality' => $plan['quality'], 'duration_seconds' => (int) $s['duration'],
                'motion_prompt' => $s['motion_prompt'], 'with_sound' => true, 'image_mode' => $refs ? 'reference' : 'none', 'reference_asset_ids' => $refs ?: null,
                'voice_sample_asset_id' => count($samples) === 1 ? $samples[0] : null, 'voice_sample_asset_ids' => count($samples) > 1 ? $samples : null,
            ], fn ($v) => $v !== null));
            $made[] = $row + ($clip instanceof JsonResponse
                ? ['ok' => false, 'step' => 'animate', 'error' => $clip->getData(true)['error'] ?? []]
                : ['ok' => true]);
        }
        if (! array_filter($made, fn ($m) => isset($m['scene_id']))) {
            return response()->json(['error' => ['code' => 'segments_failed', 'message' => 'No segment could be made.', 'context' => ['segments' => $made]]], 422);
        }

        return ['plan_id' => $plan['plan_id'], 'segments' => $made, 'animating' => count(array_filter($made, fn ($m) => $m['ok']))];
    }

    public static function inner(Request $outer, array $payload, string $method = 'POST'): Request
    {
        $inner = Request::create('/internal/editor', $method, $payload);
        $inner->headers->set('Accept', 'application/json');
        $inner->setUserResolver(fn () => $outer->user());
        $inner->attributes->set('api_key_id', $outer->attributes->get('api_key_id'));
        $inner->attributes->set('auth_session_id', $outer->attributes->get('auth_session_id'));

        return $inner;
    }

    /** @return array<string, mixed>|JsonResponse */
    public static function run(callable $action): array|JsonResponse
    {
        try {
            $response = $action();
        } catch (ValidationException $e) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request.', 'context' => ['errors' => $e->errors()]]], 422);
        }
        if ($response->getStatusCode() >= 400) {
            return $response;
        }

        return $response->getData(true)['data'] ?? [];
    }
}
