<?php

namespace App\Http\Controllers\Api\V1\Scene;

use App\Constants\CaptionFonts;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateAIImageJob;
use App\Models\Asset;
use App\Models\Character;
use App\Models\Project;
use App\Models\Scene;
use App\Models\User;
use App\Services\Generation\AI\AIGenerationAdapter;
use App\Services\Generation\TTS\TTSAdapter;
use App\Services\Generation\Visual\VisualProviderAdapter;
use App\Services\Media\MediaTranscriptionService;
use App\Services\Media\StorageService;
use App\Services\WorkspaceUsageService;
use App\Services\CreditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

class SceneController extends Controller
{
    public function __construct(
        private readonly WorkspaceUsageService $usageService,
        private readonly CreditService $credits,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'project_id' => ['required', 'integer'],
            'insert_after_scene_id' => ['sometimes', 'nullable', 'integer'],
            'scene_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'script_text' => ['sometimes', 'nullable', 'string'],
            'duration_seconds' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:600'],
            'visual_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'visual_prompt' => ['sometimes', 'nullable', 'string'],
            'visual_style' => ['sometimes', 'nullable', 'string', 'in:cinematic,dark,anime,documentary,minimalist,realistic,vintage,neon,photorealistic,cyberpunk_80s,anime_80s,anime_90s,dark_fantasy,fantasy_retro,comic,film_noir,line_drawing,watercolor,paper_cutout,cartoon,3d_animated,custom'],
            'custom_visual_style' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Pre-attached visual + character (used by the add-scene panel's
            // Assets tab to skip the "create then assign" two-step).
            'visual_asset_id' => ['sometimes', 'nullable', 'integer'],
            'character_id' => ['sometimes', 'nullable', 'integer'],
            // Everyone in a shot (up to 3); each one's sheet goes to the still.
            'character_ids' => ['sometimes', 'nullable', 'array', 'max:3'],
            'character_ids.*' => ['integer', 'distinct'],
        ]);

        // Sanity-check ownership of any asset id passed.
        if (! empty($validated['visual_asset_id'])) {
            $assetOk = Asset::query()
                ->whereKey($validated['visual_asset_id'])
                ->where('workspace_id', $user->workspace_id)
                ->exists();
            if (! $assetOk) {
                return $this->error('invalid_asset', 'Selected asset is not in this workspace.', 422);
            }
        }
        if (! empty($validated['character_id'])) {
            $characterOk = Character::query()
                ->whereKey($validated['character_id'])
                ->where('workspace_id', $user->workspace_id)
                ->where('status', 'active')
                ->exists();
            if (! $characterOk) {
                return $this->error('invalid_character', 'Selected character is not in this workspace.', 422);
            }
        }
        if (($castError = $this->foreignCastMember($validated, (int) $user->workspace_id)) !== null) {
            return $this->error('invalid_character', "Character {$castError} is not in this workspace.", 422);
        }

        $project = Project::query()
            ->whereKey($validated['project_id'])
            ->where('workspace_id', $user->workspace_id)
            ->first();

        if (! $project) {
            return $this->error('not_found', 'Project not found.', 404);
        }

        $insertAfterScene = null;
        if (! empty($validated['insert_after_scene_id'])) {
            $insertAfterScene = Scene::query()
                ->whereKey($validated['insert_after_scene_id'])
                ->where('project_id', $project->getKey())
                ->first();

            if (! $insertAfterScene) {
                return $this->error('invalid_scene_scope', 'Insert target scene was not found in this project.', 422);
            }
        }

        $scene = DB::transaction(function () use ($validated, $project, $insertAfterScene): Scene {
            $existingSceneIds = Scene::query()
                ->where('project_id', $project->getKey())
                ->orderBy('scene_order')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $scene = Scene::query()->create([
                'project_id' => $project->getKey(),
                'scene_order' => count($existingSceneIds) + 1,
                'scene_type' => $validated['scene_type'] ?? 'narration',
                'label' => $validated['label'] ?? null,
                'script_text' => $validated['script_text'] ?? null,
                'duration_seconds' => $validated['duration_seconds'] ?? 3.0,
                'voice_profile_id' => null,
                'voice_settings_json' => [
                    'voice_id' => \App\Services\Generation\TTS\GeminiVoices::DEFAULT_VOICE,
                    'provider' => 'google',
                    'speed' => 1.0,
                    'stability' => 'medium',
                    'language' => (string) ($project->primary_language ?: 'en'),
                    'is_outdated' => true,
                ],
                'caption_settings_json' => [
                    'enabled' => true,
                    'style_key' => 'impact',
                    'highlight_mode' => 'keywords',
                    'position' => 'bottom_third',
                    'font' => 'Bebas Neue',
                    'highlight_color' => '#ff6b35',
                    'preset_id' => null,
                ],
                'visual_type' => $validated['visual_type'] ?? 'stock_clip',
                // Pre-attached asset from the add-scene Assets tab (selected
                // via MediaPickerModal). Falls to null when no asset picked.
                'visual_asset_id' => $validated['visual_asset_id'] ?? null,
                'visual_prompt' => $validated['visual_prompt'] ?? null,
                // Scenes added in the editor inherit project defaults so AI
                // image gen on them matches the rest of the project. Order of
                // precedence: explicit request value → project.default_visual_style
                // → project.ai_broll_style → null.
                'visual_style' => $validated['visual_style']
                    ?? $project->default_visual_style
                    ?? $project->ai_broll_style
                    ?? null,
                // Custom descriptor: stored on the scene only when explicitly
                // passed; otherwise null and the adapter falls back to
                // project.custom_visual_style at prompt-build time.
                'custom_visual_style' => $validated['custom_visual_style'] ?? null,
                // Explicit per-scene character override beats project default.
                // Empty request value → inherit project.default_character_id.
                'character_id' => $validated['character_id']
                    ?? (! empty($validated['character_ids']) ? (int) $validated['character_ids'][0] : null)
                    ?? $project->default_character_id,
                'character_ids' => count($validated['character_ids'] ?? []) > 1 ? array_map('intval', $validated['character_ids']) : null,
                'transition_rule' => null,
                'status' => 'draft',
                'locked_fields_json' => [],
            ]);

            $insertIndex = count($existingSceneIds);
            if ($insertAfterScene) {
                $existingIndex = array_search((int) $insertAfterScene->getKey(), $existingSceneIds, true);
                $insertIndex = $existingIndex === false ? $insertIndex : $existingIndex + 1;
            }

            array_splice($existingSceneIds, $insertIndex, 0, [(int) $scene->getKey()]);
            $this->syncSceneOrder($project->getKey(), $existingSceneIds);

            return $scene->fresh();
        });

