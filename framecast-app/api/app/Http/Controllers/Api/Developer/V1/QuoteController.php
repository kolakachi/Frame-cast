<?php

namespace App\Http\Controllers\Api\Developer\V1;

use App\Models\ApiQuote;
use App\Models\User;
use App\Services\CreditService;
use App\Services\Projects\ProjectCreationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Price a video before anything is spent.
 *
 * The validated request is frozen into the quote, so VideoController builds
 * exactly what was priced — a client cannot quote a stock video and create an
 * AI one under the same approval. Quoting is free.
 */
class QuoteController extends DeveloperController
{
    public function __construct(
        private readonly CreditService $credits,
        private readonly ProjectCreationService $creation,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspaceId = (int) $user->workspace_id;

        $input = $this->validated($request, [
            // A shot list (owner, 2026-12-18): each scene made as given, in order, with its own line, picture, character,
            // voice, length and motion. The content is then the lines, read word for word.
            'scenes' => ['nullable', 'array', 'min:1', 'max:'.\App\Services\ScenePacing::PARSER_HARD_LIMIT, 'prohibited_if:visual_mode,waveform'],
            'scenes.*.line' => ['nullable', 'string', 'max:1000'],
            'scenes.*.visual' => ['required_with:scenes', 'string', 'min:3', 'max:2000'],
            'scenes.*.character_id' => ['nullable', 'integer'],
            'scenes.*.character_ids' => ['nullable', 'array', 'max:3'],
            'scenes.*.character_ids.*' => ['integer', 'distinct'],
            'scenes.*.delivery' => ['nullable', 'in:narration,spoken'],
            'scenes.*.spoken_voice' => ['nullable', 'in:ours,model'],
            'scenes.*.voice_id' => ['nullable', 'string', 'max:255'],
            'scenes.*.duration_seconds' => ['nullable', 'integer', 'min:2', 'max:30'],
            'scenes.*.motion' => ['nullable', 'string', 'max:1000'],
            'scenes.*.label' => ['nullable', 'string', 'max:120'],
            'source_type' => ['required_without:scenes', Rule::in(LookupController::SOURCE_TYPES)],
            'content' => ['required_without:scenes', 'string', 'max:10000'],
            'image_asset_ids' => ['required_if:source_type,images', 'prohibited_unless:source_type,images', 'array', 'min:1', 'max:15'],
            'image_asset_ids.*' => ['integer'],
            'visual_mode' => ['required', Rule::in(LookupController::VISUAL_MODES)],
            'visual_style' => ['nullable', 'prohibited_if:visual_mode,stock', 'prohibited_if:visual_mode,waveform', Rule::in(LookupController::visualStyles())],
            'custom_visual_style' => ['nullable', 'string', 'max:500', 'prohibited_if:visual_mode,stock', 'prohibited_if:visual_mode,waveform'],
            'duration_seconds' => ['nullable', 'integer', 'min:5', 'max:600'],
            'animate_tier' => ['required_if:visual_mode,ai_video', 'prohibited_unless:visual_mode,ai_video', Rule::in(CapabilitiesController::ANIMATE_TIERS)],
            'animation_pacing' => ['nullable', 'prohibited_unless:visual_mode,ai_video', Rule::in(['short', 'long'])],
            // The model's resolution or mode (get_capabilities lists each model's); absent = the model's default.
            'animate_quality' => ['nullable', 'string', 'max:16', 'prohibited_unless:visual_mode,ai_video'],
            'audiogram' => ['nullable', 'array', 'prohibited_unless:visual_mode,waveform'],
            'audiogram.style' => ['nullable', 'string', 'max:64'],
            'audiogram.color' => ['nullable', 'string', 'max:16'],
            'audiogram.bg' => ['nullable', 'string', 'max:32'],
            'aspect_ratio' => ['nullable', Rule::in(CapabilitiesController::ASPECT_RATIOS)],
            'tone' => ['nullable', 'string', 'max:64'],
            'title' => ['nullable', 'string', 'max:255'],
            'content_goal' => ['nullable', 'string', 'max:255'],
            'voice_id' => ['nullable', 'string', 'max:255'],
            'brand_kit_id' => ['nullable', 'integer'],
            'channel_id' => ['nullable', 'integer'],
            'niche_id' => ['nullable', 'integer'],
            'character_id' => ['nullable', 'integer'],
            'music_asset_id' => ['nullable', 'integer'],
            'languages' => ['nullable', 'array', 'min:1', 'max:5'],
            'languages.*' => [Rule::in(LookupController::LANGUAGES)],
            'platform_target' => ['nullable', Rule::in(LookupController::PLATFORM_TARGETS)],
            'allow_script_edit' => ['nullable', 'boolean'],
            // Words on screen (default on, as social video expects). false = none on any scene: a film, or a video
            // captioned elsewhere (2026-12-20: a shot list had no way to say so, and every scene burned captions in).
            'captions' => ['nullable', 'boolean'],
        ]);

        if (! empty($input['animate_tier']) && ! empty($input['animate_quality'])
            && ($options = CreditService::VIDEO_PRICING[$input['animate_tier']]['options'] ?? null) && ! isset($options[$input['animate_quality']])) {
            return $this->fail('invalid_animate_quality', 'This model takes '.implode(', ', array_keys($options)).'.', 422, ['animate_tier' => $input['animate_tier'], 'animate_quality' => $input['animate_quality']]);
        }

        $planned = null;
        if (! empty($input['scenes'])) {
            $planned = [];
            // Validated nested data comes back keyed by position but built rule by rule (shots with a line first), so
            // the order is restored from the keys.
            $rows = $input['scenes'];
            ksort($rows);
            foreach (array_values($rows) as $i => $row) {
                $scene = array_filter([
                    'line' => trim((string) ($row['line'] ?? '')),
                    'visual' => trim((string) $row['visual']),
                    'label' => trim((string) ($row['label'] ?? '')) ?: null,
                    'duration_seconds' => isset($row['duration_seconds']) ? (int) $row['duration_seconds'] : null,
                    'motion' => trim((string) ($row['motion'] ?? '')) ?: null,
                ], static fn ($v) => $v !== null);
                // Everyone in the shot (up to 3), each brought by their own reference sheet; the first is the shot's
                // main character. character_id alone is a cast of one (owner, 2026-12-19: two-shots kept one face).
                $cast = array_values(array_unique(array_map('intval', array_filter(array_merge(
                    ! empty($row['character_id']) ? [$row['character_id']] : [], (array) ($row['character_ids'] ?? []))))));
                if (count($cast) > 3) return $this->fail('invalid_character', 'A shot holds at most 3 characters.', 422, ['scene' => $i + 1]);
                if ($cast) {
                    $characters = \App\Models\Character::query()->whereIn('id', $cast)->where('workspace_id', $workspaceId)->where('status', 'active')->get()->keyBy('id');
                    $missing = array_values(array_diff($cast, $characters->keys()->all()));
                    if ($missing) return $this->fail('invalid_character', 'No such character in this workspace.', 422, ['scene' => $i + 1, 'character_id' => $missing[0]]);
                    $scene['character_id'] = $cast[0];
                    if (count($cast) > 1) $scene['character_ids'] = $cast;
                    $scene['character_has_photo'] = $characters->contains(fn ($c) => (bool) $c->reference_asset_id);
                }
                // Who says the line (owner, 2026-12-19): "spoken" = the character on screen says it, lip-synced to their
                // voice; "narration" = a voiceover. A line with a character is spoken unless the shot says otherwise.
                $delivery = (string) ($row['delivery'] ?? '') ?: ($cast && ($scene['line'] ?? '') !== '' ? 'spoken' : 'narration');
                if ($delivery === 'spoken' && ($scene['line'] ?? '') === '') {
                    return $this->fail('invalid_scenes', 'A spoken shot needs a line to say.', 422, ['scene' => $i + 1]);
                }
                if ($delivery === 'spoken' && ($input['visual_mode'] ?? null) !== 'ai_video') {
                    if (! empty($row['delivery'])) return $this->fail('invalid_scenes', 'Spoken lines are said by the character in a clip: use visual_mode ai_video, or delivery narration.', 422, ['scene' => $i + 1]);
                    $delivery = 'narration';
                }
                $scene['delivery'] = $delivery;
                // A model that speaks the line itself (HappyWan, NativeSpeech, owner 2026-12-19): in our voice unless the
                // shot asks for the model's, and in a clip long enough to say it.
                if ($delivery === 'spoken' && \App\Services\Generation\Video\NativeSpeech::applies($input['animate_tier'] ?? null)) {
                    $scene['spoken_voice'] = (string) ($row['spoken_voice'] ?? '') ?: 'ours';
                    $scene['duration_seconds'] = \App\Services\Generation\Video\NativeSpeech::clipSeconds(
                        \App\Services\Projects\PlannedScenes::clipSeconds($scene, $input['animation_pacing'] ?? null), (string) $scene['line']);
                }
                if (! empty($row['voice_id'])) {
                    $sceneVoice = VoiceController::resolve($workspaceId, (string) $row['voice_id']);
                    if (! $sceneVoice) return $this->fail('invalid_voice', 'No such voice in this workspace. List voices with GET /voices.', 422, ['scene' => $i + 1, 'voice_id' => $row['voice_id']]);
                    $scene['voice'] = ['voice_id' => $sceneVoice->provider_voice_key, 'provider' => $sceneVoice->provider];
                }
                $planned[] = $scene;
            }
            if (collect($planned)->every(fn ($s) => ($s['line'] ?? '') === '')) {
                return $this->fail('invalid_scenes', 'At least one scene needs a line to say.', 422);
            }
            // A shot list is read word for word, in its own order.
            $input['source_type'] = 'script';
            $input['content'] = collect($planned)->pluck('line')->filter()->implode("\n\n");
            $input['allow_script_edit'] = false;
        }

        // Everything the quote points at must be this workspace's. The
        // creation service checks again; refusing here gives a clear code.
        $chosen = [];
        $own = [
            'brand_kit_id' => [\App\Models\BrandKit::class, 'brand_kit', null],
            'channel_id' => [\App\Models\Channel::class, 'channel', 'active'],
            'character_id' => [\App\Models\Character::class, 'character', 'active'],
        ];
        foreach ($own as $field => [$model, $label, $status]) {
            if (empty($input[$field])) continue;
            $row = $model::query()->whereKey($input[$field])->where('workspace_id', $workspaceId)->when($status, fn ($q) => $q->where('status', $status))->first();
            if (! $row) {
                return $this->fail('invalid_'.$label, "No such {$label} in this workspace.", 422, [$field => $input[$field]]);
            }
            $chosen[$label] = ['id' => $row->getKey(), 'name' => $row->name];
        }
        if (! empty($input['niche_id'])) {
            $niche = \App\Models\Niche::query()->find($input['niche_id']);
            if (! $niche) {
                return $this->fail('invalid_niche', 'No such niche. List niches with GET /niches.', 422, ['niche_id' => $input['niche_id']]);
            }
            $chosen['niche'] = ['id' => $niche->getKey(), 'name' => $niche->name];
        }
        if (! empty($input['music_asset_id'])) {
            $music = \App\Models\Asset::query()->whereKey($input['music_asset_id'])->where('workspace_id', $workspaceId)->where('asset_type', 'music')->first();
            if (! $music) {
                return $this->fail('invalid_music', 'No such music track in this workspace. List with GET /library?type=music.', 422, ['music_asset_id' => $input['music_asset_id']]);
            }
            $chosen['music'] = ['id' => $music->getKey(), 'name' => $music->title];
        }
        if (! empty($input['image_asset_ids'])) {
            $ids = array_values(array_unique(array_map('intval', $input['image_asset_ids'])));
            $found = \App\Models\Asset::query()->whereIn('id', $ids)->where('workspace_id', $workspaceId)->where('asset_type', 'image')->count();
            if ($found !== count($ids)) {
                return $this->fail('invalid_images', 'Every image must be an image in this workspace\'s library (GET /library?type=image).', 422, ['image_asset_ids' => $ids]);
            }
            $chosen['images'] = ['count' => count($ids)];
        }

        $voice = null;
        if (! empty($input['voice_id'])) {
            $voice = VoiceController::resolve($workspaceId, (string) $input['voice_id']);
            if (! $voice) {
                return $this->fail('invalid_voice', 'No such voice in this workspace. List voices with GET /voices.', 422, ['voice_id' => $input['voice_id']]);
            }
        }

        if ($error = $this->creation->validateSourceContent($input['source_type'], $input['content'])) {
            return $this->fail('invalid_source_content', $error, 422);
        }

        $duration = $planned
            ? (int) collect($planned)->sum(fn ($s) => $s['duration_seconds'] ?? \App\Services\Projects\PlannedScenes::seconds((string) ($s['line'] ?? '')))
            : (int) ($input['duration_seconds'] ?? 60);
        $maxDuration = $this->credits->maxDurationSeconds($workspaceId);
        if ($maxDuration !== null && $duration > $maxDuration) {
            $plan = $this->credits->planTier($workspaceId);

            return $this->fail('plan_duration_exceeded',
                "Your {$plan} plan caps video length at {$maxDuration}s; {$duration}s was requested.",
                422, ['plan' => $plan, 'max_duration_seconds' => $maxDuration, 'requested' => $duration]);
        }

        // The store() payload this quote will be created with. Field names
        // follow the dashboard's create request; the API's are the friendlier
        // aliases above.
        $audiogram = $input['audiogram'] ?? null;
        $payload = array_filter([
            'source_type' => $input['source_type'],
            'source_content_raw' => $input['content'],
            'source_image_asset_ids' => ! empty($input['image_asset_ids']) ? array_values(array_unique(array_map('intval', $input['image_asset_ids']))) : null,
            'visual_generation_mode' => $input['visual_mode'],
            'visual_style' => $input['visual_style'] ?? null,
            'custom_visual_style' => $input['custom_visual_style'] ?? null,
            'waveform_settings_json' => $audiogram ? array_filter([
                'audiogram_style' => $audiogram['style'] ?? null, 'audiogram_color' => $audiogram['color'] ?? null, 'audiogram_bg' => $audiogram['bg'] ?? null,
            ]) : null,
            'duration_target_seconds' => $duration,
            'animate_tier' => $input['animate_tier'] ?? null,
            'animation_pacing' => $input['animation_pacing'] ?? null,
            'animate_quality' => $input['animate_quality'] ?? null,
            'planned_scenes' => $planned,
            'aspect_ratio' => $input['aspect_ratio'] ?? '9:16',
            'tone' => $input['tone'] ?? null,
            'title' => $input['title'] ?? null,
            'content_goal' => $input['content_goal'] ?? null,
            'voice_settings_json' => $voice ? ['voice_id' => $voice->provider_voice_key] : null,
            'brand_kit_id' => $input['brand_kit_id'] ?? null,
            'channel_id' => $input['channel_id'] ?? null,
            'niche_id' => $input['niche_id'] ?? null,
            'character_id' => $input['character_id'] ?? null,
            'languages' => $input['languages'] ?? null,
            'platform_target' => $input['platform_target'] ?? null,
            'allow_script_edit' => $input['allow_script_edit'] ?? null,
            // Captions and background music are off unless asked for (owner, 2026-12-21): captions: true turns captions
            // on, a music_asset_id adds that track; no track is picked on the caller's behalf.
            'captions' => $input['captions'] ?? false,
            'auto_music' => false,
            // Not a store() field: applied to the project right after create.
            'music_asset_id' => $input['music_asset_id'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);

        $estimate = $planned ? \App\Services\Projects\PlannedScenes::estimate($planned, $payload['visual_generation_mode'], $payload['animate_tier'] ?? null,
            $payload['animate_quality'] ?? null, $payload['animation_pacing'] ?? null, $voice?->provider_voice_key, ! empty($input['character_id']))
            : $this->credits->estimateProject(
            sourceType: $payload['source_type'],
            sourceContent: $payload['source_content_raw'],
            visualMode: $payload['visual_generation_mode'],
            durationSeconds: $duration,
            animateTier: $payload['animate_tier'] ?? null,
            animationPacing: $payload['animation_pacing'] ?? null,
            animateQuality: $payload['animate_quality'] ?? null,
            voiceId: $voice?->provider_voice_key,
            usesCharacter: ! empty($input['character_id']),
        );

        $quote = ApiQuote::query()->create([
            'id' => ApiQuote::newId(),
            'workspace_id' => $workspaceId,
            'api_key_id' => $request->attributes->get('api_key_id'),
            'created_by_user_id' => $user->getKey(),
            'payload_json' => $payload + ['__kind' => 'video'],
            'credits_min' => $estimate['credits_min'],
            'credits_max' => $estimate['credits_max'],
            'expires_at' => now()->addMinutes(ApiQuote::TTL_MINUTES),
        ]);

        $balance = $this->credits->balance($workspaceId);

        return response()->json(['data' => [
            'quote_id' => $quote->getKey(),
            'credits' => [
                'min' => $estimate['credits_min'],
                'max' => $estimate['credits_max'],
                'mid' => $estimate['credits_mid'],
                'breakdown' => $estimate['breakdown'],
            ],
            'scenes' => ['min' => $estimate['scenes_min'], 'max' => $estimate['scenes_max']],
            'balance' => $balance,
            // Creation requires the balance to cover the maximum, not the
            // minimum: an integration cannot top up mid-render.
            'can_afford' => $balance >= $estimate['credits_max'],
            'shortage' => max(0, $estimate['credits_max'] - $balance),
            'expires_at' => $quote->expires_at->toIso8601String(),
            'voice' => $voice ? VoiceController::serialize($voice) : null,
            // What the quote resolved to, by name, so the user can be shown it.
            'chosen' => $chosen ?: null,
            'request' => $input,
        ], 'meta' => []], 201);
    }
}
