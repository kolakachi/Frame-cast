<?php

namespace App\Services;

use App\Models\CreditLedgerEntry;
use App\Models\Project;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CreditService
{
    // Credit costs — single source of truth.
    // LOCKED to spec/CREDIT_CALIBRATION.md (Option B): peg 1 credit = $0.004 of
    // COGS → round(COGS ÷ $0.004) = uniform ~60% margin on images/audio; VIDEO
    // is the one deliberate exception, held at ~50% (round(COGS ÷ $0.005)).
    // Everything non-AI (script/breakdown/stock/export) is included = 0.
    public const SCRIPT     = 0;   // included
    public const BREAKDOWN  = 0;   // included
    public const STOCK      = 0;   // included — per scene (stock video/image/audiogram)
    public const TTS        = 1;   // per scene, OpenAI tts-1 (~$0.001 COGS, 1cr floor)
    // Gemini 3.1 Flash TTS — the default expressive engine. Token-priced
    // upstream ($2/1M input, $0.04/1K output); a typical short-form scene
    // (~8-12s) lands near ~$0.012 COGS → 3cr (~75% margin, 1cr=$0.01 retail).
    // Actual per-call COGS is recorded via ApiUsageService for recalibration.
    public const TTS_GEMINI = 3;   // per scene, Gemini 3.1 Flash TTS (~$0.012 COGS)
    // Chatterbox (Resemble) cloned-voice synthesis — flat ~$0.009/run on
    // Replicate regardless of length → 2cr (~78% margin, 1cr=$0.01 retail).
    public const TTS_CLONE  = 2;   // per scene, Chatterbox cloned voice (~$0.009 COGS)
    public const AI_MEDIUM    = 16;  // per scene, gpt-image-1 medium (~$0.063 COGS)
    public const AI_HIGH      = 63;  // per scene, gpt-image-1 high (~$0.25 COGS)
    public const AI_CHARACTER = 50;  // per scene, OpenAI gpt-image-2 /edits (~$0.20 COGS, character + reference image)
    // Reading ONE scanned PDF page with a vision model, at detail=high.
    // Measured on a real rendered page (A4 @150dpi): 36,857 input + 292 output
    // tokens on gpt-4o-mini = ~$0.0057 COGS, which at the standard peg
    // (COGS / $0.004) is 1.43 -> 1 credit.
    //
    // detail=high is not optional. At detail=low the same page costs ~9x less
    // but transcribes INACCURATELY — fluently inventing plausible words rather
    // than failing visibly, which is the worst outcome for a document reader.
    // Token count scales with page dimensions, so this is calibrated for
    // roughly A4; unusually large pages cost more.
    public const PDF_VISION_PAGE = 1;

    /**
     * Hard ceiling on vision pages read from ONE document, whatever the plan.
     *
     * Plan limits control monthly generosity; this controls blast radius. An
     * "unlimited" plan otherwise means a single upload of a 5,000-page scanned
     * archive is 5,000 credits and ~$28 of COGS in one action, with no human
     * decision between the click and the bill. Unlimited should mean "as many
     * documents as you like", not "any one document can be arbitrarily large".
     */
    // 60, down from 200: units arrive as ~2.5MB rendered slices that one
    // worker pass must hold; 200 would be ~500MB of base64 and no realistic
    // memory_limit survives it. Raise only alongside batched rendering.
    public const PDF_VISION_MAX_PER_DOCUMENT = 60;

    /**
     * Plans whose exports jump the queue.
     *
     * "Top priority queue" is advertised on the Agency card and specified in
     * PRD.md ("Higher tier jobs are dequeued first"), but was never built:
     * every export was created with priority 0 and nothing ordered by it.
     */
    public const PRIORITY_EXPORT_TIERS = ['pro', 'agency', 'enterprise', 'scale', 'appsumo_agency', 'lifetime_agency', 'launch_bundle', 'launch_agency'];

    /**
     * Queue an export should run on.
     *
     * Laravel drains `--queue=a,b` strictly left to right, so putting priority
     * work on its own queue name IS the priority mechanism — no custom dequeue
     * logic, no polling, nothing to keep in sync. The workers list
     * exports-priority ahead of exports.
     */
    public static function exportQueueFor(?string $planTier, ?array $addons = null): string
    {
        // Or a Launchpad product that includes priority rendering, bought on top of another plan.
        return in_array((string) $planTier, self::PRIORITY_EXPORT_TIERS, true) || ($addons['priority_render'] ?? null) === true
            ? 'exports-priority'
            : 'exports';
    }

    /** Numeric priority stored on the export row, for display and reporting. */
    public static function exportPriorityFor(?string $planTier): int
    {
        return in_array((string) $planTier, self::PRIORITY_EXPORT_TIERS, true) ? 10 : 0;
    }

    /**
     * Credit cost for a TTS engine name (see RoutingTTSAdapter::engineFor).
     * Mirrors GenerateTTSJob::ttsBilling, which keys off the provider the
     * adapter actually returned — this is the pre-flight side of the same
     * pricing, used to quote a bulk re-record before anything runs.
     */
    /**
     * Credits, ledger operation and upstream cost for a narration, from the
     * provider key the TTS adapter reports. One table for every path that
     * records a narration (queued job, in-request regeneration).
     *
     * @return array{0:int,1:string,2:?float}
     */
    public static function ttsBillingFor(string $providerKey): array
    {
        if (str_contains($providerKey, 'chatterbox')) {
            return [self::TTS_CLONE, 'tts:clone', self::cogsUsd('tts:chatterbox')];
        }
        if (str_contains($providerKey, 'gemini')) {
            return [self::TTS_GEMINI, 'tts:gemini', self::cogsUsd('tts:gemini')];
        }

        return [self::TTS, 'tts', self::cogsUsd('tts')];
    }

    /**
     * What one line in this voice costs, the way GenerateTTSJob bills it: by the engine the voice routes to (Gemini 3,
     * a clone its rate, OpenAI 1). The assistant quoted a flat 1 credit for every re-record (fix A2, 2026-10-28).
     */
    public static function ttsCostForVoice(?string $voiceId, array $options = []): int
    {
        return self::ttsCostForEngine(\App\Services\Generation\TTS\RoutingTTSAdapter::engineFor(
            (string) ($voiceId ?: \App\Services\Generation\TTS\GeminiVoices::DEFAULT_VOICE), $options));
    }

    public static function ttsCostForEngine(string $engine): int
    {
        return match ($engine) {
            'chatterbox' => self::TTS_CLONE,
            'gemini'     => self::TTS_GEMINI,
            default      => self::TTS,
        };
    }

    /**
     * Scanned pages we'll read from one document for this plan.
     *
     * Always an int: null in PLAN_LIMITS means "no plan limit", never "no
     * ceiling". Centralised because both the dry-run estimate and the job must
     * agree — if they diverge, users are quoted one number and charged another.
     */
    public static function pdfVisionPageCap(?string $planTier): int
    {
        // Product decision (2026-08-31): the CREDITS are the limiter, not the
        // plan tier. A document quotes what it actually needs — a 21-section
        // sheet is 21 credits on any plan — and the per-document ceiling below
        // exists only as blast-radius protection. The per-tier
        // pdf_vision_page_limit values were deleted in 2026-09: nothing read
        // them, yet they rode to the browser in the capabilities payload
        // looking authoritative (Free read as "0 vision pages"). A number that
        // means nothing is worse than no number.
        return self::PDF_VISION_MAX_PER_DOCUMENT;
    }

    public const AI_MUSIC     = 2;   // per scene, Replicate MusicGen (~$0.01 COGS) — 50%

    // Image-to-video animation tiers — base clip; 10s = 2×. Recalibrated to
    // real per-second COGS at the PINNED resolution (CREDIT_CALIBRATION.md §12,
    // 2026-06-14). Resolutions pinned in ReplicateI2VAdapter so cost is fixed.
    public const VIDEO_QUICK    = 50;   // Wan 2.5 i2v @480p, 5s (~$0.25) — 50%
    public const VIDEO_BALANCED = 35;   // Hailuo 2.3-fast @768p, 6s (~$0.19) — 46%
    public const VIDEO_PREMIUM  = 100;  // Kling 2.1 pro mode, 5s (~$0.45) — 55%
    public const VIDEO_SEEDANCE_LITE = 30;   // Seedance 1 Lite @720p, 5s (~$0.18) — 40%
    public const VIDEO_SEEDANCE_PRO  = 125;  // Seedance 1 Pro @1080p, 5s (~$0.75) — 40%
    // Veo 3.1 Fast bills PER SECOND ($0.10/s without audio), so its buckets are
    // 4s and 8s — the only pair the model offers where long is exactly 2× short,
    // which keeps the universal ×2 long-clip rule honest.
    public const VIDEO_VEO_FAST      = 80;   // Veo 3.1 Fast @720p, 4s (~$0.40) — 50%
    public const VIDEO_SEEDANCE_25   = 105;  // Seedance 2.5 @480p, 5s (~$0.514) — 51%
    public const VIDEO_HAPPYWAN      = 51;   // HappyWan @480p, 5s ($0.25 at OpenRouter) — Seedance 2.5's margin
    // Spokesperson (VEED Fabric) is PER-SECOND — Fabric bills per second, so
    // any flat charge sells long clips below cost (see spokespersonCost). The
    // constant is the 5s minimum, used as the pre-flight/estimate default.
    // Video-to-video restyle, priced per output second PER ENGINE — the
    // engines' upstream rates differ by 2-3x. Luma Modify (Ray-2) runs
    // ~\$0.10-0.30/s; Runway Aleph 2 bills \$0.336/s flat. At ~\$0.015-0.02
    // per credit sold, the old flat 8cr/s was at or below cost.
    // One-full-video UGC on Veo 3.1 Fast with native audio (~\$0.15/s
    // upstream): the presenter speaks in the generation itself.
    // Keyed by engine: Seedance 2.5 bills \$0.2312/s at 720p, Veo 3.1
    // Fast ~\$0.15/s — the price difference is real and shown honestly.
    // veo_hq = google/veo-3.1 non-fast: \$0.40/s with audio upstream.
    // 50%-margin floor: 2 x COGS / \$0.014 (the cheapest pack's per-credit
    // price), so margin holds >=50% for every pack. Seedance 720p \$0.2312/s,
    // Veo-fast \$0.15/s, Veo-3.1 \$0.40/s (all with audio).
    // Gemini Omni 1.1 bills \$0.15/s at 720p — the same as Veo 3.1 Fast, but
    // it takes reference_images, so a cast presenter no longer has to go to
    // veo_hq at 58. Length is the model's to choose, so the quote reserves
    // ReplicateVeoAdapter::OMNI_MAX_SECONDS and refunds what is not used.
    public const VIDEO_ONESHOT_PER_SECOND = ['seedance25' => 33, 'veo' => 22, 'veo_hq' => 58, 'omni' => 22];

    /** A one-take video model's credits a second: ours above, or one of the OpenRouter models (UgcVideoModels). */
    public static function oneshotPerSecond(string $engine): int
    {
        if ($engine === \App\Services\Ugc\UgcFabric::ENGINE) return \App\Services\Ugc\UgcFabric::perSecond();
        return (int) (self::VIDEO_ONESHOT_PER_SECOND[$engine] ?? \App\Services\Ugc\UgcVideoModels::perSecond($engine));
    }

    // Sync Lipsync-2-Pro, on an Omni take's spoken seconds: about $0.0825/s, at the same 50% floor (2 x COGS / $0.014).
    public const VIDEO_LIPSYNC_PER_SECOND = 12;

    // Seedance at 480p (draft): ~\$0.1028/s upstream vs \$0.2312/s at 720p,
    // so half the rate, same margin structure.
    public const VIDEO_ONESHOT_SEEDANCE_DRAFT = 15; // 480p \$0.1028/s at the 50% floor

    public const VIDEO_RESTYLE_PER_SECOND = [
        'luma' => 15,
        'aleph2' => 30,
    ];

    public const VIDEO_SPOKESPERSON  = 120;  // 5s minimum — VEED Fabric 1.0 480p (image+audio lip-sync); real cost is per second, see spokespersonCost()

    // User-selectable quality per video tier. Each option = credits (~40–55%
    // margin) + base-clip COGS at that resolution/mode (CREDIT_CALIBRATION.md
    // §12/§13). `param` is the model input the resolved value is sent as. 10s
    // clips cost 2×. The VIDEO_* constants above mirror each tier's default.
    public const VIDEO_PRICING = [
        'quick' => [
            'label' => 'Wan 2.5', 'param' => 'resolution', 'default' => '480p',
            'options' => [
                '480p'  => ['cr' => 50,  'cogs' => 0.25],
                '720p'  => ['cr' => 100, 'cogs' => 0.50],
                '1080p' => ['cr' => 150, 'cogs' => 0.75],
            ],
        ],
        'seedance_lite' => [
            'label' => 'Seedance Lite', 'param' => 'resolution', 'default' => '720p',
            'options' => [
                '480p'  => ['cr' => 15, 'cogs' => 0.09],
                '720p'  => ['cr' => 30, 'cogs' => 0.18],
                '1080p' => ['cr' => 60, 'cogs' => 0.36],
            ],
        ],
        'veo_fast' => [
            // Same per-second price at either resolution, so 1080p is a free
            // upgrade — offered anyway so the choice is explicit.
            'label' => 'Veo 3.1 Fast', 'param' => 'resolution', 'default' => '720p',
            'options' => [
                '720p'  => ['cr' => 80, 'cogs' => 0.40],
                '1080p' => ['cr' => 80, 'cogs' => 0.40],
            ],
        ],
        'seedance_25' => [
            'label' => 'Seedance 2.5', 'param' => 'resolution', 'default' => '480p',
            'options' => [
                '480p' => ['cr' => 105, 'cogs' => 0.514],
                '720p' => ['cr' => 235, 'cogs' => 1.156],
            ],
        ],
        // Alibaba's HappyWan through OpenRouter (owner, 2026-12-18): $0.05 / $0.10 / $0.20 a second, sound included.
        // Charged at cost since 2026-12-19 (owner: "charge happywan video generation as is for now", after Higgsfield sold
        // it near list price): the provider's price at 1.15 cents a credit, as Create's at-cost work is (FAIR credits).
        'happywan' => [
            'label' => 'HappyWan', 'param' => 'resolution', 'default' => '720p',
            'options' => [
                '480p'  => ['cr' => 22,  'cogs' => 0.25],
                '720p'  => ['cr' => 44,  'cogs' => 0.50],
                '1080p' => ['cr' => 87,  'cogs' => 1.00],
            ],
        ],
        'balanced' => [
            'label' => 'Hailuo 2.3', 'param' => 'resolution', 'default' => '768p',
            'options' => [
                '768p'  => ['cr' => 35, 'cogs' => 0.19],
                '1080p' => ['cr' => 60, 'cogs' => 0.33],
            ],
        ],
        'seedance_pro' => [
            'label' => 'Seedance Pro', 'param' => 'resolution', 'default' => '1080p',
            'options' => [
                '480p'  => ['cr' => 25,  'cogs' => 0.15],
                '720p'  => ['cr' => 50,  'cogs' => 0.30],
                '1080p' => ['cr' => 125, 'cogs' => 0.75],
            ],
        ],
        'premium' => [
            'label' => 'Kling 2.1', 'param' => 'mode', 'default' => 'pro',
            'options' => [
                'standard' => ['cr' => 55,  'cogs' => 0.25],
                'pro'      => ['cr' => 100, 'cogs' => 0.45],
            ],
        ],
    ];
    public const EXPORT     = 0;   // included

    // Approximate upstream provider cost (COGS) in USD per operation. Stamped
    // onto credit_ledger.upstream_cost_usd at deduction time so future
    // recalibration runs on real spend data, not code comments
    // (CREDIT_CALIBRATION.md §2). Best-estimate per-unit cost; animation scales
    // ×2 for 10s clips (mirrors the credit cost).
    public const COGS_USD = [
        'ai_image:gpt-image-1'    => 0.063,
        'ai_image:gpt-image-2'    => 0.17,
        'ai_image:nano-banana'    => 0.039,
        'ai_image:nano-banana-pro' => 0.134,
        'ai_image:flux-schnell'   => 0.003,
        'ai_image:sdxl-lightning' => 0.003,
        'ai_image:character'      => 0.20,
        'tts'                     => 0.001,
        'tts:gemini'              => 0.012,
        'tts:chatterbox'          => 0.009,
        'music'                   => 0.01,
        'video:quick'             => 0.25,  // Wan 2.5 @480p, 5s ($0.05/s)
        'video:seedance_lite'     => 0.18,  // Seedance Lite @720p, 5s ($0.036/s)
        'video:balanced'          => 0.19,  // Hailuo 2.3-fast @768p, 6s
        'video:seedance_pro'      => 0.75,  // Seedance Pro @1080p, 5s ($0.15/s)
        'video:veo_fast'          => 0.40,  // Veo 3.1 Fast no-audio, 4s ($0.10/s)
        'video:seedance_25'       => 0.514, // Seedance 2.5 @480p non_video_in, 5s ($0.1028/s)
        'video:happywan'          => 0.25,  // HappyWan @480p via OpenRouter, 5s ($0.05/s)
        'video:premium'           => 0.45,  // Kling 2.1 pro, 5s ($0.09/s)
        'video:spokesperson'      => 0.64,  // Fabric 480p ~8s; actual scales per-second
    ];

    /** Best-estimate upstream USD cost for an op key (see COGS_USD). Null if unknown. */
    public static function cogsUsd(string $key): ?float
    {
        return self::COGS_USD[$key] ?? null;
    }

    /**
     * COGS a single credit is pegged to cover, for video.
     *
     * The file header sets this: everything non-video pegs at $0.004 for ~60%
     * margin, and video is the deliberate exception at $0.005 for ~50%. Named
     * here because lip-sync now derives its price from a per-second rate
     * rather than carrying hand-written buckets.
     */
    public const VIDEO_COGS_PER_CREDIT = 0.005;

    /** Shortest clip we bill for, so a two-word take still covers its own cost. */
    public const SPOKESPERSON_MIN_SECONDS = 5;

    /**
     * Per-second credit cost for a spokesperson (Fabric lip-sync) clip.
     *
     * This was three flat bands — 130 up to 8s, 240 up to 15s, 320 beyond —
     * and the last one was unbounded while the upstream bill is not. Fabric
     * charges $0.08 per second at 480p, so anything over about twenty seconds
     * was sold below cost: a 30-second take lost $0.80 and a 60-second take,
     * which direct_camera explicitly permits, lost $3.20. At 720p every length
     * lost money.
     *
     * 24 credits a second is $0.12 against $0.08 of COGS — the same ~50%
     * margin the bands were meant to hold, now held at every length instead of
     * only the short ones.
     */
    public static function spokespersonCost(float $seconds, ?string $engineKey = null): int
    {
        $billable = max(self::SPOKESPERSON_MIN_SECONDS, $seconds);
        $cogs = self::spokespersonCogsUsd($billable, $engineKey);

        // The standard video peg. The old buckets followed it up to 15s and
        // then stopped: 320 credits covers $1.60, while a 30s clip costs $2.40
        // and a 60s clip — which direct_camera permits — costs $4.80.
        return (int) ceil($cogs / self::VIDEO_COGS_PER_CREDIT);
    }

    /** Per-second rate the provider charges for an engine. */
    public static function lipsyncRateUsd(?string $engineKey = null): float
    {
        $engines = (array) config('services.lipsync.engines', []);
        $key = $engineKey && isset($engines[$engineKey])
            ? $engineKey
            : (string) config('services.lipsync.default', 'fabric');

        return (float) ($engines[$key]['cost_usd_per_second'] ?? $engines['fabric']['cost_usd_per_second'] ?? 0.08);
    }

    /** Upstream COGS (USD) for a spokesperson clip — the engine's rate × length. */
    public static function spokespersonCogsUsd(float $seconds, ?string $engineKey = null): float
    {
        return round(max(1.0, $seconds) * self::lipsyncRateUsd($engineKey), 4);
    }

    /** Resolve a requested video quality to a valid option for the tier (its default if unknown/absent). */
    public static function videoQuality(string $tier, ?string $quality): string
    {
        $cfg = self::VIDEO_PRICING[$tier] ?? null;
        if (! $cfg) {
            return (string) ($quality ?? '');
        }

        return isset($cfg['options'][$quality]) ? (string) $quality : (string) $cfg['default'];
    }

    /** The model input name a tier's quality is sent as: 'resolution' or, for Kling, 'kling_mode'. */
    public static function videoQualityParam(string $tier): string
    {
        return (self::VIDEO_PRICING[$tier]['param'] ?? 'resolution') === 'mode' ? 'kling_mode' : 'resolution';
    }

    /** Credit cost for a video tier at a given quality + duration (10s = 2×). */
    /**
     * Models billed by the second upstream, and the clip length their VIDEO_PRICING credits are for. Their price scales
     * with the length (owner, 2026-11-17: each model's own lengths, priced per second). The others keep 10 s = 2x.
     */
    public const VIDEO_PER_SECOND_BASE = ['veo_fast' => 4, 'seedance_lite' => 5, 'seedance_pro' => 5, 'seedance_25' => 5, 'happywan' => 5];

    /** What the clip's own sound adds: Veo Fast $0.15/s with it against $0.10/s; Seedance 2.5 one price (2026-11-17). */
    public const VIDEO_SOUND_MULTIPLIER = ['veo_fast' => 1.5, 'seedance_25' => 1.0, 'happywan' => 1.0];

    /** Credits for a clip: the tier's quality price, scaled to the length the model will render (and its sound). */
    public static function animationCost(string $tier, ?string $quality, int|float $seconds, bool $withSound = false): int
    {
        $cfg = self::VIDEO_PRICING[$tier] ?? null;
        if (! $cfg) {
            return self::VIDEO_QUICK * ($seconds >= 10 ? 2 : 1);
        }
        $q = self::videoQuality($tier, $quality);
        $cr = (int) ($cfg['options'][$q]['cr'] ?? self::VIDEO_QUICK);

        return (int) ceil($cr * self::videoLengthFactor($tier, $seconds, $withSound) - 1e-9);
    }

    /** Upstream COGS (USD) for a video tier at a given quality, length and sound. */
    public static function animationCogsUsd(string $tier, ?string $quality, int|float $seconds, bool $withSound = false): ?float
    {
        $cfg = self::VIDEO_PRICING[$tier] ?? null;
        if (! $cfg) {
            $base = self::cogsUsd('video:'.$tier) ?? self::cogsUsd('video:quick');
            return $base === null ? null : round($base * ($seconds >= 10 ? 2 : 1), 4);
        }
        $q = self::videoQuality($tier, $quality);
        $cogs = $cfg['options'][$q]['cogs'] ?? null;

        return $cogs === null ? null : round($cogs * self::videoLengthFactor($tier, $seconds, $withSound), 4);
    }

    /** How many base clips a request costs: by the second for VIDEO_PER_SECOND_BASE tiers, else 1 or 2 (from 10 s). */
    private static function videoLengthFactor(string $tier, int|float $seconds, bool $withSound): float
    {
        $length = \App\Services\Generation\Video\ReplicateI2VAdapter::lengthFor($tier, $seconds);
        $sound = $withSound && \App\Services\Generation\Video\ReplicateI2VAdapter::takesSound($tier)
            ? (self::VIDEO_SOUND_MULTIPLIER[$tier] ?? 1.0) : 1.0;
        $base = self::VIDEO_PER_SECOND_BASE[$tier] ?? null;

        return ($base ? $length / $base : ($length >= 10 ? 2 : 1)) * $sound;
    }

    // Monthly credit allocations per plan — sized for blended usage + breakage
    // (CREDIT_CALIBRATION.md §5). Clears ~50% margin even all-Kling worst case.
    public const PLAN_CREDITS = [
        'free'       => 0,      // one-time 200 via grant, never resets
        'ugc_pass'   => 0,      // 600 granted once at purchase, never refilled
        'starter'    => 2000,
        'creator'    => 4000,
        'pro'        => 6500,
        'agency'     => 13500,
        'enterprise' => 50000,
        // Lifetime tiers get NO monthly allocation. Their credits are a
        // one-time bucket in credits_topup, same as the AppSumo LTDs — a
        // recurring refill would both undercut the subscriptions and make the
        // per-licence cost unbounded.
        'lifetime_entry'   => 0,
        'lifetime_starter' => 0,
        'lifetime_creator' => 0,
        'lifetime_agency'  => 0,
        // Launchpad launch tiers: credits are granted once per product bought (LaunchCatalogue), never refilled.
        'launch_fe'     => 0,
        'launch_pro'    => 0,
        'launch_bundle' => 0,
        'launch_agency' => 0,
        // Legacy tier aliases
        'studio'     => 3000,   // mirrors creator
        'scale'      => 6500,   // mirrors pro
    ];

    /**
     * Tiers whose unused monthly credits carry forward at renewal instead of
     * being replaced. Advertised as "Credit rollover" on the Agency plan card
     * (marketing/index.html, help.html) and PRICING.md §5.
     *
     * Key present = rollover enabled. Value = the maximum multiple of the
     * monthly allocation the bucket may hold, or null for uncapped (which is
     * what the pricing page currently promises — it carries no qualifier). To
     * bound the liability later, set e.g. 'agency' => 3 and update the copy to
     * say "roll over for up to 3 months".
     */
    public const PLAN_ROLLOVER = [
        'agency' => null,
    ];

    /**
     * Credits the monthly bucket should hold after a renewal refill.
     *
     * Non-rollover tiers replace the bucket (unused credits are forfeited);
     * rollover tiers add the new allocation on top of what's left, optionally
     * capped. Callers must pass the CURRENT monthly balance.
     */
    public static function refilledMonthlyCredits(string $planTier, int $currentMonthly): int
    {
        $allocation = self::PLAN_CREDITS[$planTier] ?? 0;

        if (! array_key_exists($planTier, self::PLAN_ROLLOVER)) {
            return $allocation;
        }

        $total = max(0, $currentMonthly) + $allocation;
        $capMultiplier = self::PLAN_ROLLOVER[$planTier];

        return $capMultiplier === null
            ? $total
            : min($total, $allocation * $capMultiplier);
    }

    // Per-plan resource caps + capability flags. Free-tier gates exist to
    // make the free trial feel real ("publish one video, see the moat") but
    // stop short of supporting a real workflow ("more characters, more
    // channels, publish to social"). Upgrade-path levers, not punishment.
    //
    // null = unlimited.
    // pdf_page_limit        — pages we'll READ from an uploaded PDF (text: free).
    // Two numbers because the costs differ by an order of magnitude: text
    // extraction is free, vision is billed per page. One combined limit would
    // either strangle the cheap path or leave the expensive one exposed.
    // null = unlimited.
    // ugc_takes_month caps generated UGC takes per calendar month. It exists
    // because the cheapest text-led shape can quote zero credits and export is
    // included, so without a cap that path is a finished video for free with
    // nothing bounding the volume. Null = no cap.
    public const PLAN_LIMITS = [
        'free'       => ['max_duration_seconds' => 60,  'max_characters' => 0,  'max_brand_kits' => 1,  'max_channels' => 1, 'social_publishing' => true, 'pdf_page_limit' => 5, 'ugc_takes_month' => 3, 'custom_characters' => false, 'ugc_ads' => false, 'api_access' => true],
        // UGC Test Pass — $9 once. Buys the UGC gate and nothing else: every
        // other allowance stays at Free. Seedance only and 15s a take are
        // enforced in UgcController, since neither is a plan-limit shape.
        'ugc_pass'   => ['max_duration_seconds' => 60,  'max_characters' => 1,  'max_brand_kits' => 1,  'max_channels' => 1, 'social_publishing' => false, 'pdf_page_limit' => 5, 'ugc_takes_month' => 2, 'custom_characters' => true,  'ugc_ads' => true, 'api_access' => true],
        'starter'    => ['max_duration_seconds' => 180, 'max_characters' => 3,  'max_brand_kits' => 1,  'max_channels' => 1, 'social_publishing' => true, 'pdf_page_limit' => 20, 'ugc_takes_month' => 30, 'custom_characters' => true , 'ugc_ads' => true, 'api_access' => true],
        'creator'    => ['max_duration_seconds' => 300, 'max_characters' => 10, 'max_brand_kits' => 3,  'max_channels' => 3, 'social_publishing' => true, 'pdf_page_limit' => 50, 'ugc_takes_month' => 60, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        'pro'        => ['max_duration_seconds' => 600, 'max_characters' => 50, 'max_brand_kits' => 10, 'max_channels' => 10,'social_publishing' => true, 'pdf_page_limit' => 150, 'ugc_takes_month' => 150, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        'agency'     => ['max_duration_seconds' => 600, 'max_characters' => null,'max_brand_kits' => null,'max_channels' => null,'social_publishing' => true, 'pdf_page_limit' => null, 'ugc_takes_month' => null, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        'enterprise' => ['max_duration_seconds' => 600, 'max_characters' => null,'max_brand_kits' => null,'max_channels' => null,'social_publishing' => true, 'pdf_page_limit' => null, 'ugc_takes_month' => null, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        'studio'     => ['max_duration_seconds' => 300, 'max_characters' => 10, 'max_brand_kits' => 3,  'max_channels' => 3, 'social_publishing' => true, 'pdf_page_limit' => 50, 'ugc_takes_month' => 60, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        'scale'      => ['max_duration_seconds' => 600, 'max_characters' => 50, 'max_brand_kits' => 10, 'max_channels' => 10,'social_publishing' => true, 'pdf_page_limit' => 150, 'ugc_takes_month' => 150, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        // AppSumo LTD tiers — own limits (they differ from the subscription
        // tiers of the same name), one-time credit bucket, never renews.
        'appsumo_starter' => ['max_duration_seconds' => 180, 'max_characters' => 2,  'max_brand_kits' => 1,    'max_channels' => 1,    'social_publishing' => true, 'pdf_page_limit' => 20, 'ugc_takes_month' => 30, 'custom_characters' => true , 'ugc_ads' => true, 'api_access' => true],
        'appsumo_creator' => ['max_duration_seconds' => 300, 'max_characters' => 5,  'max_brand_kits' => 5,    'max_channels' => 3,    'social_publishing' => true, 'pdf_page_limit' => 50, 'ugc_takes_month' => 60, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        'appsumo_agency'  => ['max_duration_seconds' => 600, 'max_characters' => 10, 'max_brand_kits' => null, 'max_channels' => null, 'social_publishing' => true, 'pdf_page_limit' => null, 'ugc_takes_month' => 150, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        // Direct lifetime tiers ($89/$199/$399). Same product as the AppSumo
        // LTDs, sold from our own checkout — identical limits, separate keys so
        // reporting can tell the two cohorts apart.
        'lifetime_starter' => ['max_duration_seconds' => 180, 'max_characters' => 2,  'max_brand_kits' => 1,    'max_channels' => 1,    'social_publishing' => true, 'pdf_page_limit' => 20, 'ugc_takes_month' => 30, 'custom_characters' => true , 'ugc_ads' => true, 'api_access' => true],
        'lifetime_creator' => ['max_duration_seconds' => 300, 'max_characters' => 5,  'max_brand_kits' => 5,    'max_channels' => 3,    'social_publishing' => true, 'pdf_page_limit' => 50, 'ugc_takes_month' => 60, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        'lifetime_agency'  => ['max_duration_seconds' => 600, 'max_characters' => 10, 'max_brand_kits' => null, 'max_channels' => null, 'social_publishing' => true, 'pdf_page_limit' => null, 'ugc_takes_month' => 150, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        // The sales.wyvstudio.com entry offer ($69 once, 4,000 credits; owner, 2026-10-13): the lifetime Creator's access
        // with a smaller bucket. Its own key so the one-time bucket swap (KelviqService::lifetimeBucket) and reporting
        // never confuse it with the $199 Creator.
        'lifetime_entry'   => ['max_duration_seconds' => 300, 'max_characters' => 5,  'max_brand_kits' => 5,    'max_channels' => 3,    'social_publishing' => true, 'pdf_page_limit' => 50, 'ugc_takes_month' => 60, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true],
        // Launchpad launch tiers (owner-approved offers, 2026-10-12; revised 2026-10-21). Set only by LaunchpadService;
        // bumps and stacked purchases reach a workspace through workspaces.plan_addons, merged in limitsFor(). They spell
        // out every gate, including the ones other tiers take from GATE_DEFAULTS. FE is the composer only; Pro adds
        // Create, UGC and 10 templates; the Bundle has everything with agency features but 10 templates and 5 characters;
        // Agency has everything.
        'launch_fe'     => ['max_duration_seconds' => 60,  'max_characters' => 0,  'max_brand_kits' => 1, 'max_channels' => 0,    'social_publishing' => false, 'pdf_page_limit' => 20,   'ugc_takes_month' => 0,   'custom_characters' => false, 'ugc_ads' => false, 'api_access' => false, 'create' => false, 'reference_style' => false, 'series' => false, 'batch_variations' => 0, 'sample_vault' => 0,  'max_client_workspaces' => 0,  'priority_render' => false],
        'launch_pro'    => ['max_duration_seconds' => 90,  'max_characters' => 1,  'max_brand_kits' => 1, 'max_channels' => 1,    'social_publishing' => true,  'pdf_page_limit' => 50,   'ugc_takes_month' => 30,  'custom_characters' => true,  'ugc_ads' => true,  'api_access' => true,  'create' => true,  'reference_style' => true,  'series' => false, 'batch_variations' => 0, 'sample_vault' => 10, 'max_client_workspaces' => 0,  'priority_render' => false],
        'launch_bundle' => ['max_duration_seconds' => 90,  'max_characters' => 5,  'max_brand_kits' => 5, 'max_channels' => null, 'social_publishing' => true,  'pdf_page_limit' => 150,  'ugc_takes_month' => 150, 'custom_characters' => true,  'ugc_ads' => true,  'api_access' => true,  'create' => true,  'reference_style' => true,  'series' => true,  'batch_variations' => 3, 'sample_vault' => 10, 'max_client_workspaces' => 50, 'priority_render' => true],
        'launch_agency' => ['max_duration_seconds' => 300, 'max_characters' => 50, 'max_brand_kits' => null, 'max_channels' => null, 'social_publishing' => true, 'pdf_page_limit' => null, 'ugc_takes_month' => 150, 'custom_characters' => true, 'ugc_ads' => true, 'api_access' => true, 'create' => true, 'reference_style' => true, 'series' => true, 'batch_variations' => 3, 'sample_vault' => null, 'max_client_workspaces' => 30, 'priority_render' => true],
    ];

    /**
     * Gates added for the Launchpad launch, at what every tier that does not name them gets: exactly today's
     * behaviour. null = not limited here (the feature's existing rule applies: e.g. priority rendering still follows
     * PRIORITY_EXPORT_TIERS, client workspaces still follow canOwnClients).
     */
    public const GATE_DEFAULTS = [
        'create'                => true,
        'reference_style'       => true,
        'series'                => true,
        'batch_variations'      => null,
        'sample_vault'          => null,
        'max_client_workspaces' => null,
        'priority_render'       => null,
    ];

    /**
     * Every plan limit and flag a workspace has: its tier's row (gates it does not name at GATE_DEFAULTS), with what
     * its owned Launchpad products add (plan_addons) merged in generously. A client workspace has its agency's.
     */
    public static function limitsFor(?Workspace $workspace): array
    {
        if ($workspace?->parent_workspace_id && $workspace->parent) {
            $workspace = $workspace->parent;
        }
        $tier = (string) ($workspace?->plan_tier ?? 'free');
        $base = array_replace(self::GATE_DEFAULTS, self::PLAN_LIMITS[$tier] ?? self::PLAN_LIMITS['free']);
        $limits = $base;
        $addons = (array) ($workspace?->plan_addons ?? []);
        if ($addons !== []) {
            $limits = \App\Services\Launch\LaunchCatalogue::generous($base, array_intersect_key($addons, $base));
            // Here null is "today's rule" (the client tiers), not "no limit": an allowance bought on top is the number.
            if ($base['max_client_workspaces'] === null && (int) ($addons['max_client_workspaces'] ?? 0) > 0) {
                $limits['max_client_workspaces'] = $addons['max_client_workspaces'];
            }
        }

        return $limits;
    }

    /**
     * Resolve a plan-level limit/flag for a workspace by id. Falls back to
     * the 'free' row if the workspace's tier isn't recognised.
     *
     * Use the typed helpers below where possible — this is the raw form.
     */
    public function limitFor(int $workspaceId, string $key): mixed
    {
        return self::limitsFor(Workspace::find($workspaceId))[$key] ?? null;
    }

    public function maxDurationSeconds(int $workspaceId): ?int
    {
        $v = $this->limitFor($workspaceId, 'max_duration_seconds');
        return $v === null ? null : (int) $v;
    }

    public function canPublishToSocial(int $workspaceId): bool
    {
        return (bool) $this->limitFor($workspaceId, 'social_publishing');
    }

    public function planTier(int $workspaceId): string
    {
        $workspace = Workspace::find($workspaceId);
        return (string) ($workspace?->plan_tier ?? 'free');
    }

    /**
     * Credits always belong to the agency, never to a client workspace.
     *
     * Resolving here rather than at every call site means the 200-odd places
     * that ask about credits never learn that sub-accounts exist — and cannot
     * get it wrong one at a time.
     */
    /**
     * Operations that move credits rather than consume them.
     *
     * Funding a client debits the agency and credits the client; neither side
     * has spent anything, and counting either as spend told an agency that a
     * client it had just topped up had already burned the money.
     */
    public const NON_SPEND_PREFIXES = ['grant:', 'transfer:', 'forfeit:'];

    /**
     * Move credits between an agency and one of its clients.
     *
     * A positive amount funds the client, a negative one takes credits back.
     * Both sides move inside one transaction with both rows locked, because the
     * failure this guards against is the interesting one: crediting the client
     * without debiting the agency mints credits out of nothing, and the reverse
     * destroys credits a customer paid for.
     *
     * Locks are taken in id order. Two agencies moving credits to each other is
     * impossible, but an agency and a client both being touched by concurrent
     * requests is not, and a consistent order is what stops that deadlocking.
     *
     * @return array{0: bool, 1: string}  whether it moved, and why not
     */
    public function transferToClient(Workspace $agency, Workspace $client, int $amount): array
    {
        if ($amount === 0) {
            return [false, 'nothing_to_move'];
        }

        if ((int) $client->parent_workspace_id !== (int) $agency->getKey()) {
            return [false, 'not_your_client'];
        }

        $ids = [(int) $agency->getKey(), (int) $client->getKey()];
        sort($ids);

        $reason = 'ok';
        $moved = DB::transaction(function () use ($ids, $agency, $client, &$amount, &$reason): bool {
            $locked = Workspace::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $a = $locked[$agency->getKey()] ?? null;
            $c = $locked[$client->getKey()] ?? null;
            if (! $a || ! $c) {
                $reason = 'not_found';

                return false;
            }

            if ($amount > 0) {
                if ((int) $a->credits_topup < $amount) {
                    $reason = 'agency_short';

                    return false;
                }
                // Funding always comes out of the agency's one-time bucket, so
                // a monthly allowance cannot be quietly converted into a
                // client balance that outlives the month it belonged to.
                $a->decrement('credits_topup', $amount);
                $c->increment('credits_topup', $amount);
                $c->forceFill(['funding_mode' => Workspace::FUNDING_FUNDED])->save();
            } else {
                $take = min(-$amount, (int) $c->credits_topup);
                if ($take <= 0) {
                    $reason = 'client_empty';

                    return false;
                }
                $c->decrement('credits_topup', $take);
                $a->increment('credits_topup', $take);
                $amount = -$take;
            }

            $now = now();

            // Sign convention, shared with deduct() and grant(): positive means
            // credits LEFT this workspace, negative means they arrived. Writing
            // abs() on both sides of a transfer said the credits left both
            // workspaces at once, which is only invisible for as long as nobody
            // reconstructs a balance from the ledger.
            CreditLedgerEntry::query()->create([
                'workspace_id' => $agency->getKey(),
                'spent_by_workspace_id' => $client->getKey(),
                'operation' => $amount > 0 ? 'transfer:client_funding' : 'transfer:client_reclaim',
                'credits' => $amount,
                'balance_after' => $this->balance((int) $agency->getKey()),
                'metadata' => ['client_workspace_id' => (int) $client->getKey(), 'direction' => $amount > 0 ? 'out' : 'in'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            CreditLedgerEntry::query()->create([
                'workspace_id' => $client->getKey(),
                'operation' => $amount > 0 ? 'transfer:agency_funding' : 'transfer:agency_reclaim',
                'credits' => -$amount,
                'balance_after' => (int) $client->fresh()->creditsBalance(),
                'metadata' => ['agency_workspace_id' => (int) $agency->getKey(), 'direction' => $amount > 0 ? 'in' : 'out'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            return true;
        });

        if (! $moved) {
            return [false, $reason];
        }

        return [true, 'ok'];
    }

    /**
     * What to do when a ledger write fails.
     *
     * The write stays best-effort — a logging failure must never cost a
     * customer the generation they already paid for — but it stops being
     * silent. Passing $report = false to rescue() swallowed the exception AND
     * suppressed the report, so when a customer's 5,000-credit purchase
     * reached their balance and not their history, there was nothing at all to
     * read afterwards. Fifteen days later the only evidence was the
     * discrepancy itself.
     *
     * @param  array<string, mixed>  $context
     */
    private function ledgerWriteFailed(string $where, array $context): callable
    {
        return function (\Throwable $e) use ($where, $context): void {
            Log::error("CreditService: ledger write failed in {$where} — the credits moved, the record did not", [
                ...$context,
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
            ]);
        };
    }

    /** Narrow a credit_ledger query to charges that actually consumed credits. */
    public static function onlySpend(\Illuminate\Database\Query\Builder $query): \Illuminate\Database\Query\Builder
    {
        foreach (self::NON_SPEND_PREFIXES as $prefix) {
            $query->where('operation', 'not like', $prefix.'%');
        }

        return $query;
    }

    /**
     * Whether this charge would take a client past the ceiling its agency set.
     *
     * Only clients have ceilings. The agency's own spending is not capped by
     * anything except the balance — a limit an agency could set on itself and
     * then be stopped by is a support ticket, not a feature.
     */
    private function wouldBreachCap(int $spentBy, int $poolId, int $amount): bool
    {
        $client = Workspace::query()->whereKey($spentBy)->first();

        // Having a parent is what makes a workspace a client, and only a client
        // has a ceiling. Asking instead whether the spender differed from the
        // pool looked equivalent and was not: a funded client IS its own pool,
        // so that test skipped the check for exactly the clients most likely to
        // have a ceiling set on them.
        if (! $client || ! $client->parent_workspace_id) {
            return false;
        }

        $cap = $client->monthly_credit_cap;
        if (! $cap) {
            return false;
        }

        return $this->spentThisMonth($spentBy, $poolId) + $amount > (int) $cap;
    }

    /**
     * What a client has drawn from the pool since the month began.
     *
     * Grants are excluded — they are the agency buying credits, and netting a
     * top-up against a client's usage would quietly raise that client's
     * ceiling by however much the agency happened to buy.
     */
    public function spentThisMonth(int $clientWorkspaceId, ?int $poolId = null): int
    {
        $poolId ??= $this->poolId($clientWorkspaceId);

        // Two row shapes mean the same thing, and only matching one of them
        // meant a funded client's spend was invisible — so its cap could never
        // fire. A pooled client's charge lands on the agency with the client in
        // spent_by_workspace_id; a funded client's lands on itself with that
        // column null, because there is no one else it could have been.
        // Written as an OR rather than COALESCE(...) = ? on purpose: a function
        // over the columns cannot use credit_ledger_pool_client_idx, and this
        // runs under a row lock before every charge a capped client makes.
        $q = DB::table('credit_ledger')
            ->where(function ($w) use ($clientWorkspaceId): void {
                $w->where('spent_by_workspace_id', $clientWorkspaceId)
                    ->orWhere(fn ($f) => $f
                        ->where('workspace_id', $clientWorkspaceId)
                        ->whereNull('spent_by_workspace_id'));
            })
            ->where('created_at', '>=', now()->startOfMonth());

        return (int) self::onlySpend($q)->sum('credits');
    }

    private function poolId(int $workspaceId): int
    {
        $workspace = Workspace::find($workspaceId);

        return $workspace ? $workspace->creditRootId() : $workspaceId;
    }

    public function balance(int $workspaceId): int
    {
        $workspace = Workspace::find($this->poolId($workspaceId));

        return $workspace ? $workspace->creditsBalance() : 0;
    }

    public function canAfford(int $workspaceId, int $amount): bool
    {
        return $this->balance($workspaceId) >= $amount;
    }

    /**
     * Deduct credits. Spends credits_monthly first, then credits_topup.
     * Returns false if insufficient balance (does not deduct partial amounts).
     *
     * Writes a credit_ledger row on success so we can answer "where did this
     * workspace's credits go today?" without reconstructing from logs. Ledger
     * writes commit with the deduction: cap enforcement cannot miss a charge.
     *
     * @param  array<string, mixed>  $context  optional caller context — keys recognised:
     *                                          - project_id (int)
     *                                          - scene_id (int)
     *                                          - user_id (int)
     *                                          - metadata (array) — model, tier, quality, etc.
     */
    /**
     * deduct() for handlers that must not fail because the ledger did: an
     * unexpected error is reported and swallowed, as rescue() did. A refused
     * charge under API operation accounting is not swallowed; an accounted
     * action must never carry on after its budget said no.
     */
    public function deductQuietly(int $workspaceId, int $amount, string $operation = '', array $context = []): bool
    {
        try {
            return $this->deduct($workspaceId, $amount, $operation, $context);
        } catch (\App\Services\Developer\OperationBudgetExceeded $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public function deduct(int $workspaceId, int $amount, string $operation = '', array $context = []): bool
    {
        if ($amount <= 0) {
            return true; // nothing to charge
        }

        // Atomic: lock the workspace row, re-check the balance UNDER the lock,
        // then decrement. Without this, two concurrent deductions (e.g. Cruise
        // "Apply all") both read the same balance, both pass the check, and
        // overdraw — the credit leak. The lock serialises them.
        // The money moves on the agency's balance, but the record has to name
        // the client that spent it — "which of my clients burned the pool this
        // month" is the first question a shared pool invites, and it is
        // unanswerable once the spender has been overwritten.
        $spentBy = $workspaceId;
        $workspaceId = $this->poolId($workspaceId);

        $capped = false; $allowanceHit = false;
        // The person behind the spend: named by the caller, else the request or job's signed-in person.
        $person = isset($context['user_id']) ? (int) $context['user_id'] : \App\Services\Agency\Allowance::spenderId();
        $charged = DB::transaction(function () use (&$workspaceId, $spentBy, $amount, $operation, $context, &$capped, &$allowanceHit, $person): bool {
            $spender = Workspace::find($spentBy);
            if (! $spender) {
                return false;
            }
            $ids = array_unique([$spentBy, (int) ($spender->parent_workspace_id ?: $spentBy)]);
            sort($ids);
            $locked = Workspace::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $spender = $locked[$spentBy];
            $workspaceId = $spender->creditRootId();
            $workspace = $locked[$workspaceId] ?? null;
            if (! $workspace || $workspace->creditsBalance() < $amount) {
                return false;
            }

            // Checked under the same lock as the balance, and for the same
            // reason: two generations started together would otherwise both
            // read the month's spend before either had written to it, and both
            // slip past a ceiling neither was under.
            if ($this->wouldBreachCap($spentBy, $workspaceId, $amount)) {
                $capped = true;

                return false;
            }

            // A collaborator's own charges stop at their allowance. Work approved under an operation was checked
            // against it when approved (its whole quote reserved), so its parts are never refused halfway.
            if ($person && ! \App\Services\Developer\OperationAccounting::current() && \App\Services\Agency\Allowance::wouldExceed($person, $amount, true)) {
                $allowanceHit = true;

                return false;
            }

            $attribution = [];
            if (\App\Services\Developer\OperationAccounting::enabled()) {
                $attribution = \App\Services\Developer\OperationAccounting::debit($spentBy, $workspaceId, $amount);
                if ($attribution === false) {
                    return false;
                }
            }

            $remaining   = $amount;
            $fromMonthly = min($remaining, $workspace->spendableMonthlyCredits());
            $remaining  -= $fromMonthly;
            $fromTopup   = min($remaining, (int) $workspace->credits_topup);

            if ($fromMonthly > 0) {
                $workspace->decrement('credits_monthly', $fromMonthly);
            }
            if ($fromTopup > 0) {
                $workspace->decrement('credits_topup', $fromTopup);
            }

            CreditLedgerEntry::query()->create($attribution + [
                'workspace_id' => $workspaceId,
                // Indexed, unlike the metadata copy below, because a per-client
                // ceiling has to be summed before every charge.
                'spent_by_workspace_id' => $spentBy !== $workspaceId ? $spentBy : null,
                'user_id' => $person,
                'project_id' => isset($context['project_id']) ? (int) $context['project_id'] : null,
                'scene_id' => isset($context['scene_id']) ? (int) $context['scene_id'] : null,
                'operation' => mb_substr($operation !== '' ? $operation : 'unknown', 0, 64),
                'credits' => $amount,
                'balance_after' => $this->balance($workspaceId),
                // Real upstream provider cost in USD, when the caller knows it.
                // Unblocks data-driven recalibration (CREDIT_CALIBRATION.md §2).
                'upstream_cost_usd' => isset($context['upstream_cost_usd']) ? (float) $context['upstream_cost_usd'] : null,
                'metadata' => array_filter(array_merge(
                    is_array($context['metadata'] ?? null) ? $context['metadata'] : [],
                    // Only when they differ, so an ordinary workspace's ledger
                    // does not carry a field that always repeats its own id.
                    $spentBy !== $workspaceId ? ['spent_by_workspace_id' => $spentBy] : [],
                ), fn ($v) => $v !== null && $v !== []) ?: null,
            ]);

            return true;
        });

        if (! $charged && \App\Services\Developer\OperationAccounting::current()) {
            // Some older handlers ignore deduct()'s false return. An accounted
            // action must never continue/report success after a refused charge.
            throw new \App\Services\Developer\OperationBudgetExceeded;
        }

        if ($allowanceHit) {
            Log::info('CreditService: refused by a collaborator allowance', ['user_id' => $person, 'amount' => $amount, 'operation' => $operation]);

            return false;
        }

        if ($capped) {
            Log::info('CreditService: refused by the client spend cap', [
                'client_workspace_id' => $spentBy,
                'pool_workspace_id'   => $workspaceId,
                'amount'              => $amount,
                'operation'           => $operation,
            ]);

            return false;
        }

        if (! $charged) {
            // The single strongest top-up-intent signal in the product: a user
            // tried to spend and the balance refused. Every real charge funnels
            // through here, so one hook covers all of them.
            \App\Services\Analytics\PostHogService::capture(
                isset($context['user_id']) ? (int) $context['user_id'] : null,
                'credit_blocked',
                [
                    'operation' => $operation,
                    'required'  => $amount,
                    'balance'   => $this->balance($workspaceId),
                    'via'       => isset($context['project_id']) && Project::query()->whereKey($context['project_id'])->whereNotNull('api_key_id')->exists() ? 'api' : 'app',
                ],
                $workspaceId,
            );

            return false;
        }

        return true;
    }

    /**
     * Grant credits (registration, top-up purchase, admin refund).
     * Grants always go to credits_topup so they don't interfere with monthly resets.
     *
     * Also writes a ledger row with a negative `credits` value so grant /
     * refund history is queryable from the same place as deductions. The
     * `operation` is prefixed with 'grant:' (e.g. 'grant:registration',
     * 'grant:admin_top_up') so filtering is trivial.
     */
    public function grant(int $workspaceId, int $amount, string $reason = ''): void
    {
        $grantedVia = $workspaceId;
        $workspaceId = $this->poolId($workspaceId);

        DB::transaction(function () use ($workspaceId, $amount, $reason, $grantedVia) {
            Workspace::query()->whereKey($workspaceId)->lockForUpdate()->firstOrFail();
            Workspace::where('id', $workspaceId)->increment('credits_topup', $amount);
            if ($reason === 'registration') {
                Workspace::where('id', $workspaceId)->increment('credits_free_granted', $amount);
            }
            CreditLedgerEntry::query()->create([
                'workspace_id' => $workspaceId,
                'operation' => mb_substr('grant:'.($reason !== '' ? $reason : 'unspecified'), 0, 64),
                'credits' => -$amount,
                'balance_after' => $this->balance($workspaceId),
                'metadata' => ['reason' => $reason]
                    + ($grantedVia !== $workspaceId ? ['granted_via_workspace_id' => $grantedVia] : []),
            ]);
        });
    }

    /**
     * Refund credits for work that was charged up-front but then failed to
     * deliver (a generation job that errored or was aborted). Goes back to
     * credits_topup (like a grant) and lands a `refund:<op>` ledger row so it's
     * queryable. No-op for zero/negative amounts.
     */
    public function refund(int $workspaceId, int $amount, string $operation = ''): void
    {
        if ($amount <= 0) {
            return;
        }

        if (\App\Services\Developer\OperationAccounting::enabled()) {
            $spentBy = $workspaceId;
            $poolId = $this->poolId($workspaceId);
            DB::transaction(function () use ($spentBy, $poolId, $amount, $operation) {
                Workspace::whereIn('id', array_unique([$spentBy, $poolId]))->orderBy('id')->lockForUpdate()->get();
                $attribution = \App\Services\Developer\OperationAccounting::refund($spentBy, $amount);
                Workspace::whereKey($poolId)->increment('credits_topup', $amount);
                CreditLedgerEntry::query()->create($attribution + [
                    'workspace_id' => $poolId,
                    'spent_by_workspace_id' => $spentBy !== $poolId ? $spentBy : null,
                    'operation' => mb_substr('refund:'.($operation ?: 'unspecified'), 0, 64),
                    'credits' => -$amount, 'balance_after' => $this->balance($poolId),
                    'metadata' => ['refund_of' => $operation],
                ]);
            });

            return;
        }

        Workspace::where('id', $workspaceId)->increment('credits_topup', $amount);

        rescue(function () use ($workspaceId, $amount, $operation) {
            CreditLedgerEntry::query()->create([
                'workspace_id'  => $workspaceId,
                // Back to the person it was spent for, so their month's total nets it off.
                'user_id'       => \App\Services\Agency\Allowance::spenderId(),
                'operation'     => mb_substr('refund:'.($operation !== '' ? $operation : 'unspecified'), 0, 64),
                'credits'       => -$amount, // negative = credit going back INTO the workspace
                'balance_after' => $this->balance($workspaceId),
                'metadata'      => ['refund_of' => $operation],
            ]);
        }, $this->ledgerWriteFailed('refund', [
            'workspace_id' => $workspaceId,
            'amount' => $amount,
            'operation' => $operation,
        ]), false);
    }

    /**
     * Refill monthly credits on billing renewal.
     *
     * Replaces the bucket on normal tiers; adds to it on rollover tiers (see
     * PLAN_ROLLOVER). The next anchor advances from the PREVIOUS renewal date,
     * not from `now()` — the job runs hourly, so anchoring on `now()` pushed
     * every customer's renewal a little later each cycle. If several cycles
     * were missed the anchor is walked forward to the next future date, so one
     * run always grants exactly one allocation.
     */
    /**
     * Take back credits a refunded purchase granted, from the one-time bucket only and never below zero: what was
     * already spent stays spent. A `forfeit:` row (positive, the credits left) keeps the ledger's last row equal to the
     * balance. Returns the credits taken.
     */
    public function forfeitTopup(Workspace $workspace, int $amount, string $reason, array $metadata = []): int
    {
        if ($amount <= 0) {
            return 0;
        }

        return (int) DB::transaction(function () use ($workspace, $amount, $reason, $metadata): int {
            $ws = Workspace::query()->whereKey($workspace->creditRootId())->lockForUpdate()->firstOrFail();
            $take = min($amount, max(0, (int) $ws->credits_topup));
            if ($take <= 0) {
                return 0;
            }
            $ws->decrement('credits_topup', $take);
            CreditLedgerEntry::query()->create([
                'workspace_id' => $ws->getKey(),
                'operation' => mb_substr('forfeit:'.$reason, 0, 64),
                'credits' => $take,
                'balance_after' => $ws->fresh()->creditsBalance(),
                'metadata' => $metadata + ['requested' => $amount],
            ]);

            return $take;
        });
    }

    /**
     * Record the end of a paid period that was not renewed. The model already
     * treats such a workspace as free and its monthly bucket as unspendable;
     * this writes that fact down (a `forfeit:` row, positive because the
     * credits left) and empties the bucket, so the ledger's last row agrees
     * with the balance and a later renewal on a rollover tier cannot carry
     * expired credits forward.
     *
     * A cancelled subscription forfeits as soon as its period ends. An active
     * one whose renewal simply has not been seen yet gets a grace window, so
     * a late webhook or a recovered payment is reconciled before anything is
     * written off. Returns the credits forfeited (0 when nothing applied).
     */
    public function forfeitExpiredMonthly(Workspace $workspace, int $graceDays = 3): int
    {
        return (int) DB::transaction(function () use ($workspace, $graceDays): int {
            $ws = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->firstOrFail();
            $monthly = (int) $ws->credits_monthly;
            if ($monthly <= 0 || $ws->parent_workspace_id || ! $ws->hasExpiredSubscription()) {
                return 0;
            }
            $ended = $ws->subscription_ends_at ?? $ws->billing_renews_at;
            $cancelled = in_array(strtolower((string) $ws->plan_status), ['cancelled', 'canceled'], true);
            $graceOver = $ended && $ended->lte(now()->subDays($graceDays));
            if (! $cancelled && ! $graceOver) {
                return 0;
            }
            $ws->forceFill(['credits_monthly' => 0])->save();
            CreditLedgerEntry::query()->create([
                'workspace_id' => $ws->getKey(),
                'operation' => 'forfeit:monthly',
                'credits' => $monthly,
                'balance_after' => $ws->fresh()->creditsBalance(),
                'metadata' => [
                    'reason' => $cancelled ? 'subscription_cancelled' : 'period_ended_unrenewed',
                    'plan_tier' => (string) $ws->getRawOriginal('plan_tier'),
                    'plan_status' => $ws->plan_status,
                    'subscription_id' => $ws->kelviq_subscription_id,
                    'period_end' => $ended?->toIso8601String(),
                    'monthly_before' => $monthly,
                ],
            ]);

            return $monthly;
        });
    }

    public function resetMonthly(Workspace $workspace): void
    {
        DB::transaction(function () use ($workspace) {
            $ws = Workspace::whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            // Provider-backed plans can only be refilled by paid invoice reconciliation.
            if ($ws->kelviq_subscription_id || ! in_array($ws->getRawOriginal('plan_tier'), config('billing.manual_monthly_tiers', ['enterprise']), true)
                || $ws->plan_status !== 'active' || ! $ws->billing_renews_at || $ws->billing_renews_at->isFuture()) {
                return;
            }
            $anchor = $ws->billing_renews_at->copy();
            do {
                $anchor->addMonthNoOverflow();
            } while ($anchor->lte(now()));
            $before = (int) $ws->credits_monthly;
            $after = self::refilledMonthlyCredits($ws->plan_tier, $before);
            $ws->forceFill(['credits_monthly' => $after, 'billing_renews_at' => $anchor])->save();
            CreditLedgerEntry::create(['workspace_id' => $ws->id, 'operation' => 'grant:monthly_manual',
                'credits' => $before - $after, 'balance_after' => $after + (int) $ws->credits_topup,
                'metadata' => ['period_end' => $anchor->toIso8601String(), 'monthly_before' => $before, 'monthly_after' => $after],
            ]);
        });
    }

    /**
     * Credit cost estimate for a project before creation.
     * Returns [min, max, mid, breakdown].
     */
    public function estimateProject(
        string $sourceType,
        ?string $sourceContent,
        string $visualMode,
        string $aiQuality = 'medium',
        ?int $durationSeconds = null,
        ?string $animateTier = null,
        ?string $animateQuality = null,
        ?string $animationPacing = null,
        ?string $voiceId = null,
        bool $usesCharacter = false,
        ?string $nicheSlug = null,
    ): array {
        // A blank project makes nothing when it is created: its scenes are built by hand in the editor, each priced
        // as it is made. Quoting it as a generated video asked an empty project for hundreds of credits.
        if ($sourceType === 'blank') {
            return ['animation_clip_seconds' => null, 'scenes_min' => 0, 'scenes_max' => 0, 'credits_min' => 0, 'credits_max' => 0, 'credits_mid' => 0,
                'breakdown' => ['script_and_breakdown' => 0, 'visual_per_scene' => 0, 'character_reference' => false, 'voice_per_scene' => 0, 'export' => 0]];
        }
        [$scenesMin, $scenesMax] = $this->estimateSceneCount($sourceType, $sourceContent);

        // Narration is priced on the engine the voice routes to, the same
        // way GenerateTTSJob bills it. Gemini is the default (3cr), so a
        // flat self::TTS (1cr) under-quoted every narrated video by two
        // credits a scene — and the API's quote-bound create authorizes
        // the quoted maximum, so the quote must not sit below the charge.
        $ttsPerScene = $this->perSceneCost($visualMode, $voiceId, $usesCharacter, $animateTier, $animateQuality, $animationPacing)['voice'];

        // Count scenes the way the breakdown does (ScenePacing::guidance: the target for this length and visual mode,
        // give or take a fifth), not from the brief's word count: a 60 s video is cut into about 12 scenes however
        // short its prompt, and the word count quoted 6-8 (fix A1, 2026-10-28: a 60 s AI-image video was shown
        // 144-212 credits and charged about 552). Animated shots follow their clip length, as generation does.
        if ($visualMode === 'ai_video' || $durationSeconds) {
            $animated  = $visualMode === 'ai_video';
            $target    = \App\Services\ScenePacing::targetScenes($durationSeconds ?: 60, $visualMode, $animated,
                $animated ? AnimatedShotPlan::clipSeconds($animateTier, $animationPacing) : null, \App\Models\Niche::secondsFor($nicheSlug));
            $scenesMin = max(\App\Services\ScenePacing::MIN_SCENES, (int) round($target * 0.8));
            // The margin stays above the 30-scene target: the breakdown may cut more (up to the parser's limit) rather
            // than drop the user's script, and the API authorizes only this maximum. Capped at 30, a 3-minute script
            // cut into 32 scenes ran out of approved credits at scene 31 and the video failed (2026-12-14, ws 45).
            $scenesMax = min(\App\Services\ScenePacing::PARSER_HARD_LIMIT, (int) round($target * 1.2));
        }

        // AI visuals render on ImageAdapterFactory::DEFAULT_MODEL. Price the
        // quote from the factory so the estimate a user is shown before
        // creating a project equals what the job actually deducts — a stale
        // AI_MEDIUM here would quote 16cr/scene and then charge 43cr.
        // A featured character makes every AI still a reference generation,
        // which GenerateAIImageJob charges at the reference rate. Quote it the
        // same way, or a character video is under-quoted by the difference on
        // every scene — and an accounted operation would refuse the charge.
        $visualPerScene = $this->perSceneCost($visualMode, $voiceId, $usesCharacter, $animateTier, $animateQuality, $animationPacing)['visual'];

        $fixed = self::SCRIPT + self::BREAKDOWN + self::EXPORT;

        $min = $fixed + $scenesMin * ($visualPerScene + $ttsPerScene);
        $max = $fixed + $scenesMax * ($visualPerScene + $ttsPerScene);
        $mid = (int) round(($min + $max) / 2);

        return [
            'animation_clip_seconds' => $visualMode === 'ai_video' ? AnimatedShotPlan::clipSeconds($animateTier, $animationPacing) : null,
            'scenes_min'        => $scenesMin,
            'scenes_max'        => $scenesMax,
            'credits_min'       => $min,
            'credits_max'       => $max,
            'credits_mid'       => $mid,
            'breakdown' => [
                'script_and_breakdown' => self::SCRIPT + self::BREAKDOWN,
                'visual_per_scene'     => $visualPerScene,
                'character_reference'  => $usesCharacter,
                'voice_per_scene'      => $ttsPerScene,
                'export'               => self::EXPORT,
            ],
        ];
    }

    /**
     * What one scene costs to make, picture and voice, as the jobs charge: the default image model (a reference
     * generation with a character), an animation on top for AI video, stock otherwise; the voice by its engine. Shared
     * by the estimate and the script review's price (2026-10-28).
     *
     * @return array{visual:int, voice:int}
     */
    public function perSceneCost(string $visualMode, ?string $voiceId = null, bool $usesCharacter = false, ?string $animateTier = null, ?string $animateQuality = null, ?string $animationPacing = null): array
    {
        $images = app(\App\Services\Generation\Image\ImageAdapterFactory::class);
        // A character's still is made on gpt-image-2 /edits and charged AI_CHARACTER (GenerateProjectAIImagesJob); quoting
        // nano-banana-pro's 35 left a 30-shot drama 375 credits short of its last clips (2026-12-19).
        $aiPerScene = $usesCharacter ? $images->referenceGenerationCost('gpt-image-2') : $images->costFor(null);

        return [
            'visual' => match ($visualMode) {
                'ai_images', 'ai_broll' => $aiPerScene,
                // Still first, then an i2v render on top of it — both are charged.
                'ai_video' => $aiPerScene + self::animationCost($animateTier ?: 'quick', self::videoQuality($animateTier ?: 'quick', $animateQuality), AnimatedShotPlan::requestSeconds($animationPacing)),
                default => self::STOCK, // stock_video, stock_images, waveform, etc.
            },
            'voice' => self::ttsCostForEngine(\App\Services\Generation\TTS\RoutingTTSAdapter::engineFor((string) $voiceId, [])),
        ];
    }

    /**
     * Estimate scene count from source type and content length.
     * Returns [min, max].
     */
    private function estimateSceneCount(string $sourceType, ?string $content): array
    {
        $words = $content ? str_word_count($content) : 0;

        return match ($sourceType) {
            'script' => [
                max(8,  (int) round($words / 14)),
                max(10, (int) round($words / 10)),
            ],
            'prompt' => $words > 10 ? [
                max(6,  (int) round($words / 15)),
                max(8,  (int) round($words / 11)),
            ] : [8, 12],
            'url'               => [9, 13],
            'images'            => [6, 10],
            'product_description'=> [8, 12],
            'audio_upload'      => [8, 14],
            'video_upload'      => [8, 14],
            // A document carries more material than a prompt, and the estimate
            // is made before the PDF is read, so it can't key off word count.
            'pdf_upload'        => [9, 14],
            default             => [8, 12],
        };
    }
}