        return response()->json([
            'data' => [
                'scene' => $this->serializeScene($scene),
            ],
            'meta' => [],
        ], 201);
    }

    public function update(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        if (in_array(data_get($scene->project->visual_brief, 'ugc_format'), ['one_shot', 'restyle'], true)) {
            return $this->error('whole_video_edit_unsupported', 'This take contains baked-in picture and dialogue. Revise it in its creation flow instead of changing scene settings.', 422);
        }

        $validated = $request->validate([
            'label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'script_text' => ['sometimes', 'nullable', 'string'],
            'duration_seconds' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:600'],
            'scene_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'visual_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'visual_asset_id' => ['sometimes', 'nullable', 'integer'],
            'character_id' => ['sometimes', 'nullable', 'integer'],
            'character_ids' => ['sometimes', 'nullable', 'array', 'max:3'],
            'character_ids.*' => ['integer', 'distinct'],
            'sound_asset_id' => ['sometimes', 'nullable', 'integer'],
            'sound_settings_json' => ['sometimes', 'nullable', 'array'],
            'visual_prompt' => ['sometimes', 'nullable', 'string'],
            // The cut after this scene, "type:seconds" (SceneTransitions); empty is a plain cut.
            'transition_rule' => ['sometimes', 'nullable', 'string', 'max:64', function ($attr, $value, $fail) {
                if (! \App\Services\Export\SceneTransitions::valid($value)) $fail('Pick a transition from the list.');
            }],
            'voice_profile_id' => ['sometimes', 'nullable', 'integer'],
            'voice_settings_json' => ['sometimes', 'nullable', 'array'],
            'voice_settings_json.custom_audio' => ['sometimes', 'boolean'],
            'voice_settings_json.audio_asset_id' => ['sometimes', 'nullable', 'integer'],
            'voice_settings_json.voice_id' => ['sometimes', 'string', 'max:150'],
            'voice_settings_json.provider' => ['sometimes', 'string', 'max:64'],
            'voice_settings_json.speed' => ['sometimes', 'numeric', 'min:0.25', 'max:4'],
            'voice_settings_json.stability' => ['sometimes', 'string', 'in:low,medium,high'],
            'voice_settings_json.voice_prompt' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'voice_settings_json.language' => ['sometimes', 'string', 'max:16'],
            'voice_settings_json.volume' => ['sometimes', 'numeric', 'min:0', 'max:200'],
            // spoken: the character on screen says the line, lip-synced (LipSyncSceneJob); narration: a voiceover.
            'voice_settings_json.delivery' => ['sometimes', 'string', 'in:narration,spoken'],
            // A HappyWan spoken line's voice (NativeSpeech): ours (the scene's voice as the clip's audio reference) or the model's.
            'voice_settings_json.spoken_voice' => ['sometimes', 'string', 'in:ours,model'],
            'caption_settings_json' => ['sometimes', 'nullable', 'array'],
            'caption_settings_json.enabled' => ['sometimes', 'boolean'],
            'caption_settings_json.style_key' => ['sometimes', 'string', 'in:impact,editorial,hacker'],
            'caption_settings_json.highlight_mode' => ['sometimes', 'string', 'in:keywords,word_by_word,line_by_line,none'],
            'caption_settings_json.position' => ['sometimes', 'string', 'in:bottom_third,center,top_third'],
            'caption_settings_json.font' => ['sometimes', 'nullable', 'string', \Illuminate\Validation\Rule::in(CaptionFonts::ALL)],
            'caption_settings_json.highlight_color' => ['sometimes', 'nullable', 'string', 'max:32'],
            'caption_settings_json.color' => ['sometimes', 'nullable', 'string', 'max:32'],
            'caption_settings_json.size' => ['sometimes', 'nullable', 'string', 'regex:/^(small|medium|large|xlarge|[89]|[1-5][0-9]|60)$/'], // S/M/L/XL or a custom 8-60
            'caption_settings_json.preset_id' => ['sometimes', 'nullable'],
            'caption_settings_json.animation' => ['sometimes', 'nullable', 'string', 'max:30'],
            'caption_settings_json.highlight_style' => ['sometimes', 'nullable', 'string', 'in:color,underline,plain'],
            'caption_settings_json.panel_color' => ['sometimes', 'nullable', 'string', 'max:64'],
            'caption_settings_json.backdrop' => ['sometimes', 'nullable', 'boolean'],
            'caption_settings_json.ugc_headline' => ['sometimes', 'nullable', 'array'],
            'caption_settings_json.ugc_headline.text' => ['sometimes', 'nullable', 'string', 'max:180'],
            'visual_style' => ['sometimes', 'nullable', 'string', 'max:64'],
            'custom_visual_style' => ['sometimes', 'nullable', 'string', 'max:500'],
            'motion_settings_json' => ['sometimes', 'nullable', 'array'],
            'motion_settings_json.effect' => ['sometimes', 'string', 'in:zoom_in,zoom_out,pan_left,pan_right,pan_up,pan_down,pan_zoom,static'],
            'motion_settings_json.intensity' => ['sometimes', 'string', 'in:subtle,moderate,dramatic'],
            'motion_settings_json.fit' => ['sometimes', 'string', 'in:fit,crop,fill'],
            'image_generation_settings_json' => ['sometimes', 'nullable', 'array'],
            'locked_fields_json' => ['sometimes', 'nullable', 'array'],
            'status' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        if (array_key_exists('visual_asset_id', $validated) && $validated['visual_asset_id'] !== null) {
            $assetExists = Asset::query()
                ->whereKey($validated['visual_asset_id'])
                ->where('workspace_id', $user->workspace_id)
                ->exists();

            if (! $assetExists) {
                return $this->error('invalid_asset', 'Asset not found in this workspace.', 422);
            }
        }

        if (array_key_exists('sound_asset_id', $validated) && $validated['sound_asset_id'] !== null) {
            $assetExists = Asset::query()
                ->whereKey($validated['sound_asset_id'])
                ->where('workspace_id', $user->workspace_id)
                ->exists();

            if (! $assetExists) {
                return $this->error('invalid_asset', 'Sound asset not found in this workspace.', 422);
            }
        }

        if (array_key_exists('character_id', $validated) && $validated['character_id'] !== null) {
            $characterExists = \App\Models\Character::query()
                ->whereKey($validated['character_id'])
                ->where('workspace_id', $user->workspace_id)
                ->where('status', 'active')
                ->exists();

            if (! $characterExists) {
                return $this->error('invalid_character', 'Character not found in this workspace.', 422);
            }
        }

        if (($castError = $this->foreignCastMember($validated, (int) $user->workspace_id)) !== null) {
            return $this->error('invalid_character', "Character {$castError} not found in this workspace.", 422);
        }
        if (array_key_exists('character_ids', $validated)) {
            $cast = array_values(array_unique(array_map('intval', $validated['character_ids'] ?? [])));
            // One person is a plain character; the first of a cast leads the shot.
            $validated['character_ids'] = count($cast) > 1 ? $cast : null;
            if ($cast !== [] && ! array_key_exists('character_id', $validated)) {
                $validated['character_id'] = $cast[0];
            }
        }

        if (array_key_exists('voice_settings_json', $validated)) {
            $next = $validated['voice_settings_json'] ?? [];
            $audioId = $next['audio_asset_id'] ?? null;
            if ($audioId && ! Asset::query()->whereKey($audioId)->where('workspace_id', $user->workspace_id)->where('asset_type', 'audio')->exists()) {
                return $this->error('invalid_audio', 'Narration audio not found in this workspace.', 422);
            }
            // The browser cannot clear stale status just by saving settings.
            $old = $scene->voice_settings_json ?? [];
            $changed = false;
            foreach (['voice_id', 'provider', 'speed', 'stability', 'voice_prompt', 'language'] as $key) {
                if (array_key_exists($key, $next) && ($next[$key] ?? null) != ($old[$key] ?? null)) $changed = true;
            }
            $next = array_merge($old, $next);
            $newAudio = $audioId && $audioId != ($old['audio_asset_id'] ?? null);
            $next['is_outdated'] = ! $newAudio && ($changed || ! empty($old['is_outdated']));
            $validated['voice_settings_json'] = $next;
            if ($newAudio && data_get($scene->image_generation_settings_json, 'animation_video_asset_id') && data_get($scene->image_generation_settings_json, 'spokesperson_consent')) {
                $image = $scene->image_generation_settings_json ?? [];
                $image['animation_outdated'] = true;
                $scene->image_generation_settings_json = $image;
            }

        }
        if (array_key_exists('script_text', $validated) && $validated['script_text'] !== $scene->script_text) {
            $voice = $validated['voice_settings_json'] ?? $scene->voice_settings_json ?? [];
            $voice['is_outdated'] = empty($newAudio) && (empty($audioId) || empty($voice['custom_audio']));
            $validated['voice_settings_json'] = $voice;
            $image = $scene->image_generation_settings_json ?? [];
            if (! empty($image['animation_video_asset_id']) && ! empty($image['spokesperson_consent'])) {
                $image['animation_outdated'] = true;
                $scene->image_generation_settings_json = $image;
            }
        }
        if (array_key_exists('duration_seconds', $validated) && data_get($scene->voice_settings_json, 'clip_sound') === 'only'
            && (float) $validated['duration_seconds'] !== (float) $scene->duration_seconds) {
            return $this->error('clip_controls_duration', 'This scene plays its clip\'s own sound, so it runs as long as the clip.', 422);
        }
        if (array_key_exists('duration_seconds', $validated) && data_get($scene->voice_settings_json, 'audio_asset_id')
            && (float) $validated['duration_seconds'] !== (float) $scene->duration_seconds) {
            return $this->error('narration_controls_duration', 'This scene follows its narration length. Edit and regenerate narration to change its duration.', 422);
        }

        if (array_key_exists('caption_settings_json', $validated) && is_array($validated['caption_settings_json'])) {
            $captions = $validated['caption_settings_json'];
            if (array_key_exists('ugc_headline', $captions)) {
                $captions['ugc_headline'] = \App\Services\Ugc\UgcHeadline::layout((string) data_get($captions, 'ugc_headline.text', ''));
            } elseif (data_get($scene->caption_settings_json, 'ugc_headline')) {
                // Ordinary caption edits must not erase the independent headline.
                $captions['ugc_headline'] = $scene->caption_settings_json['ugc_headline'];
            }
            $validated['caption_settings_json'] = $captions;
        }
        // A spoken line turned back into narration shows its clip as it was made, without the synced mouth.
        $image = (array) ($scene->image_generation_settings_json ?? []);
        if (data_get($validated, 'voice_settings_json.delivery') === 'narration' && ! array_key_exists('visual_asset_id', $validated)
            && ! empty($image['lipsync_output_asset_id']) && (int) $scene->visual_asset_id === (int) $image['lipsync_output_asset_id']
            && ($source = Asset::query()->find((int) ($image['lipsync_source_asset_id'] ?? 0)))) {
            $validated['visual_asset_id'] = $source->getKey();
            $validated['voice_settings_json']['clip_sound'] = in_array('with_sound', (array) $source->tags, true) ? 'under' : 'off';
        }
        // A clip that says its line itself, turned into narration: the clip's speech is silenced so the voiceover plays alone.
        if (data_get($validated, 'voice_settings_json.delivery') === 'narration' && ! array_key_exists('visual_asset_id', $validated)
            && in_array('speaks_line', (array) Asset::query()->find((int) $scene->visual_asset_id)?->tags, true)) {
            $validated['voice_settings_json']['clip_sound'] = 'off';
        }

        $scene->fill($validated);
        $scene->save();
        // Made spoken, or given a new voice or clip: the mouth is synced when the scene has both (LipSyncSceneJob).
        rescue(fn () => \App\Jobs\LipSyncSceneJob::maybeDispatch($scene), report: false);

        return response()->json([
            'data' => [
                'scene' => $this->serializeScene($scene->fresh()),
            ],
            'meta' => [],
        ]);
    }

    public function generateDraft(Request $request, AIGenerationAdapter $ai): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'project_id' => ['required', 'integer'],
            'insert_after_scene_id' => ['sometimes', 'nullable', 'integer'],
            'scene_type' => ['required', 'string', 'max:64'],
            'current_text' => ['sometimes', 'nullable', 'string'],
        ]);

        $project = Project::query()
            ->whereKey($validated['project_id'])
            ->where('workspace_id', $user->workspace_id)
            ->first();

        if (! $project) {
            return $this->error('not_found', 'Project not found.', 404);
        }

        $scenes = Scene::query()
            ->where('project_id', $project->getKey())
            ->orderBy('scene_order')
            ->get();

        $insertAfterSceneId = ! empty($validated['insert_after_scene_id'])
            ? (int) $validated['insert_after_scene_id']
            : null;

        if ($insertAfterSceneId !== null && ! $scenes->firstWhere('id', $insertAfterSceneId)) {
            return $this->error('invalid_scene_scope', 'Insert target scene was not found in this project.', 422);
        }

        $context = $this->sceneContext($scenes, $insertAfterSceneId);
        $generation = $ai->generate(
            'scene_insert',
            [
                'project_title' => (string) ($project->title ?: 'Untitled project'),
                'language' => (string) ($project->primary_language ?: 'en'),
                'tone' => (string) ($project->tone ?: 'neutral'),
                'scene_type' => (string) $validated['scene_type'],
                'current_text' => trim((string) ($validated['current_text'] ?? '')),
                'previous_scene' => $context['previous'],
                'next_scene' => $context['next'],
                'scene_outline' => $context['outline'],
            ],
            220,
            0.6
        );

        $candidate = trim((string) ($generation['content'] ?? ''));

        if ($candidate === '') {
            return $this->error('draft_generation_failed', 'Scene draft generation returned empty content.', 422);
        }

        return response()->json([
            'data' => [
                'draft' => [
                    'candidate' => $candidate,
                    'provider_key' => $generation['provider_key'],
                    'model' => $generation['model'],
                    'tokens_used' => $generation['tokens_used'],
                ],
            ],
            'meta' => [],
        ]);
    }

    public function reorder(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'project_id' => ['required', 'integer'],
            'scene_ids' => ['required', 'array', 'min:1'],
            'scene_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $scenes = Scene::query()
            ->where('project_id', $validated['project_id'])
            ->whereIn('id', $validated['scene_ids'])
            ->whereHas('project', function ($query) use ($user): void {
                $query->where('workspace_id', $user->workspace_id);
            })
            ->get();

        if ($scenes->count() !== count($validated['scene_ids'])) {
            return $this->error('invalid_scene_scope', 'One or more scenes are missing or outside the current workspace.', 422);
        }

        DB::transaction(function () use ($validated): void {
            $this->syncSceneOrder((int) $validated['project_id'], array_map('intval', $validated['scene_ids']));
        });

        $reordered = Scene::query()
            ->where('project_id', $validated['project_id'])
            ->orderBy('scene_order')
            ->get();

        return response()->json([
            'data' => [
                'scenes' => $reordered->map(fn (Scene $scene): array => $this->serializeScene($scene))->all(),
            ],
            'meta' => [],
        ]);
    }

    public function duplicate(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $duplicate = DB::transaction(function () use ($scene): Scene {
            $copy = $scene->replicate();
            $orderedSceneIds = Scene::query()
                ->where('project_id', $scene->project_id)
                ->orderBy('scene_order')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $copy->scene_order = count($orderedSceneIds) + 1;
            $copy->status = 'draft';
            $copy->save();

            $insertIndex = array_search((int) $scene->getKey(), $orderedSceneIds, true);
            $insertIndex = $insertIndex === false ? count($orderedSceneIds) : $insertIndex + 1;
            array_splice($orderedSceneIds, $insertIndex, 0, [(int) $copy->getKey()]);
            $this->syncSceneOrder((int) $scene->project_id, $orderedSceneIds);

            return $copy->fresh();
        });

        return response()->json([
            'data' => [
                'scene' => $this->serializeScene($duplicate),
            ],
            'meta' => [],
        ], 201);
    }

    public function rewrite(Request $request, int $sceneId, AIGenerationAdapter $ai): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:shorten,expand,stronger_hook,more_punchy,more_educational,more_salesy,simplify,scarier,more_dramatic,more_documentary'],
            'apply' => ['nullable', 'boolean'],
        ]);

        $lockedFields = is_array($scene->locked_fields_json) ? $scene->locked_fields_json : [];

        if (in_array('script_text', $lockedFields, true)) {
            return $this->error('scene_locked', 'Scene script is locked and cannot be rewritten.', 422);
        }

        $context = $this->sceneContextForScene($scene);
        $generation = $ai->generate(
            'scene_rewrite',
            [
                'mode' => $validated['mode'],
                'project_title' => (string) ($scene->project?->title ?: 'Untitled project'),
                'language' => (string) ($scene->project?->primary_language ?: 'en'),
                'scene_type' => (string) ($scene->scene_type ?: 'narration'),
                'scene_label' => (string) ($scene->label ?: ''),
                'script_text' => (string) ($scene->script_text ?: ''),
                // Project brief (theme/topic/tone/recurring subject) so the
                // rewrite fits the whole video's direction, not just the
                // neighbouring scenes' wording.
                'project_brief' => $this->projectBriefLine($scene->project),
                'previous_scene' => $context['previous'],
                'next_scene' => $context['next'],
                'scene_outline' => $context['outline'],
            ],
            450,
            0.55
        );

        $candidate = trim((string) ($generation['content'] ?? ''));
        $apply = (bool) ($validated['apply'] ?? false);

        if ($candidate === '') {
            return $this->error('rewrite_failed', 'Scene rewrite returned empty content.', 422);
        }

        if ($apply) {
            $voiceSettings = is_array($scene->voice_settings_json) ? $scene->voice_settings_json : [];
            $voiceSettings['is_outdated'] = true;

            $scene->forceFill([
                'script_text' => $candidate,
                'status' => 'edited',
                'voice_settings_json' => $voiceSettings,
            ])->save();
        }

        return response()->json([
            'data' => [
                'rewrite' => [
                    'mode' => $validated['mode'],
                    'candidate' => $candidate,
                    'provider_key' => $generation['provider_key'],
                    'model' => $generation['model'],
                    'tokens_used' => $generation['tokens_used'],
                    'applied' => $apply,
                ],
                'scene' => $this->serializeScene($scene->fresh()),
            ],
            'meta' => [],
        ]);
    }

    public function preview(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $visualAsset = $scene->visual_asset_id
            ? Asset::query()->whereKey($scene->visual_asset_id)->first()
            : null;

        $audioAssetId = (int) data_get($scene->voice_settings_json, 'audio_asset_id', 0);
        $audioAsset = $audioAssetId > 0
            ? Asset::query()->whereKey($audioAssetId)->where('workspace_id', $scene->project->workspace_id)->first()
            : null;

        return response()->json([
            'data' => [
                'scene' => $this->serializeScene($scene),
                'preview' => [
                    'visual_url' => $visualAsset ? $this->assetUrl($visualAsset) : null,
                    'audio_url' => $audioAsset ? $this->assetUrl($audioAsset) : null,
                ],
            ],
            'meta' => [],
        ]);
    }

    public function regenerateVoice(
        Request $request,
        int $sceneId,
        TTSAdapter $tts,
        MediaTranscriptionService $transcription
    ): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        if ($this->usageService->hasExceededApiBudget($user)) {
            $ctx = $this->usageService->apiBudgetContext($user);
            return $this->limitError(
                'api_budget_exceeded',
                "Your workspace has reached its \${$ctx['budget_usd']} AI budget for the {$ctx['plan']} plan this month.",
                $ctx,
            );
        }

        if ($this->usageService->hasReachedVoiceLimit($user)) {
            $ctx = $this->usageService->voiceLimitContext($user);
            return $this->limitError(
                'voice_limit_reached',
                "Your workspace has used {$ctx['used']} of {$ctx['limit']} voice minutes on the {$ctx['plan']} plan.",
                $ctx,
            );
        }

        $project = $scene->project;

        if (! $project) {
            return $this->error('invalid_scene_scope', 'Scene is missing its project context.', 422);
        }

        $voiceId = (string) data_get($scene->voice_settings_json, 'voice_id', \App\Services\Generation\TTS\GeminiVoices::DEFAULT_VOICE);
        $speed = (float) data_get($scene->voice_settings_json, 'speed', 1.0);
        $language = (string) data_get($scene->voice_settings_json, 'language', $project->primary_language ?: 'en');
        $provider = (string) data_get($scene->voice_settings_json, 'provider', '');
        $voicePrompt = (string) data_get($scene->voice_settings_json, 'voice_prompt', '');
        $cloneUrl = $this->cloneAudioUrl((int) $project->workspace_id, $voiceId, $provider);
        $sceneText = trim((string) ($scene->script_text ?: ''));

        if ($sceneText === '') {
            return $this->error('invalid_scene_state', 'Scene script is required before regenerating voice.', 422);
        }

        // Priced like the queued narration job. Checked before the provider is
        // paid, charged after the audio exists; the API's regenerate_voice
        // quote and this charge come from the same table.
        $estimate = CreditService::ttsCostForEngine(\App\Services\Generation\TTS\RoutingTTSAdapter::engineFor($voiceId, is_array($scene->voice_settings_json) ? $scene->voice_settings_json : []));
        $balance = $this->credits->balance((int) $project->workspace_id);
        if ($balance < $estimate) {
            return $this->error('insufficient_credits', "Re-recording this narration costs {$estimate} credits; the balance is {$balance}.", 402);
        }

        $asset = null;
        $audio = null;

        DB::transaction(function () use ($scene, $project, $user, $tts, $voiceId, $speed, $language, $provider, $voicePrompt, $cloneUrl, $sceneText, &$asset, &$audio): void {
            $audio = $tts->synthesize($sceneText, $language, $voiceId, $speed, [
                'provider'        => $provider,
                'voice_prompt'    => $voicePrompt,
                'clone_audio_url' => $cloneUrl,
                'usage_context' => [
                    'workspace_id' => $project->workspace_id,
                    'project_id' => $project->getKey(),
                    'user_id' => $user->getKey(),
                    'scene_id' => $scene->getKey(),
                    'manual_voice_regeneration' => true,
                ],
            ]);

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

            $voiceSettings = is_array($scene->voice_settings_json) ? $scene->voice_settings_json : [];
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

            // Talking-spokesperson clip was lip-synced to the OLD audio — the new
            // voice no longer matches the lips. Flag it so the editor prompts a
            // re-render (mirrors GenerateTTSJob).
            $imgSettings = is_array($scene->image_generation_settings_json) ? $scene->image_generation_settings_json : [];
            if (
                ($imgSettings['animation_tier'] ?? null) === 'spokesperson'
                && ! empty($imgSettings['animation_video_asset_id'])
                && (int) ($imgSettings['animation_source_audio_asset_id'] ?? 0) !== (int) $asset->getKey()
            ) {
                $imgSettings['animation_outdated'] = true;
            }

            $scene->forceFill([
                'duration_seconds' => $audio['duration_seconds'],
                'voice_settings_json' => $voiceSettings,
                'image_generation_settings_json' => $imgSettings,
                'status' => 'edited',
            ])->save();
        });

        if ($asset) {
            [$ttsCost, $ttsOp, $ttsCogs] = CreditService::ttsBillingFor((string) ($audio['provider_key'] ?? ''));
            $this->credits->deductQuietly((int) $project->workspace_id, $ttsCost, $ttsOp, [
                'project_id' => $project->getKey(),
                'scene_id' => $scene->getKey(),
                'user_id' => $user->getKey(),
                'upstream_cost_usd' => $ttsCogs,
                'metadata' => ['voice_id' => $voiceId, 'language' => $language, 'engine' => $ttsOp, 'manual_voice_regeneration' => true],
            ]);

            // Same rule as generation: the script we sent to the voice model
            // decides the caption text, not what the recogniser heard back.
            $this->attachCaptionTiming($asset, $transcription, (string) $scene->script_text);
        }

        $scene->refresh();
        $voiceSettings = is_array($scene->voice_settings_json) ? $scene->voice_settings_json : [];
        $voiceSettings['is_outdated'] = false;
        $scene->forceFill([
            'voice_settings_json' => $voiceSettings,
        ])->save();

        return response()->json([
            'data' => [
                'scene' => $this->serializeScene($scene->fresh()),
            ],
            'meta' => [],
        ]);
    }

    /**
     * Cloned-voice reference sample → a Replicate-fetchable URL (Chatterbox is
     * zero-shot, so synthesis needs the sample every call). Null for non-clones.
     */
    private function cloneAudioUrl(int $workspaceId, string $voiceId, string $provider): ?string
    {
        if (! str_contains($provider, 'chatterbox') && ! str_starts_with($voiceId, 'clone-')) {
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

    /** How many stock matches a scene is offered to choose from. */
    public const VISUAL_CANDIDATES = 6;

    /**
     * Stock matches to choose from (owner, 2026-11-16: "Find a new clip" swapped in one random match with no choice).
     * Nothing changes on the scene: the matches are held for 30 minutes under a token, and swap-visual takes the one
     * picked. A GET, so the edit history (RecordsEditHistory) records nothing.
     */
    public function visualCandidates(Request $request, int $sceneId, VisualProviderAdapter $visualProvider): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene || ! $scene->project) {
            return $this->error('not_found', 'Scene not found.', 404);
        }
        $validated = $request->validate([
            'query' => ['sometimes', 'nullable', 'string', 'max:500'],
            'visual_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            'exclude' => ['sometimes', 'array', 'max:60'],
            'exclude.*' => ['string', 'max:64'],
        ]);
        $type = trim((string) ($validated['visual_type'] ?? $scene->visual_type ?? 'image_montage'));
        if (in_array($type, ['text_card', 'waveform'], true)) {
            return $this->error('no_media', 'This kind of scene has no picture to choose.', 422);
        }
        $prompt = $this->swapPrompt($scene, $validated['query'] ?? null);
        $orientation = in_array((string) ($scene->project->aspect_ratio ?? ''), ['16:9'], true) ? 'landscape' : 'portrait';
        $seen = array_values(array_map('strval', $validated['exclude'] ?? []));
        $found = [];
        for ($i = 0; $i < self::VISUAL_CANDIDATES * 2 && count($found) < self::VISUAL_CANDIDATES; $i++) {
            try {
                $match = $visualProvider->match($prompt, $orientation, $type, $seen);
            } catch (Throwable $e) {
                report($e);
                break;
            }
            $id = (string) ($match['provider_asset_id'] ?? '');
            if ($id === '' || in_array($id, $seen, true) || empty($match['asset_url'])) continue;
            $seen[] = $id;
            $found[] = $match;
        }
        $token = Str::random(24);
        \Illuminate\Support\Facades\Cache::put("visual-candidates:{$scene->getKey()}:{$token}", ['prompt' => $prompt, 'type' => $type, 'matches' => $found], now()->addMinutes(30));

        return response()->json(['data' => [
            'token' => $token,
            'query' => $prompt,
            'candidates' => array_map(fn (array $m, int $i) => [
                'index' => $i,
                'id' => (string) $m['provider_asset_id'],
                'asset_type' => $m['asset_type'],
                'thumbnail_url' => $m['thumbnail_url'] ?: $m['asset_url'],
                'preview_url' => $m['asset_url'],
                'duration_seconds' => $m['duration_seconds'],
            ], $found, array_keys($found)),
        ], 'meta' => []]);
    }

    /** The search a stock swap runs: what was asked, else the scene's own prompt, else its label, tone and words. */
    private function swapPrompt(Scene $scene, ?string $query): string
    {
        $prompt = trim((string) ($query ?? $scene->visual_prompt ?? ''));
        if ($prompt === '') {
            $sceneText = mb_substr(trim((string) $scene->script_text), 0, 160);
            $prompt = trim(($scene->label ?: 'scene').', '.($scene->project?->tone ?: 'neutral')." style, {$sceneText}");
        }
        return $prompt;
    }

    public function swapVisual(Request $request, int $sceneId, VisualProviderAdapter $visualProvider): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $project = $scene->project;

        if (! $project) {
            return $this->error('invalid_scene_scope', 'Scene is missing its project context.', 422);
        }

        $validated = $request->validate([
            'query' => ['sometimes', 'nullable', 'string'],
            'visual_type' => ['sometimes', 'nullable', 'string', 'max:64'],
            // A match picked from visual-candidates.
            'candidate_token' => ['sometimes', 'nullable', 'string', 'max:64'],
            'candidate_index' => ['required_with:candidate_token', 'integer', 'min:0', 'max:'.(self::VISUAL_CANDIDATES - 1)],
        ]);

        $picked = null;
        if (! empty($validated['candidate_token'])) {
            $held = \Illuminate\Support\Facades\Cache::get("visual-candidates:{$scene->getKey()}:{$validated['candidate_token']}");
            $picked = $held['matches'][(int) $validated['candidate_index']] ?? null;
            if (! $picked) {
                return $this->error('candidate_expired', 'Those choices have expired. Search again to see new ones.', 422);
            }
            $validated['query'] = $held['prompt'];
            $validated['visual_type'] = $held['type'];
        }

        $requestedType = trim((string) ($validated['visual_type'] ?? $scene->visual_type ?? 'image_montage'));
        $noMediaTypes = ['text_card', 'waveform'];

        if (in_array($requestedType, $noMediaTypes, true)) {
            $prompt = trim((string) ($validated['query'] ?? $scene->visual_prompt ?? $scene->script_text ?? $scene->label ?? ''));
            $scene->forceFill([
                'visual_type' => $requestedType,
                'visual_asset_id' => null,
                'visual_prompt' => $prompt !== '' ? $prompt : null,
                'status' => 'edited',
            ])->save();

            return response()->json([
                'data' => [
                    'scene' => $this->serializeScene($scene->fresh()),
                ],
                'meta' => [],
            ]);
        }

        $prompt = $this->swapPrompt($scene, $validated['query'] ?? null);
        $orientation = in_array((string) ($project->aspect_ratio ?? ''), ['16:9'], true) ? 'landscape' : 'portrait';
        $match = $picked ?? $visualProvider->match($prompt, $orientation, $requestedType);

        $asset = Asset::query()->create([
            'workspace_id' => $project->workspace_id,
            'channel_id' => $project->channel_id,
            'asset_type' => $match['asset_type'],
            'title' => 'Matched visual for project '.$project->getKey(),
            'description' => $prompt,
            'storage_url' => $match['asset_url'],
            'thumbnail_url' => $match['thumbnail_url'],
            'duration_seconds' => $match['duration_seconds'],
            'dimensions_json' => [
                'width' => $match['width'],
                'height' => $match['height'],
            ],
            'mime_type' => $match['mime_type'],
            'tags' => ['matched_visual', $match['provider_key']],
            'usage_count' => 1,
            'status' => 'active',
            'created_by_user_id' => $project->created_by_user_id,
        ]);

        $scene->forceFill([
            'visual_type' => $requestedType,
            'visual_asset_id' => $asset->getKey(),
            'visual_prompt' => $prompt,
            'status' => 'edited',
        ])->save();

        return response()->json([
            'data' => [
                'scene' => $this->serializeScene($scene->fresh()),
            ],
            'meta' => [],
        ]);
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
            if (trim($scriptText) !== '') {
                $words = \App\Services\Media\CaptionAlignment::align(
                    $scriptText,
                    $words,
                    (float) ($asset->duration_seconds ?? 0),
                );
            }
            // Segments come from the same recognition pass and would disagree
            // with realigned words; the renderer prefers words, so drop them
            // rather than keep a second, wrong copy of the text.
            $segments = trim($scriptText) !== '' ? [] : ($result['segments'] ?? []);

            $asset->forceFill([
                'transcript_text' => $result['transcript'],
                'transcription_status' => 'completed',
                'transcription_error' => null,
                'metadata_json' => array_merge($asset->metadata_json ?? [], [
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
                ]),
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

    /**
     * Change one thing about the scene's existing image, keeping the rest.
     *
     * Regenerating rolls a new picture; this corrects the one they have. Same
     * price per call — the point is needing fewer calls. See EditSceneImageJob.
     */
    public function editImage(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        if (! $scene->visual_asset_id) {
            return $this->error('nothing_to_edit', 'This scene has no image to edit yet. Generate one first.', 422);
        }

        if ($this->usageService->hasExceededApiBudget($user)) {
            $ctx = $this->usageService->apiBudgetContext($user);

            return $this->limitError(
                'api_budget_exceeded',
                "Your workspace has reached its \${$ctx['budget_usd']} AI budget for the {$ctx['plan']} plan this month.",
                $ctx,
            );
        }

        $validated = $request->validate([
            'instruction' => ['required', 'string', 'min:3', 'max:500'],
            'model_key'   => ['sometimes', 'nullable', 'string', 'in:' . implode(',', array_keys(\App\Services\Generation\Image\ImageAdapterFactory::AVAILABLE))],
        ]);

        // Only one generation per scene at a time, with the same staleness
        // allowance the regenerate path uses for a crashed job.
        $settings = $scene->image_generation_settings_json ?? [];
        if (! empty($settings['in_progress'])) {
            $startedAt = isset($settings['generation_started_at'])
                ? \Carbon\Carbon::parse($settings['generation_started_at'])
                : null;
            if ($startedAt !== null && $startedAt->diffInMinutes(now()) < 5) {
                return $this->error('generation_in_progress', 'This scene is already being worked on.', 409);
            }
        }

        // Screen before spending anything — the instruction is free text.
        $block = app(\App\Services\Moderation\ContentSafetyService::class)->screenText(
            $validated['instruction'],
            [
                'workspace_id' => (int) $user->workspace_id,
                'user_id'      => (int) $user->getKey(),
                'scene_id'     => (int) $scene->getKey(),
                'project_id'   => (int) $scene->project_id,
                'operation'    => 'edit_image',
            ],
        );
        if ($block !== null) {
            return $this->error('content_blocked', $block, 422);
        }

        // Quote must equal the charge, so read it from the same place the job does.
        $cost    = app(\App\Services\Generation\Image\ImageAdapterFactory::class)
            ->referenceGenerationCost(($validated['model_key'] ?? null) ?: \App\Jobs\EditSceneImageJob::EDIT_MODEL);
        $balance = $this->credits->balance((int) $user->workspace_id);

        if ($balance < $cost) {
            return response()->json([
                'error' => [
                    'code'    => 'insufficient_credits',
                    'message' => "You need {$cost} credits to edit this image. Your balance is {$balance}.",
                    'context' => ['balance' => $balance, 'required' => $cost, 'shortage' => $cost - $balance],
                ],
            ], 402);
        }

        \App\Jobs\EditSceneImageJob::dispatch(
            (int) $scene->getKey(),
            (int) $scene->project_id,
            $validated['instruction'],
            $validated['model_key'] ?? null,
        );

        return response()->json(['data' => ['queued' => true, 'credits' => $cost], 'meta' => []], 202);
    }

    public function generateImage(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        if ($this->usageService->hasExceededApiBudget($user)) {
            $ctx = $this->usageService->apiBudgetContext($user);
            return $this->limitError(
                'api_budget_exceeded',
                "Your workspace has reached its \${$ctx['budget_usd']} AI budget for the {$ctx['plan']} plan this month.",
                $ctx,
            );
        }

        // Credit guard for AI image regeneration. Character-bound scenes route to
        // gpt-image-2 /edits (CharacterImageAdapter) which runs at high quality and
        // costs more than the DALL-E baseline, so we charge AI_CHARACTER instead.
        $aiQuality = $request->input('quality', 'medium');
        $usesCharacter = $scene->character_id
            && \App\Models\Character::query()
                ->whereKey($scene->character_id)
                ->where('workspace_id', $user->workspace_id)
                ->whereNotNull('reference_asset_id')
                ->exists();
        // Cost = exactly what GenerateAIImageJob will charge (model-driven, or
        // AI_CHARACTER for the reference path) so quote = charge. The job
        // computes the same way (no quality flag — the per-scene picker has no
        // medium/high split), so pass model + character only.
        $cost = app(\App\Services\Generation\Image\ImageAdapterFactory::class)
            ->generationCost($request->input('model_key'), $usesCharacter);
        $balance = $this->credits->balance((int) $user->workspace_id);
        if ($balance < $cost) {
            return response()->json([
                'error' => [
                    'code'    => 'insufficient_credits',
                    'message' => "You need {$cost} credits to regenerate this image. Your balance is {$balance}.",
                    'context' => ['balance' => $balance, 'required' => $cost, 'shortage' => $cost - $balance],
                ],
            ], 402);
        }

        // Guard: reject concurrent requests — only one generation per scene at a time.
        // Allow override if the lock is stale (job crashed > 5 minutes ago).
        $imageSettings = $scene->image_generation_settings_json ?? [];
        if (! empty($imageSettings['in_progress'])) {
            $startedAt = isset($imageSettings['generation_started_at'])
                ? \Carbon\Carbon::parse($imageSettings['generation_started_at'])
                : null;
            $isStale = $startedAt === null || $startedAt->diffInMinutes(now()) >= 5;
            if (! $isStale) {
                return $this->error('generation_in_progress', 'Image generation is already in progress for this scene.', 409);
            }
        }

        $validated = $request->validate([
            'style'           => ['sometimes', 'string', 'in:cinematic,dark,anime,documentary,minimalist,realistic,vintage,neon,photorealistic,cyberpunk_80s,anime_80s,anime_90s,dark_fantasy,fantasy_retro,comic,film_noir,line_drawing,watercolor,paper_cutout,cartoon,3d_animated,custom'],
            'prompt_override' => ['sometimes', 'nullable', 'string', 'max:1000'],
            // Model picker: validate against ImageAdapterFactory's registry so
            // additions there auto-propagate here without editing this list.
            'model_key'       => ['sometimes', 'nullable', 'string', 'in:' . implode(',', array_keys(\App\Services\Generation\Image\ImageAdapterFactory::AVAILABLE))],
        ]);

        // Prefer request style, then scene-level visual_style, then default.
        $style = $validated['style'] ?? $scene->visual_style ?? 'cinematic';
        $modelKey = $validated['model_key'] ?? null;

        // Content-safety: screen the user's prompt up-front so prohibited
        // requests are rejected before we spend anything (see ContentSafetyService).
        if (! empty($validated['prompt_override'])) {
            $block = app(\App\Services\Moderation\ContentSafetyService::class)->screenText(
                (string) $validated['prompt_override'],
                ['workspace_id' => (int) $user->workspace_id, 'user_id' => (int) $user->getKey(), 'scene_id' => (int) $scene->getKey(), 'project_id' => (int) $scene->project_id, 'operation' => 'regenerate_image'],
            );
            if ($block) {
                return $this->error('content_blocked', $block, 422);
            }
        }

        $generationToken = (string) Str::uuid();

        // Lock the scene immediately so rapid re-clicks and pipeline overlap are rejected.
        $scene->forceFill([
            'image_generation_settings_json' => array_merge($imageSettings, [
                'in_progress'           => true,
                'last_error'            => null,
                'needs_visual'          => false,
                'generation_token'      => $generationToken,
                'generation_started_at' => now()->toIso8601String(),
            ]),
        ])->save();

        GenerateAIImageJob::dispatch(
            $scene->getKey(),
            $scene->project_id,
            $style,
            $validated['prompt_override'] ?? null,
            $style,
            $generationToken,
            null, null, null, // no animate chain for editor-driven regens
            $modelKey,
        );

        return response()->json([
            'data' => [
                'status'   => 'queued',
                'scene_id' => $scene->getKey(),
                'style'    => $style,
            ],
            'meta' => [],
        ]);
    }

    /**
     * The transition into the next scene (owner, 2026-11-17): one of SceneTransitions::CATALOGUE or none, for this
     * scene or, with all, every scene that has one after it. One request, so one undo.
     */
    /** The same transition on every cut of the project: its own route, so it is its own undo step. */
    public function transitionAll(Request $request, int $sceneId): JsonResponse
    {
        $request->merge(['all' => true]);

        return $this->transition($request, $sceneId);
    }

    public function transition(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }
        $v = $request->validate([
            'type'    => ['required', 'string', \Illuminate\Validation\Rule::in(array_merge(['none'], array_keys(\App\Services\Export\SceneTransitions::CATALOGUE)))],
            'seconds' => ['sometimes', 'numeric', 'min:'.\App\Services\Export\SceneTransitions::MIN_SECONDS, 'max:'.\App\Services\Export\SceneTransitions::MAX_SECONDS],
            'all'     => ['sometimes', 'boolean'],
        ]);
        $rule = \App\Services\Export\SceneTransitions::format($v['type'], (float) ($v['seconds'] ?? \App\Services\Export\SceneTransitions::DEFAULT_SECONDS));
        $scenes = Scene::query()->where('project_id', $scene->project_id)->orderBy('scene_order')->get();
        $last = $scenes->last();
        $targets = ! empty($v['all']) ? $scenes->reject(fn ($s) => $s->is($last)) : collect([$scene]);
        foreach ($targets as $t) $t->forceFill(['transition_rule' => $rule])->save();

        return response()->json(['data' => [
            'scenes' => $scenes->map(fn ($s) => ['id' => $s->getKey(), 'transition_rule' => $s->fresh()->transition_rule])->values(),
        ], 'meta' => []]);
    }

    /**
     * What a video scene plays (owner, 2026-11-17): off = the narration only (as before), under = the clip's own sound
     * quietly under the narration, only = the clip's sound instead of the narration. The scene's length follows what
     * speaks: the clip in "only", else the narration when there is one.
     */
    public function clipSound(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }
        $mode = $request->validate(['mode' => ['required', 'string', 'in:off,under,only']])['mode'];
        $visual = $scene->visual_asset_id ? \App\Models\Asset::query()->find((int) $scene->visual_asset_id) : null;
        $isVideo = $visual && ($visual->asset_type === 'video' || str_starts_with((string) $visual->mime_type, 'video/'));
        if (! $isVideo && $mode !== 'off') {
            return $this->error('not_a_clip', 'Only a video clip has its own sound to play.', 422);
        }
        $voice = $scene->voice_settings_json ?? [];
        $voice['clip_sound'] = $mode;
        $fill = ['voice_settings_json' => $voice];
        $narration = ! empty($voice['audio_asset_id']) ? \App\Models\Asset::query()->find((int) $voice['audio_asset_id']) : null;
        if ($mode === 'only' && (float) $visual->duration_seconds > 0) {
            $fill['duration_seconds'] = (float) $visual->duration_seconds;
        } elseif ($mode !== 'only' && $narration && (float) $narration->duration_seconds > 0) {
            $fill['duration_seconds'] = (float) $narration->duration_seconds;
        }
        $scene->forceFill($fill)->save();

        return response()->json(['data' => ['scene' => $this->serializeScene($scene->fresh())], 'meta' => []]);
    }

    /**
     * A scene's first or last frame as a small JPEG, for the editor's transition previews (owner, 2026-11-17). Served
     * through the API, which the editor may read: the stored media (B2) sends no cross-origin headers, so the browser
     * can't draw it into the preview itself. Free; cached a day per picture.
     */
    public function edgeFrame(Request $request, int $sceneId): \Symfony\Component\HttpFoundation\Response
    {
        /** @var User $user */
        $user = $request->user();
        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }
        $at = $request->query('at') === 'end' ? 'end' : 'start';
        $visual = $scene->visual_asset_id ? \App\Models\Asset::query()->where('workspace_id', $user->workspace_id)->find((int) $scene->visual_asset_id) : null;
        if (! $visual || ! $visual->storage_url) {
            return $this->error('no_picture', 'This scene has no picture yet.', 404);
        }
        $isVideo = $visual->asset_type === 'video' || str_starts_with((string) $visual->mime_type, 'video/');
        $key = 'edge-frame:'.$visual->getKey().':'.($isVideo ? $at : 'still').':'.md5((string) $visual->storage_url);
        $jpeg = \Illuminate\Support\Facades\Cache::get($key);
        if (! is_string($jpeg) || $jpeg === '') {
            $storage = app(\App\Services\Media\StorageService::class);
            $source = (string) $visual->storage_url;
            $tmp = tempnam(sys_get_temp_dir(), 'edge-src-');
            $out = tempnam(sys_get_temp_dir(), 'edge-out-').'.jpg';
            try {
                // A stock clip or picture is read where it is; our own from storage.
                $input = $tmp;
                if ($storage->extractPath($source) === null && str_starts_with($source, 'https://')) {
                    $input = $source;
                } else {
                    $bytes = rescue(fn () => $storage->get($source), null, false);
                    if (! is_string($bytes) || $bytes === '') return $this->error('no_picture', 'The picture could not be read.', 404);
                    file_put_contents($tmp, $bytes);
                }
                $seek = ! $isVideo ? [] : ($at === 'end' ? ['-sseof', '-0.5'] : ['-ss', '0.05']);
                $run = \Illuminate\Support\Facades\Process::timeout(45)->run(array_merge(['ffmpeg', '-y', '-loglevel', 'error'], $seek,
                    ['-i', $input, '-vf', "scale='min(640,iw)':-2", '-update', '1', '-q:v', '4', $out]));
                $jpeg = $run->successful() ? (string) @file_get_contents($out) : '';
            } finally {
                @unlink($tmp);
                @unlink($out);
            }
            if ($jpeg === '') return $this->error('no_picture', 'The frame could not be cut.', 404);
            \Illuminate\Support\Facades\Cache::put($key, $jpeg, now()->addDay());
        }

        return response($jpeg, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600']);
    }

    /**
     * The last frame of the scene before this one, as an image to start this scene's AI video from ("Continue from
     * the previous scene", owner 2026-11-17). Free. A still is returned as it is; a clip's very last frame is cut once
     * and kept on the clip (metadata last_frame_asset_id).
     */
    public function previousFrame(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }
        $previous = \App\Models\Scene::query()->where('project_id', $scene->project_id)
            ->where('scene_order', '<', $scene->scene_order)->orderByDesc('scene_order')->first();
        $visual = $previous?->visual_asset_id ? \App\Models\Asset::query()->find((int) $previous->visual_asset_id) : null;
        if (! $visual || ! $visual->storage_url) {
            return $this->error('no_previous_frame', $previous ? 'The scene before this one has no picture yet.' : 'This is the first scene: there is nothing before it to continue.', 422);
        }
        $isVideo = $visual->asset_type === 'video' || str_starts_with((string) $visual->mime_type, 'video/');
        if (! $isVideo) {
            return response()->json(['data' => ['asset' => $this->serializeAsset($visual)], 'meta' => []]);
        }
        $kept = (int) data_get($visual->metadata_json, 'last_frame_asset_id', 0);
        $frame = $kept ? \App\Models\Asset::query()->find($kept) : null;
        if (! $frame) {
            $storage = app(\App\Services\Media\StorageService::class);
            $clip = tempnam(sys_get_temp_dir(), 'prev-clip-');
            $png = tempnam(sys_get_temp_dir(), 'prev-frame-').'.png';
            try {
                // Our own file is read from storage; a stock clip (Pexels, Pixabay) is read where it is, ffmpeg fetching
                // only its end.
                $source = (string) $visual->storage_url;
                $input = $clip;
                if ($storage->extractPath($source) === null && str_starts_with($source, 'https://')) {
                    $input = $source;
                } else {
                    $bytes = rescue(fn () => $storage->get($source), null, false);
                    if (! is_string($bytes) || $bytes === '') {
                        return $this->error('no_previous_frame', 'The clip before this one could not be read.', 422);
                    }
                    file_put_contents($clip, $bytes);
                }
                // The very last frame: each decoded frame overwrites the file (as the UGC handoff does).
                $run = \Illuminate\Support\Facades\Process::timeout(60)->run(['ffmpeg', '-y', '-sseof', '-0.5', '-i', $input, '-update', '1', '-q:v', '2', $png]);
                if (! $run->successful() || ! @filesize($png)) {
                    return $this->error('no_previous_frame', 'The last frame of the clip before this one could not be cut.', 422);
                }
                $size = @getimagesize($png) ?: [null, null];
                $url = $storage->put(sprintf('workspaces/%s/assets/frames/%s.png', $scene->project->workspace_id, \Illuminate\Support\Str::uuid()), file_get_contents($png));
                $frame = \App\Models\Asset::query()->create([
                    'workspace_id'       => $scene->project->workspace_id,
                    'channel_id'         => $scene->project->channel_id,
                    'asset_type'         => 'image',
                    'title'              => 'Last frame of scene '.$previous->scene_order,
                    'storage_url'        => $url,
                    'thumbnail_url'      => $url,
                    'mime_type'          => 'image/png',
                    'dimensions_json'    => ['width' => $size[0], 'height' => $size[1]],
                    'tags'               => ['last_frame'],
                    'usage_count'        => 0,
                    'status'             => 'active',
                    'created_by_user_id' => $user->getKey(),
                ]);
                $visual->forceFill(['metadata_json' => array_merge($visual->metadata_json ?? [], ['last_frame_asset_id' => $frame->getKey()])])->save();
            } finally {
                @unlink($clip);
                @unlink($png);
            }
        }

        return response()->json(['data' => ['asset' => $this->serializeAsset($frame)], 'meta' => []]);
    }

    public function animate(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $validated = $request->validate([
            'tier'             => ['required', 'string', \Illuminate\Validation\Rule::in(['quick', 'balanced', 'premium', 'seedance_lite', 'seedance_pro', 'veo_fast', 'seedance_25', 'happywan', 'spokesperson'])],
            // Any length a model takes (owner, 2026-11-17): ReplicateI2VAdapter::lengthFor holds it to the model's own.
            'duration_seconds' => ['sometimes', 'integer', 'min:2', 'max:30'],
            // The clip's own sound (Veo, Seedance 2.5); the scene then plays it (voice_settings_json.clip_sound).
            'with_sound'       => ['sometimes', 'boolean'],
            // Beta: Seedance 2.5 makes the referenced person speak this scene's voiceover, lips in sync.
            'speak_voiceover'  => ['sometimes', 'boolean'],
            // A sample of the speaker's voice (HappyWan): the people say the lines in motion_prompt in that voice.
            'voice_sample_asset_id' => ['sometimes', 'nullable', 'integer'],
            // One sample per speaker, in the order the prompt names them (audio 1, audio 2).
            'voice_sample_asset_ids' => ['sometimes', 'nullable', 'array', 'min:1', 'max:4'],
            'voice_sample_asset_ids.*' => ['integer', 'distinct'],
            // Long enough for a segment's shots, cut seconds and lines (a whole exchange in one clip).
            'motion_prompt'    => ['sometimes', 'nullable', 'string', 'max:4000'],
            // Which lip-sync model renders a spokesperson clip. Ignored by the
            // other tiers, which are image-to-video and have no such choice.
            'lipsync_engine'   => ['sometimes', 'nullable', 'string',
                \Illuminate\Validation\Rule::in(array_keys((array) config('services.lipsync.engines', [])))],
            // User-chosen quality (resolution for i2v / mode for Kling). Resolved
            // against the tier's catalog; an unknown value falls back to default.
            'quality'          => ['sometimes', 'nullable', 'string', 'max:16'],
            // Likeness consent — required the first time a still is made to
            // speak on this scene. See the spokesperson gate below.
            'consent'          => ['sometimes', 'boolean'],
            // The new editor's AI video tab (2026-10-30): start from any image in the
            // workspace (an upload, a library picture) instead of the scene's own still.
            'source_asset_id'  => ['sometimes', 'nullable', 'integer'],
            // The still the clip ends on: a storyboard's end frame (2026-10-31). Only models that take a last frame.
            'end_asset_id'     => ['sometimes', 'nullable', 'integer'],
            // The editor already ran ClipPrecheck on this prompt and frames (clip-check below), so the job need not.
            'prechecked'       => ['sometimes', 'boolean'],
            // How the clip uses images (owner, 2026-11-16): none (from words alone), start, start_end, or reference
            // (up to four images it keeps the person or look of; not a frame). Absent = start, as before.
            'image_mode'            => ['sometimes', 'nullable', 'string', 'in:none,start,start_end,reference'],
            'reference_asset_ids'   => ['sometimes', 'array', 'max:9'],
            'reference_asset_ids.*' => ['integer'],
        ]);
        $imageMode = $validated['image_mode'] ?? 'start';
        $referenceAssets = collect();
        if ($imageMode === 'none' && ! \App\Services\Generation\Video\ReplicateI2VAdapter::takesNoImage($validated['tier'])) {
            return $this->error('needs_start_frame', 'This model needs a start frame. Pick Veo, Seedance or HappyWan to make a video from words alone.', 422);
        }
        if ($imageMode === 'reference') {
            if (! \App\Services\Generation\Video\ReplicateI2VAdapter::takesReferences($validated['tier'])) {
                return $this->error('no_references', 'This model can\'t follow reference images. Pick Seedance 2.5, Seedance 1 Lite or HappyWan.', 422);
            }
            $ids = array_values(array_unique(array_map('intval', $validated['reference_asset_ids'] ?? [])));
            $max = \App\Services\Generation\Video\ReplicateI2VAdapter::maxReferences($validated['tier']);
            if (count($ids) > $max) {
                return $this->error('too_many_references', "This model follows up to {$max} pictures in a clip; HappyWan takes 9.", 422);
            }
            $referenceAssets = \App\Models\Asset::query()->whereIn('id', $ids)->where('workspace_id', $user->workspace_id)->get()
                ->filter(fn ($a) => ! str_starts_with((string) $a->mime_type, 'video/') && $a->asset_type !== 'video')->values();
            if ($referenceAssets->isEmpty()) {
                return $this->error('bad_reference', 'Pick at least one image from your workspace to follow.', 422);
            }
        }
        $noFrames = in_array($imageMode, ['none', 'reference'], true);
        if ($noFrames) unset($validated['end_asset_id'], $validated['source_asset_id']);
        $endAsset = null;
        if (! empty($validated['end_asset_id'])) {
            if (! \App\Services\Generation\Video\ReplicateI2VAdapter::takesEndFrame($validated['tier'])) {
                return $this->error('no_end_frame', 'This model can\'t end on a chosen frame. Pick Kling, Veo, Seedance or HappyWan to make the video from a storyboard.', 422);
            }
            $endAsset = \App\Models\Asset::query()->whereKey((int) $validated['end_asset_id'])->where('workspace_id', $user->workspace_id)->first();
            if (! $endAsset || str_starts_with((string) $endAsset->mime_type, 'video/') || $endAsset->asset_type === 'video') {
                return $this->error('bad_reference', 'The end frame must be an image from your workspace.', 422);
            }
        }
        // Talking spokesperson (Fabric lip-sync) is a separate path: image +
        // the scene's voiceover -> lip-synced clip. Cost is LENGTH-BASED on the
        // voiceover (Fabric bills per second), not a 5/10s i2v bucket.
        $isSpokesperson = $validated['tier'] === 'spokesperson';
        // The length the model will render, which the price follows.
        $durationSeconds = \App\Services\Generation\Video\ReplicateI2VAdapter::lengthFor($validated['tier'], (int) ($validated['duration_seconds'] ?? 5));
        $withSound = ! empty($validated['with_sound']) && \App\Services\Generation\Video\ReplicateI2VAdapter::takesSound($validated['tier']);
        $speakAudio = null;
        $voiceSample = false;
        $sampleIds = array_values(array_map('intval', $validated['voice_sample_asset_ids'] ?? (! empty($validated['voice_sample_asset_id']) ? [$validated['voice_sample_asset_id']] : [])));
        if ($sampleIds !== []) {
            if (! empty($validated['speak_voiceover'])) {
                return $this->error('speak_or_sample', 'Use either speak_voiceover (the people say the scene\'s voiceover) or voice samples (they say the prompt\'s lines in those voices), not both.', 422);
            }
            if (! \App\Services\Generation\Video\NativeSpeech::applies($validated['tier']) || $imageMode !== 'reference') {
                return $this->error('sample_needs_reference', 'A voice sample needs HappyWan and pictures of the people to follow (image_mode reference).', 422);
            }
            $samples = \App\Models\Asset::query()->whereIn('id', $sampleIds)
                ->where('workspace_id', $user->workspace_id)->whereIn('asset_type', ['audio', 'music', 'sound'])->get()->filter(fn ($a) => $a->storage_url);
            if ($samples->count() !== count($sampleIds)) {
                return $this->error('invalid_voice_sample', 'Every voice sample must be an audio file in this workspace.', 422);
            }
            $speakAudio = $samples->firstWhere('id', $sampleIds[0]);
            if ($samples->contains(fn ($a) => (float) $a->duration_seconds > 30)) {
                return $this->error('voice_sample_too_long', 'Keep a voice sample under 30 s; 5 to 15 s of clear speech works best.', 422);
            }
            $voiceSample = true;
        }
        if (! empty($validated['speak_voiceover'])) {
            // HappyWan says the voiceover itself, every voice in it, from the reference pictures: a whole exchange in one
            // clip, with its cuts written in the prompt (owner, 2026-12-20, after Toonflow's segments).
            $speaker = $validated['tier'] === 'seedance_25' || \App\Services\Generation\Video\NativeSpeech::applies($validated['tier']);
            if (! $speaker || $imageMode !== 'reference') {
                return $this->error('speak_needs_reference', 'Speaking the voiceover needs Seedance 2.5 or HappyWan, and pictures of the people to follow.', 422);
            }
            $speakAudio = \App\Models\Asset::query()->find((int) data_get($scene->voice_settings_json, 'audio_asset_id', 0));
            if (! $speakAudio || data_get($scene->voice_settings_json, 'is_outdated') || data_get($scene->voice_settings_json, 'regenerating')) {
                return $this->error('no_voice', 'Make this scene\'s voiceover first: the person speaks it.', 422);
            }
            $spoken = (float) ($speakAudio->duration_seconds ?: $scene->duration_seconds ?: 0);
            if ($spoken > 30) {
                return $this->error('voice_too_long', 'This scene\'s voiceover runs '.round($spoken).' s; the model makes up to 30 s. Split the scene first.', 422);
            }
            $durationSeconds = \App\Services\Generation\Video\ReplicateI2VAdapter::lengthFor($validated['tier'], max(4, (int) ceil($spoken), (int) ($validated['duration_seconds'] ?? 0)));
        }

        // Must have a source still image to animate. On a RE-render the scene's
        // visual is already the animated/talking video, so fall back to the
        // preserved original still (animation_original_image_asset_id).
        $sourceAssetId = (int) ($scene->visual_asset_id ?? 0);
        $origStillId = (int) (data_get($scene->image_generation_settings_json, 'animation_original_image_asset_id') ?? 0);
        $sourceAsset = $sourceAssetId ? \App\Models\Asset::query()->find($sourceAssetId) : null;
        if (! $sourceAsset || str_starts_with((string) $sourceAsset->mime_type, 'video/') || $sourceAsset->asset_type === 'video') {
            // Current visual is a video (re-animate) — use the original still.
            $sourceAsset = $origStillId ? \App\Models\Asset::query()->find($origStillId) : null;
        }
        if (! empty($validated['source_asset_id'])) {
            $sourceAsset = \App\Models\Asset::query()
                ->whereKey((int) $validated['source_asset_id'])
                ->where('workspace_id', $user->workspace_id)
                ->first();
            if (! $sourceAsset || str_starts_with((string) $sourceAsset->mime_type, 'video/') || $sourceAsset->asset_type === 'video') {
                return $this->error('bad_reference', 'Pick an image from your workspace to start the video from.', 422);
            }
        }
        if ($noFrames && ! $isSpokesperson) {
            $sourceAsset = null;
        } elseif (! $sourceAsset || str_starts_with((string) $sourceAsset->mime_type, 'video/') || $sourceAsset->asset_type === 'video') {
            return $this->error('no_source_image', 'Generate a still image for this scene before animating.', 422);
        }
        // Spokesperson lip-syncs to the scene's voiceover — require it.
        $voiceoverSeconds = 0.0;
        if ($isSpokesperson) {
            if (data_get($scene->voice_settings_json, 'is_outdated') || data_get($scene->voice_settings_json, 'regenerating')) return $this->error('narration_not_ready', 'Wait for current narration to finish before lip-syncing.', 409);
            $audioId = (int) data_get($scene->voice_settings_json, 'audio_asset_id', 0);
            if (! $audioId) {
                return $this->error('no_voice', 'Generate the voiceover first — the talking spokesperson lip-syncs to the audio.', 422);
            }
            $audioAsset = \App\Models\Asset::query()->find($audioId);
            $voiceoverSeconds = (float) ($audioAsset?->duration_seconds ?: $scene->duration_seconds ?: 8);

            // Making a still speak is the point where a likeness starts saying
            // words it never said, so it carries the same attestation the
            // character flow takes on a reference photo. Asked once per scene:
            // re-rendering the lip-sync after a script or voice change is the
            // same face under the same attestation, and re-prompting there
            // would train people to click through it.
            // A scene already lip-synced before this gate shipped counts as
            // attested — re-rendering it is the same face under the same act,
            // and the one-click "regenerate lip-sync" button in the Visual tab
            // has nowhere to show a checkbox.
            $alreadySpokesperson = data_get($scene->image_generation_settings_json, 'animation_tier') === 'spokesperson';

            if (! data_get($scene->image_generation_settings_json, 'spokesperson_consent.at')
                && ! $alreadySpokesperson
                && empty($validated['consent'])) {
                return response()->json([
                    'error' => [
                        'code'    => 'consent_required',
                        'message' => 'Please confirm you have the rights and consent to make this person appear to speak.',
                        'context' => ['field' => 'consent'],
                    ],
                ], 422);
            }
        }

        $quality = null;
        if ($isSpokesperson) {
            // Length-based: Fabric bills per second of voiceover.
            $cost = CreditService::spokespersonCost($voiceoverSeconds, $validated['lipsync_engine'] ?? data_get($scene->image_generation_settings_json, 'lipsync_engine'));
        } else {
            // Tier × chosen quality (resolution/mode) × duration (10s = 2×).
            // Kling takes an end frame in pro mode only, so that is what is charged.
            $quality = CreditService::videoQuality($validated['tier'], $endAsset && $validated['tier'] === 'premium' ? 'pro' : ($validated['quality'] ?? null));
            $cost = CreditService::animationCost($validated['tier'], $quality, $durationSeconds, $withSound);
        }

        $balance = $this->credits->balance((int) $user->workspace_id);
        if ($balance < $cost) {
            return response()->json([
                'error' => [
                    'code'    => 'insufficient_credits',
                    'message' => "You need {$cost} credits to animate this scene. Your balance is {$balance}.",
                    'context' => ['balance' => $balance, 'required' => $cost, 'shortage' => $cost - $balance],
                ],
            ], 402);
        }

        // Concurrency guard — reject if an animation job is already running on this scene.
        $existing = $scene->image_generation_settings_json ?? [];
        if (! empty($existing['animation_in_progress'])) {
            $startedAt = isset($existing['animation_started_at'])
                ? \Carbon\Carbon::parse($existing['animation_started_at'])
                : null;
            $isStale = $startedAt === null || $startedAt->diffInMinutes(now()) >= 10;
            if (! $isStale) {
                return $this->error('animation_in_progress', 'Animation already running for this scene.', 409);
            }
        }

        // NOTE: credits are charged inside AnimateSceneJob now — the single
        // billing point for every animation path (manual, Cruise, one-shot,
        // chained). The balance check above gives the user instant feedback;
        // the job does the atomic deduct + refund-on-failure. Charging here too
        // would double-bill manual animations.

        // Lock the scene so the editor knows an animation is running.
        // Persist last-used settings too so the modal pre-fills on re-animate.
        $token = (string) \Illuminate\Support\Str::uuid();
        $scene->forceFill([
            'image_generation_settings_json' => array_merge($existing, [
                'animation_in_progress'      => true,
                'animation_last_error'       => null,
                'animation_tier'             => $validated['tier'],
                'animation_duration'         => $durationSeconds,
                'animation_quality'          => $quality,
                'animation_motion_prompt'    => $validated['motion_prompt'] ?? null,
                // How it uses images, so a resumed clip (the reaper) knows it has no start frame.
                'animation_image_mode'       => $imageMode,
                'animation_reference_asset_ids' => $referenceAssets->pluck('id')->all(),
                'animation_with_sound'       => $withSound,
                'animation_speak_audio_asset_id' => $speakAudio?->getKey(),
                'animation_voice_sample'     => $voiceSample,
                'animation_voice_sample_asset_ids' => $voiceSample ? $sampleIds : [],
                'animation_started_at'       => now()->toIso8601String(),
                'generation_token'           => $token,
            ], $isSpokesperson && ! data_get($existing, 'spokesperson_consent.at') ? [
                // First lip-sync on this scene — stamp who attested and when.
                'spokesperson_consent' => [
                    'at'      => now()->toIso8601String(),
                    'user_id' => (int) $user->getKey(),
                    'source_asset_id' => (int) $sourceAsset->getKey(),
                ],
            ] : []),
        ])->save();

        if ($isSpokesperson) {
            if (! empty($validated['lipsync_engine'])) {
                $scene->forceFill([
                    'image_generation_settings_json' => array_merge(
                        $scene->image_generation_settings_json ?? [],
                        ['lipsync_engine' => $validated['lipsync_engine']],
                    ),
                ])->save();
            }
            \App\Jobs\GenerateTalkingVideoJob::dispatch($scene->getKey(), $scene->project_id, $token, $sourceAsset->getKey());
        } else {
            \App\Jobs\AnimateSceneJob::dispatch(
                $scene->getKey(),
                $scene->project_id,
                $validated['tier'],
                $durationSeconds,
                $validated['motion_prompt'] ?? null,
                quality: $quality,
                // Pass the still we ALREADY resolved above. The job used to
                // re-derive it from visual_asset_id, which on a re-animate is
                // last run's video — so this guard passed while the job then
                // handed a video to an image-to-video model.
                sourceAssetId: $sourceAsset?->getKey(),
                endAssetId: $endAsset?->getKey(),
                prechecked: (bool) ($validated['prechecked'] ?? false),
                imageMode: $imageMode,
                referenceAssetIds: $referenceAssets->pluck('id')->all(),
                withSound: $withSound,
                speakAudioAssetId: $speakAudio?->getKey(),
                voiceSample: $voiceSample,
                voiceSampleAssetIds: $voiceSample ? $sampleIds : [],
            );
        }

        return response()->json([
            'data' => [
                'scene'    => $this->serializeScene($scene->fresh()),
                'cost'     => $cost,
                'tier'     => $validated['tier'],
            ],
            'meta' => [],
        ]);
    }

    /**
     * The AI video tab's storyboard (2026-10-30): three stills of the shot, drawn from a reference (a picked image, else
     * the scene's own still, else the description alone), to approve before paying for motion. Charged and drawn by
     * DrawStoryboardJob; the price here is the one the job charges.
     */
    /**
     * The look before a clip is bought (ClipPrecheck, 2026-11-05), free: the prompt with its start frame (and end
     * frame, for a storyboard). Prompt problems come back fixed in "prompt"; frame problems are listed so the editor
     * can offer to redraw before anything is charged.
     */
    public function clipCheck(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }
        $validated = $request->validate([
            'motion_prompt'    => ['required', 'string', 'max:1000'],
            'duration_seconds' => ['sometimes', 'integer', 'min:2', 'max:30'],
            'source_asset_id'  => ['sometimes', 'nullable', 'integer'],
            'end_asset_id'     => ['sometimes', 'nullable', 'integer'],
            'image_mode'       => ['sometimes', 'nullable', 'string', 'in:none,start,start_end,reference'],
        ]);
        $mine = fn (?int $id) => $id ? \App\Models\Asset::query()->whereKey($id)->where('workspace_id', $user->workspace_id)->first() : null;
        $still = fn ($a) => $a && ! str_starts_with((string) $a->mime_type, 'video/') && $a->asset_type !== 'video' ? $a : null;
        $start = $still($mine($validated['source_asset_id'] ?? null))
            ?? $still(\App\Models\Asset::query()->find((int) ($scene->visual_asset_id ?? 0)))
            ?? $still(\App\Models\Asset::query()->find((int) (data_get($scene->image_generation_settings_json, 'animation_original_image_asset_id') ?? 0)));
        $images = [];
        // A video made from words or reference images has no frames to look at.
        if (in_array($validated['image_mode'] ?? null, ['none', 'reference'], true)) $start = null;
        foreach ([[$start, 'start'], [$start ? $still($mine($validated['end_asset_id'] ?? null)) : null, 'end']] as [$asset, $role]) {
            $bytes = $asset?->storage_url ? rescue(fn () => app(\App\Services\Media\StorageService::class)->get((string) $asset->storage_url), null, false) : null;
            if (is_string($bytes) && $bytes !== '') $images[] = ['bytes' => $bytes, 'role' => $role];
        }
        $r = app(\App\Services\Generation\ClipPrecheck::class)->check($validated['motion_prompt'], $images, 'editor', [
            'workspace_id' => (int) $user->workspace_id, 'seconds' => (int) ($validated['duration_seconds'] ?? 5), 'ref' => 'scene:'.$scene->getKey(),
        ]);

        return response()->json(['data' => [
            'prompt' => $r['prompt'], 'rewritten' => $r['rewritten'],
            'prompt_issues' => $r['prompt_issues'], 'frame_issues' => $r['frame_issues'],
        ]]);
    }

    public function storyboard(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $validated = $request->validate([
            'prompt'          => ['required', 'string', 'min:3', 'max:1000'],
            'model'           => ['sometimes', 'nullable', 'string', \Illuminate\Validation\Rule::in(\App\Jobs\DrawStoryboardJob::MODELS)],
            'source_asset_id' => ['sometimes', 'nullable', 'integer'],
            // How long the clip made from it will run, so the planned action fits.
            'seconds'         => ['sometimes', 'nullable', 'integer', 'min:3', 'max:10'],
        ]);
        $model = $validated['model'] ?? \App\Jobs\DrawStoryboardJob::DEFAULT_MODEL;

        $isImage = fn (?\App\Models\Asset $a): bool => $a !== null && $a->asset_type !== 'video' && ! str_starts_with((string) $a->mime_type, 'video/');
        if (! empty($validated['source_asset_id'])) {
            $reference = \App\Models\Asset::query()->whereKey((int) $validated['source_asset_id'])->where('workspace_id', $user->workspace_id)->first();
            if (! $isImage($reference)) {
                return $this->error('bad_reference', 'Pick an image from your workspace to draw the storyboard from.', 422);
            }
        } else {
            // The scene's own still: its picture now, or the still an earlier animation started from.
            $visual = $scene->visual_asset_id ? \App\Models\Asset::query()->find((int) $scene->visual_asset_id) : null;
            $originalId = (int) (data_get($scene->image_generation_settings_json, 'animation_original_image_asset_id') ?? 0);
            $original = $originalId ? \App\Models\Asset::query()->find($originalId) : null;
            $reference = $isImage($visual) ? $visual : ($isImage($original) ? $original : null);
        }

        $cost = \App\Jobs\DrawStoryboardJob::cost($model, $reference !== null);
        $balance = $this->credits->balance((int) $user->workspace_id);
        if ($balance < $cost) {
            return response()->json([
                'error' => [
                    'code'    => 'insufficient_credits',
                    'message' => "You need {$cost} credits to draw the storyboard. Your balance is {$balance}.",
                    'context' => ['balance' => $balance, 'required' => $cost, 'shortage' => $cost - $balance],
                ],
            ], 402);
        }

        $settings = $scene->image_generation_settings_json ?? [];
        $current = (array) ($settings['storyboard'] ?? []);
        if (($current['status'] ?? null) === 'drawing' && ! empty($current['started_at'])
            && \Carbon\Carbon::parse($current['started_at'])->diffInMinutes(now()) < 10) {
            return $this->error('storyboard_in_progress', 'A storyboard is already being drawn for this scene.', 409);
        }

        $token = (string) \Illuminate\Support\Str::uuid();
        $settings['storyboard'] = [
            'status'             => 'drawing',
            'token'              => $token,
            'prompt'             => $validated['prompt'],
            'model'              => $model,
            'reference_asset_id' => $reference?->getKey(),
            'frames'             => [],
            'error'              => null,
            'cost'               => $cost,
            'started_at'         => now()->toIso8601String(),
        ];
        $scene->forceFill(['image_generation_settings_json' => $settings])->save();

        \App\Jobs\DrawStoryboardJob::dispatch($scene->getKey(), $scene->project_id, $validated['prompt'], $model, $reference?->getKey(), $token, (int) ($validated['seconds'] ?? 5));

        return response()->json([
            'data' => ['scene' => $this->serializeScene($scene->fresh()), 'cost' => $cost],
            'meta' => [],
        ]);
    }

    /**
     * Re-generate background music for this scene via MusicGen.
     *
     * Same job the one-shot pipeline uses; the user can call this from
     * the editor's music panel to swap out the AI-generated track for
     * one matching a different mood. Pre-checks credits up front so a
     * busted balance gets a clear 402 instead of a half-billed retry.
     */
    public function regenerateMusic(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $validated = $request->validate([
            // Music mood seed for MusicGen. ~3-7 words, e.g. "calm acoustic"
            // or "upbeat indie pop". The wizard suggestion picker on the
            // frontend hands users a curated set; this endpoint also accepts
            // free-text.
            'mood'    => ['required', 'string', 'min:2', 'max:100'],
            'duration_seconds' => ['sometimes', 'integer', 'min:3', 'max:30'],
        ]);

        $cost = \App\Services\CreditService::AI_MUSIC;
        $balance = (new \App\Services\CreditService())->balance((int) $user->workspace_id);
        if ($balance < $cost) {
            return $this->error(
                'insufficient_credits',
                "Music regen costs {$cost} credits. You have {$balance}.",
                402,
            );
        }

        // A second run while the first is still going produces one track and
        // two charges. A customer hit exactly that: the editor gave up waiting
        // before the job's own timeout, told him it had failed, and the retry
        // he was invited to make bought him the same music twice.
        //
        // The lock outlives the job's timeout, and is released as soon as the
        // job finishes either way, so a genuine retry after a real failure is
        // never blocked for longer than the work could still be running.
        // Cache::add is put-if-absent and atomic, and unlike an atomic lock it
        // is released by the same key the job forgets.
        $claimed = \Illuminate\Support\Facades\Cache::add(
            \App\Jobs\GenerateAIMusicJob::inFlightKey((int) $scene->project_id),
            true,
            \App\Jobs\GenerateAIMusicJob::LOCK_SECONDS,
        );
        if (! $claimed) {
            return $this->error(
                'music_already_generating',
                'Music for this project is still being generated. It will appear here when it lands — no need to run it again.',
                409,
            );
        }

        $duration = (int) ($validated['duration_seconds'] ?? max(3, min(30, (int) ($scene->duration_seconds ?? 8))));

        \App\Jobs\GenerateAIMusicJob::dispatch(
            $scene->getKey(),
            (int) $scene->project_id,
            $validated['mood'],
            $validated['mood'],
            $duration,
        );

        return response()->json([
            'data' => [
                'status'  => 'queued',
                'scene_id' => $scene->getKey(),
                'mood'    => $validated['mood'],
                'estimated_cost' => $cost,
            ],
            'meta' => [],
        ]);
    }

    public function useAnimationFromHistory(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        if (data_get($scene->image_generation_settings_json, 'animation_in_progress') || data_get($scene->image_generation_settings_json, 'in_progress')) {
            return $this->error('generation_in_progress', 'Wait for or cancel the current generation before restoring a clip.', 409);
        }

        $validated = $request->validate([
            'asset_id' => ['required', 'integer'],
        ]);

        // Asset must exist in this workspace AND appear in this scene's history.
        $settings = $scene->image_generation_settings_json ?? [];
        $history = is_array($settings['animation_history'] ?? null) ? $settings['animation_history'] : [];
        $inHistory = collect($history)->contains(fn ($h) => (int) ($h['asset_id'] ?? 0) === (int) $validated['asset_id']);
        if (! $inHistory) {
            return $this->error('not_in_history', 'That animation is no longer in this scene\'s history.', 422);
        }

        $asset = \App\Models\Asset::query()
            ->whereKey($validated['asset_id'])
            ->where('workspace_id', $user->workspace_id)
            ->first();
        if (! $asset) {
            return $this->error('asset_missing', 'The animation video is no longer available.', 410);
        }

        $scene->forceFill([
            'visual_asset_id' => $asset->getKey(),
            'image_generation_settings_json' => array_merge($settings, [
                'animation_video_asset_id' => $asset->getKey(),
            ]),
        ])->save();

        return response()->json([
            'data' => ['scene' => $this->serializeScene($scene->fresh())],
            'meta' => [],
        ]);
    }

    public function cancelAnimation(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $settings = $scene->image_generation_settings_json ?? [];
        if (empty($settings['animation_in_progress'])) {
            return $this->error('no_active_animation', 'No animation is currently running for this scene.', 422);
        }

        $refund = (int) ($settings['animation_cost'] ?? 0);
        if ($refund > 0) {
            $this->credits->grant((int) $user->workspace_id, $refund, "animation_cancelled:scene_{$sceneId}");
        }

        // Flip the cancel flag; AnimateSceneJob honours it when Replicate eventually
        // returns (we don't kill Replicate's prediction, just discard the result).
        $scene->forceFill([
            'image_generation_settings_json' => array_merge($settings, [
                'animation_in_progress'    => false,
                'animation_cancel_requested' => true,
                'animation_cancelled_at'   => now()->toIso8601String(),
                // A cancel is a notice, not an error: as an error it blocked export until the scene was regenerated.
                'animation_last_error'     => null,
                'animation_notice'         => 'Cancelled by user. Credits refunded.',
            ]),
        ])->save();

        return response()->json([
            'data' => [
                'scene'           => $this->serializeScene($scene->fresh()),
                'refunded_credits' => $refund,
            ],
            'meta' => [],
        ]);
    }

    public function revertAnimation(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);
        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        $settings = $scene->image_generation_settings_json ?? [];
        $originalId = $settings['animation_original_image_asset_id'] ?? null;
        if (! $originalId) {
            return $this->error('nothing_to_revert', 'This scene has no preserved original image to revert to.', 422);
        }

        // Confirm the asset still exists and belongs to this workspace.
        $original = \App\Models\Asset::query()
            ->whereKey($originalId)
            ->where('workspace_id', $user->workspace_id)
            ->first();
        if (! $original) {
            return $this->error('original_missing', 'The original image is no longer available.', 410);
        }

        $scene->forceFill([
            'visual_asset_id' => $original->getKey(),
            'image_generation_settings_json' => array_merge($settings, [
                // Switch the active visual back to the still, but KEEP the
                // original-still id + the clip history so the editor can show
                // "still + every clip" as switchable cards. Nothing is deleted.
                'animation_video_asset_id' => null,
                'animation_reverted_at'    => now()->toIso8601String(),
            ]),
        ])->save();

        return response()->json([
            'data' => ['scene' => $this->serializeScene($scene->fresh())],
            'meta' => [],
        ]);
    }

    public function destroy(Request $request, int $sceneId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scene = $this->resolveScene($sceneId, $user);

        if (! $scene) {
            return $this->error('not_found', 'Scene not found.', 404);
        }

        DB::transaction(function () use ($scene): void {
            $projectId = $scene->project_id;
            $remainingSceneIds = Scene::query()
                ->where('project_id', $projectId)
                ->whereKeyNot($scene->getKey())
                ->orderBy('scene_order')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            $scene->delete();
            $this->syncSceneOrder((int) $projectId, $remainingSceneIds);
        });

        return response()->json([
            'data' => [
                'deleted' => true,
            ],
            'meta' => [],
        ]);
    }

    private function resolveScene(int $sceneId, User $user): ?Scene
    {
        return Scene::query()
            ->with('project')
            ->whereKey($sceneId)
            ->whereHas('project', function ($query) use ($user): void {
                $query->where('workspace_id', $user->workspace_id);
            })
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeScene(Scene $scene): array
    {
        $visualAsset = $scene->visual_asset_id
            ? Asset::query()->whereKey($scene->visual_asset_id)->first()
            : null;

        $audioAssetId = (int) data_get($scene->voice_settings_json, 'audio_asset_id', 0);
        $audioAsset = $audioAssetId > 0
            ? Asset::query()->whereKey($audioAssetId)->where('workspace_id', $scene->project->workspace_id)->first()
            : null;

        $soundAsset = $scene->sound_asset_id
            ? Asset::query()->whereKey($scene->sound_asset_id)->first()
            : null;

        return [
            'id' => $scene->getKey(),
            'project_id' => $scene->project_id,
            'scene_order' => $scene->scene_order,
            'scene_type' => $scene->scene_type,
            'label' => $scene->label,
            'script_text' => $scene->script_text,
            'duration_seconds' => $scene->duration_seconds,
            'voice_profile_id' => $scene->voice_profile_id,
            'voice_settings' => $scene->voice_settings_json,
            'voice_settings_json' => $scene->voice_settings_json,
            'caption_settings' => $scene->caption_settings_json,
            'caption_settings_json' => $scene->caption_settings_json,
            'visual_type' => $scene->visual_type,
            'visual_asset_id' => $scene->visual_asset_id,
            'character_id' => $scene->character_id,
            'character_ids' => $scene->character_ids,
            'visual_prompt' => $scene->visual_prompt,
            'visual_style' => $scene->visual_style,
            'custom_visual_style' => $scene->custom_visual_style,
            'image_generation_settings' => $this->normalizeImageGenerationSettings($scene),
            'motion_settings' => $scene->motion_settings_json,
            'transition_rule' => $scene->transition_rule,
            'status' => $scene->status,
            'locked_fields' => $scene->locked_fields_json,
            'locked_fields_json' => $scene->locked_fields_json,
            'sound_asset_id' => $scene->sound_asset_id,
            'sound_settings_json' => $scene->sound_settings_json,
            'visual_asset' => $visualAsset ? $this->serializeAsset($visualAsset) : null,
            'audio_asset' => $audioAsset ? $this->serializeAsset($audioAsset) : null,
            'sound_asset' => $soundAsset ? $this->serializeAsset($soundAsset) : null,
            'created_at' => $scene->created_at?->toIso8601String(),
            'updated_at' => $scene->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAsset(Asset $asset): array
    {
        $thumbnailUrl = trim((string) $asset->thumbnail_url);
        return [
            'id' => $asset->getKey(),
            'asset_type' => $asset->asset_type,
            'title' => $asset->title,
            'storage_url' => $this->assetUrl($asset),
            'thumbnail_url' => ($thumbnailUrl !== '' && (str_starts_with($thumbnailUrl, 'data:') || ! $this->isB2Url($thumbnailUrl))) ? $thumbnailUrl : null,
            'duration_seconds' => $asset->duration_seconds,
            'mime_type' => $asset->mime_type,
            'tags' => $asset->tags ?? [],
            'transcript_text' => $asset->transcript_text,
            'transcription_status' => $asset->transcription_status,
            'metadata_json' => $asset->metadata_json,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeImageGenerationSettings(Scene $scene): ?array
    {
        $settings = is_array($scene->image_generation_settings_json) ? $scene->image_generation_settings_json : null;

        if (! $settings) {
            return $settings;
        }

        if (
            $scene->visual_type === 'ai_image' &&
            $scene->visual_asset_id !== null &&
            (int) ($settings['asset_id'] ?? 0) === (int) $scene->visual_asset_id &&
            empty($settings['in_progress'])
        ) {
            $settings['needs_visual'] = false;
            $settings['last_error'] = null;
        }

        // Enrich animation_history entries with signed video + thumbnail URLs so the
        // editor can render previews without an extra round-trip per item.
        if (! empty($settings['animation_history']) && is_array($settings['animation_history'])) {
            $assetIds = collect($settings['animation_history'])->pluck('asset_id')->filter()->all();
            $assets = Asset::query()->whereIn('id', $assetIds)->get()->keyBy('id');
            $settings['animation_history'] = array_map(function (array $h) use ($assets) {
                $asset = $assets->get((int) ($h['asset_id'] ?? 0));
                if ($asset) {
                    $h['video_url']     = $this->assetUrl($asset);
                    $h['thumbnail_url'] = $asset->thumbnail_url ? $this->assetUrlFromPath($asset, (string) $asset->thumbnail_url) : null;
                }
                return $h;
            }, $settings['animation_history']);
        }

        // Storyboard frames with viewable URLs (the AI video tab shows them to approve).
        if (! empty($settings['storyboard']['frames']) && is_array($settings['storyboard']['frames'])) {
            $frameAssets = Asset::query()->whereIn('id', collect($settings['storyboard']['frames'])->pluck('asset_id')->filter()->all())->get()->keyBy('id');
            $settings['storyboard']['frames'] = array_values(array_map(function ($f) use ($frameAssets) {
                $asset = $frameAssets->get((int) ($f['asset_id'] ?? 0));
                return $asset ? $f + ['image_url' => $this->assetUrl($asset)] : $f;
            }, $settings['storyboard']['frames']));
        }
        unset($settings['storyboard']['token']);

        // The preserved original still, enriched, so the editor renders it as
        // the first switchable card alongside the animation clips.
        $stillId = (int) ($settings['animation_original_image_asset_id'] ?? 0);
        if ($stillId > 0) {
            $still = Asset::query()->whereKey($stillId)->first();
            if ($still) {
                $settings['animation_original_image'] = [
                    'asset_id'      => $still->getKey(),
                    'thumbnail_url' => $still->thumbnail_url
                        ? $this->assetUrlFromPath($still, (string) $still->thumbnail_url)
                        : $this->assetUrl($still),
                    'image_url'     => $this->assetUrl($still),
                ];
            }
        }

        return $settings;
    }

    private function assetUrlFromPath(Asset $asset, string $path): ?string
    {
        $storage = app(\App\Services\Media\StorageService::class);
        $isStored = $storage->extractPath($path) !== null;
        if (! $isStored) return $path;
        return \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'media.assets.content', now()->addMinutes((int) config('media.signed_url_ttl_minutes', 720)), ['assetId' => $asset->getKey()]
        );
    }

    private function assetUrl(Asset $asset): ?string
    {
        $storageUrl = trim((string) $asset->storage_url);

        if ($storageUrl === '') {
            return null;
        }

        if ($this->isB2Url($storageUrl) || $this->shouldProxyAudio($asset)) {
            return URL::temporarySignedRoute(
                'media.assets.content',
                now()->addMinutes((int) config('media.signed_url_ttl_minutes', 720)),
                ['assetId' => $asset->getKey()]
            );
        }

        return $storageUrl;
    }

    private function isB2Url(string $url): bool
    {
        return app(StorageService::class)->isManagedUrl($url);
    }

    private function shouldProxyAudio(Asset $asset): bool
    {
        return (string) $asset->asset_type === 'audio'
            || str_starts_with((string) ($asset->mime_type ?? ''), 'audio/');
    }

    protected function error(string $code, string $message, int $status = 422): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Scene>  $scenes
     * @return array{previous:string,next:string,outline:string}
     */
    private function sceneContext($scenes, ?int $insertAfterSceneId = null): array
    {
        $ordered = $scenes->values();
        $previous = '';
        $next = '';

        if ($insertAfterSceneId !== null) {
            $index = $ordered->search(fn (Scene $scene): bool => (int) $scene->getKey() === $insertAfterSceneId);

            if ($index !== false) {
                $previous = trim((string) ($ordered->get($index)?->script_text ?: ''));
                $next = trim((string) ($ordered->get($index + 1)?->script_text ?: ''));
            }
        }

        $outline = $ordered
            ->map(function (Scene $scene): string {
                $label = trim((string) ($scene->label ?: 'Scene '.$scene->scene_order));
                $text = mb_substr(trim((string) ($scene->script_text ?: '')), 0, 90);

                return "{$label}: {$text}";
            })
            ->implode("\n");

        return [
            'previous' => $previous,
            'next' => $next,
            'outline' => $outline,
        ];
    }

    /**
     * @return array{previous:string,next:string,outline:string}
     */
    /**
     * One-line creative brief from the project's assistant_brief_json, fed to
     * the rewrite LLM so edits stay on-theme. 'n/a' when no brief exists yet.
     */
    private function projectBriefLine(?\App\Models\Project $project): string
    {
        $brief = is_array($project?->assistant_brief_json) ? $project->assistant_brief_json : [];
        $labels = ['theme' => 'Theme', 'topic' => 'Topic', 'tone' => 'Tone', 'recurring_subject' => 'Recurring subject'];
        $parts = [];
        foreach ($labels as $key => $label) {
            $v = trim((string) ($brief[$key] ?? ''));
            if ($v !== '') $parts[] = "{$label}: {$v}";
        }
        return $parts ? implode(' · ', $parts) : 'n/a';
    }

    private function sceneContextForScene(Scene $scene): array
    {
        $scenes = Scene::query()
            ->where('project_id', $scene->project_id)
            ->orderBy('scene_order')
            ->get();
        $ordered = $scenes->values();
        $index = $ordered->search(fn (Scene $row): bool => (int) $row->getKey() === (int) $scene->getKey());

        return [
            'previous' => $index !== false ? trim((string) ($ordered->get($index - 1)?->script_text ?: '')) : '',
            'next' => $index !== false ? trim((string) ($ordered->get($index + 1)?->script_text ?: '')) : '',
            'outline' => $scenes
                ->map(function (Scene $row): string {
                    $label = trim((string) ($row->label ?: 'Scene '.$row->scene_order));
                    $text = mb_substr(trim((string) ($row->script_text ?: '')), 0, 90);

                    return "{$label}: {$text}";
                })
                ->implode("\n"),
        ];
    }

    /**
     * @param  list<int>  $orderedSceneIds
     */
    private function syncSceneOrder(int $projectId, array $orderedSceneIds): void
    {
        if ($orderedSceneIds === []) {
            return;
        }

        $baseOrder = (int) Scene::query()
            ->where('project_id', $projectId)
            ->max('scene_order');
        $tempOffset = max($baseOrder, count($orderedSceneIds)) + 1000;

        foreach (array_values($orderedSceneIds) as $index => $sceneId) {
            Scene::query()
                ->where('project_id', $projectId)
                ->whereKey($sceneId)
                ->update([
                    'scene_order' => $tempOffset + $index,
                ]);
        }

        foreach (array_values($orderedSceneIds) as $index => $sceneId) {
            Scene::query()
                ->where('project_id', $projectId)
                ->whereKey($sceneId)
                ->update([
                    'scene_order' => $index + 1,
                ]);
        }
    }

    /** The first id in character_ids that is not an active character of this workspace, or null. */
    private function foreignCastMember(array $validated, int $workspaceId): ?int
    {
        $ids = array_values(array_unique(array_map('intval', $validated['character_ids'] ?? [])));
        if ($ids === []) {
            return null;
        }
        $found = Character::query()->whereIn('id', $ids)->where('workspace_id', $workspaceId)->where('status', 'active')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $missing = array_values(array_diff($ids, $found));

        return $missing[0] ?? null;
    }
}
