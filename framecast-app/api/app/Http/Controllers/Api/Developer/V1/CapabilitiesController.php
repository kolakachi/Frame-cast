<?php

namespace App\Http\Controllers\Api\Developer\V1;

use App\Models\User;
use App\Services\AnimatedShotPlan;
use App\Services\CreditService;
use App\Services\Generation\Image\ImageAdapterFactory;
use App\Services\WorkspaceUsageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What this workspace may ask for through the API, and what it costs.
 *
 * The lists here are the pilot contract — a deliberate subset of what the
 * dashboard accepts — and QuoteController validates against the same
 * constants, so a client that reads this cannot be told "yes" here and "no"
 * at the quote. No billing, member or key data.
 */
class CapabilitiesController extends DeveloperController
{
    public const SOURCE_TYPES = ['prompt', 'script'];
    public const VISUAL_MODES = ['stock', 'ai_images', 'ai_video'];
    public const ANIMATE_TIERS = ['quick', 'balanced', 'premium', 'seedance_lite', 'seedance_pro', 'veo_fast', 'seedance_25', 'happywan'];
    public const ASPECT_RATIOS = ['9:16', '1:1', '16:9'];

    public function __construct(
        private readonly CreditService $credits,
        private readonly WorkspaceUsageService $usage,
        private readonly ImageAdapterFactory $images,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspaceId = (int) $user->workspace_id;

        $aiPerScene = $this->images->costFor(null);
        $aiVideoPerScene = [];
        foreach (self::ANIMATE_TIERS as $tier) {
            $aiVideoPerScene[$tier] = $aiPerScene + CreditService::animationCost(
                $tier,
                CreditService::videoQuality($tier, null),
                AnimatedShotPlan::requestSeconds(null),
            );
        }

        $key = ($id = $request->attributes->get('api_key_id')) ? \App\Models\ApiKey::query()->find($id) : null;

        return response()->json(['data' => [
            'delivery' => ['execution' => 'app_handoff', 'actions' => DeliveryController::ACTIONS, 'external_delivery_via_api' => false, 'preflight' => 'POST /videos/{id}/delivery/handoff', 'requires_in_app_confirmation' => true],
            'app_only' => ['scene_deletion', 'character_deletion', 'voice_profile_deletion', 'preset_creation_and_deletion', 'assistant_undo', 'assistant_conversation_reset', 'assistant_brief_editing', 'assistant_auto_apply_preferences'],
            // Which way to make a video (owner, 2026-10-09): Weave unless the user asks for Classic.
            'default_path' => [
                'video' => 'weave',
                'weave' => 'weave_start → weave_status → weave_approve (price shown and approved) → weave_status. Any branded short video up to 30 s, including UGC-style ads and edits to a Create video (weave_reply).',
                'classic_only_when' => ['the user asks for Classic, the composer or a scene-by-scene video', 'the video is an existing Classic project (a numeric video id)', 'the user wants UGC Ads takes: several actors or hooks to test, or an ad analysed', 'longer than 30 seconds'],
            ],
            'plan' => $this->credits->planTier($workspaceId),
            'credits' => ['balance' => $this->credits->balance($workspaceId)],
            'limits' => [
                'max_duration_seconds' => $this->credits->maxDurationSeconds($workspaceId),
                'exports_remaining_this_month' => $this->usage->exportsRemaining($user),
                'quote_ttl_minutes' => \App\Models\ApiQuote::TTL_MINUTES,
                'max_active_videos' => (int) config('developer.limits.max_active_videos'),
                'requests_per_minute' => ['reads' => (int) config('developer.limits.reads_per_minute'), 'writes' => (int) config('developer.limits.writes_per_minute')],
            ],
            // Only when called with a key: its own lifetime and ceiling.
            'key' => $key ? [
                'name' => $key->name,
                'expires_at' => $key->expires_at?->toIso8601String(),
                'spend_cap_credits' => $key->spend_cap_credits,
                'spent_this_month' => $key->spentThisMonth(),
            ] : null,
            'video' => [
                'source_types' => LookupController::SOURCE_TYPES,
                'visual_modes' => LookupController::VISUAL_MODES,
                'options' => 'GET /options for styles, platforms, languages and every other key; GET /brand-kits, /channels, /niches, /characters, /library?type=image|music|video',
                'animate_tiers' => self::ANIMATE_TIERS,
                // Each model by name, its resolutions (or modes) as animate_quality, the default, and the credits a
                // 5-second clip costs at each (longer clips cost more on per-second models), plus what it can do.
                'animate_models' => collect(self::ANIMATE_TIERS)->mapWithKeys(fn ($tier) => [$tier => array_filter([
                    'label' => CreditService::VIDEO_PRICING[$tier]['label'] ?? ['quick' => 'Wan 2.5'][$tier] ?? $tier,
                    'qualities' => isset(CreditService::VIDEO_PRICING[$tier]) ? collect(CreditService::VIDEO_PRICING[$tier]['options'])
                        ->map(fn ($o, $q) => CreditService::animationCost($tier, (string) $q, 5))->all() : null,
                    'default_quality' => CreditService::VIDEO_PRICING[$tier]['default'] ?? null,
                    'clip_seconds' => \App\Services\Generation\Video\ReplicateI2VAdapter::LENGTHS[$tier] ?? null,
                    'makes_sound' => \App\Services\Generation\Video\ReplicateI2VAdapter::takesSound($tier),
                    'from_words_alone' => \App\Services\Generation\Video\ReplicateI2VAdapter::takesNoImage($tier),
                    'follows_reference_images' => \App\Services\Generation\Video\ReplicateI2VAdapter::takesReferences($tier),
                    'ends_on_a_frame' => \App\Services\Generation\Video\ReplicateI2VAdapter::takesEndFrame($tier),
                ], fn ($v) => $v !== null)])->all(),
                'animation_pacing' => ['short', 'long'],
                'aspect_ratios' => self::ASPECT_RATIOS,
                'duration_seconds' => ['min' => 5, 'max' => 600, 'default' => 60],
                'language_default' => 'en',
                'voice_default_id' => \App\Services\Generation\TTS\GeminiVoices::DEFAULT_VOICE,
                'voices' => 'GET /voices',
            ],
            'costs' => [
                'unit' => 'credits',
                'script_and_breakdown' => CreditService::SCRIPT + CreditService::BREAKDOWN,
                'voice_per_scene' => CreditService::ttsCostForEngine(\App\Services\Generation\TTS\RoutingTTSAdapter::engineFor('', [])),
                'export' => CreditService::EXPORT,
                'visual_per_scene' => [
                    'stock' => CreditService::STOCK,
                    'ai_images' => $aiPerScene,
                    'ai_video' => $aiVideoPerScene,
                ],
            ],
        ], 'meta' => []]);
    }
}
