<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
        // Signs the delivery webhook. Without it the endpoint refuses
        // everything, because unverified delivery state is worse than none.
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'youtube' => [
        'client_id'     => env('YOUTUBE_CLIENT_ID'),
        'client_secret' => env('YOUTUBE_CLIENT_SECRET'),
        'redirect_uri'  => env('YOUTUBE_REDIRECT_URI', env('APP_URL').'/api/v1/social/youtube/callback'),
    ],

    'tiktok' => [
        'client_key'    => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect_uri'  => env('TIKTOK_REDIRECT_URI', env('APP_URL').'/api/v1/social/tiktok/callback'),
    ],

    'meta' => [
        'app_id'                  => env('META_APP_ID'),
        'app_secret'              => env('META_APP_SECRET'),
        'graph_version'           => env('META_GRAPH_VERSION', 'v21.0'),
        'instagram_redirect_uri'  => env('META_INSTAGRAM_REDIRECT_URI', env('APP_URL').'/api/v1/social/instagram/callback'),
        'facebook_redirect_uri'   => env('META_FACEBOOK_REDIRECT_URI', env('APP_URL').'/api/v1/social/facebook/callback'),
        // Facebook Login for Business configuration ids (Meta dashboard →
        // Facebook Login for Business → Configurations). When set, the login
        // dialog is opened with config_id instead of a scope list; business-type
        // apps only complete the classic scope dialog for their own admins.
        'facebook_login_config_id'  => env('META_FACEBOOK_LOGIN_CONFIG_ID'),
        'instagram_login_config_id' => env('META_INSTAGRAM_LOGIN_CONFIG_ID'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        // Cruise + other cheap/mechanical calls. gpt-5-mini: generational jump
        // in tool/JSON reliability at bargain pricing; param quirks handled at
        // the call sites (no custom temperature, max_completion_tokens).
        'cheap_model' => env('OPENAI_CHEAP_MODEL', 'gpt-4o-mini'),
        'transcription_model' => env('OPENAI_TRANSCRIPTION_MODEL', 'whisper-1'),
        'timestamp_transcription_model' => env('OPENAI_TIMESTAMP_TRANSCRIPTION_MODEL', 'whisper-1'),
        // Character / reference-image generation via /v1/images/edits. gpt-image-2's
        // image[] input takes one or more reference photos and produces a new image
        // that respects the reference identity. Replaced the earlier Replicate
        // ideogram-character path (better scene/style adherence, same vendor as our
        // text-only image path).
        'character_model' => env('OPENAI_CHARACTER_MODEL', 'gpt-image-2'),
        // NOTE: deliberately no 'image_model' default here. Scene visuals pin
        // their model via ImageAdapterFactory::DEFAULT_MODEL at the call site,
        // because a global default would also silently upgrade the character
        // no-reference path (GenerateCharacterImageJob), which is priced at
        // AI_MEDIUM/gpt-image-1 and would go negative-margin.
        // Cruise Control resolver temperature. Above the old 0.2 so the model
        // writes richer image/script prompts (the length/detail instructions
        // do most of that work), but kept moderate — 0.6 was loose enough to
        // hurt scene-id routing precision (wrong-scene edits). 0.4 keeps the
        // richness while tightening which scene each action targets.
        'cruise_temperature' => (float) env('OPENAI_CRUISE_TEMPERATURE', 0.4),
        // Reasoning models need more headroom than the old 25s allowed, and
        // low effort keeps the assistant snappy — it routes to a tool rather
        // than reasoning deeply.
        'cruise_timeout' => (int) env('OPENAI_CRUISE_TIMEOUT', 60),
        'cruise_reasoning_effort' => env('OPENAI_CRUISE_REASONING_EFFORT', 'low'),
    ],

    'pexels' => [
        'api_key' => env('PEXELS_API_KEY'),
    ],

    // Product analytics. Same project key the SPA initialises posthog-js
    // with — server events join the person profiles identify() creates.
    // Premium text brain (Claude via Replicate) for the templates where
    // model quality shows in the finished video. Templates that pass images
    // (visual_reference_style, transcribe_document_page, script_from_images)
    // MUST stay off this list — the Replicate text adapter has no vision path.
    // Classic's Seedance 2.5 clips of a character go as pencil drawings through OpenRouter (SeedanceSketch, 2026-12-15).
    'classic' => [
        'seedance_sketch' => (bool) env('CLASSIC_SEEDANCE_SKETCH', true),
    ],

    // The UGC chat (2026-10-10): staff-only until this is on; everyone else keeps the step-by-step form.
    'ugc' => [
        // UGC types whose new production route (native generation, composition, skits, POV hook, reaction) customers get;
        // staff always do. Open one at a time as each passes its reviewed sample sweep (owner, 2026-10-12).
        'types_live' => array_values(array_filter(array_map('trim', explode(',', (string) env('UGC_TYPES_LIVE', ''))))),
        'chat_open_to_all' => (bool) env('UGC_CHAT_OPEN_TO_ALL', false),
        // OpenRouter video models customers may pick for a take (UgcVideoModels keys, comma-separated), each once its test
        // take passed; staff see them all (owner, 2026-10-21).
        // The long talking route (UgcFabric) for customers, once its sample takes passed; staff always.
        'fabric_live' => (bool) env('UGC_FABRIC_LIVE', false),
        'openrouter_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('UGC_OPENROUTER_MODELS', ''))))),
        // Named accounts that get the chat while it is staff-only (comma-separated), e.g. the canary account.
        'chat_allowed_emails' => array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) env('UGC_CHAT_ALLOWED_EMAILS', ''))))),
        // The company workspace that owns the setting photos (ugc:seed-settings); only its tagged images are used.
        'settings_workspace_id' => (int) env('UGC_SETTINGS_WORKSPACE_ID', 1),
        // A cast clip whose face scores under the check's pass mark is made again (at our cost) only when this is on.
        // Off until the scores are calibrated on real takes; the scores are recorded either way.
        'face_retry' => (bool) env('UGC_FACE_RETRY', false),
        // The timed action sheet for every account (staff always get it); and whether the reviewer may remake a clip it
        // faults (off: it only records its verdicts until it is calibrated, owner 2026-10-12).
        'action_sheet' => (bool) env('UGC_ACTION_SHEET', true),
        'review_remake' => (bool) env('UGC_REVIEW_REMAKE', false),
        // Omni takes with speech: each line read by the speaker's fixed voice and lip-synced onto Omni's motion (2026-10-15).
        'omni_lipsync' => (bool) env('UGC_OMNI_LIPSYNC', true),
        // LEARN (2026-10-15): every take reviewed after it finishes; the daily lessons list is read by the director, planner
        // and sheet writer while lessons_apply is on.
        'learn' => (bool) env('UGC_LEARN', true),
        'lessons_apply' => (bool) env('UGC_LESSONS_APPLY', true),
        // Follow the take, not the plan (UgcFollowOn): 'record' keeps the next clip's rewrite in the trace only, 'apply'
        // uses it, 'off' skips the step. Applied since take 295's rewrites read every clip right (owner, 2026-10-12).
        'follow_on' => env('UGC_FOLLOW_ON', 'apply'),
        // Seedance 2.5 through OpenRouter (owner, 2026-10-18, a week's trial): presenters reach it as a pencil character sheet
        // (CharacterSketch), skits of up to 30 seconds go to it too, and a presenter Seedance declines is made on Omni instead.
        'seedance_openrouter' => (bool) env('UGC_SEEDANCE_OPENROUTER', false),
        // The presenter's own read sent to Seedance as an audio reference, so every take has the same voice.
        'seedance_audio_ref' => (bool) env('UGC_SEEDANCE_AUDIO_REF', true),
    ],

    'ai' => [
        'premium_model'  => env('AI_PREMIUM_MODEL', 'anthropic/claude-sonnet-5'),
        'premium_effort' => env('AI_PREMIUM_EFFORT', 'medium'),
        // Straight from Anthropic (owner, 2026-10-12): the UGC director and its shot planner on Sonnet 5.5.
        'direct_model' => env('AI_DIRECT_MODEL', 'claude-sonnet-5-5'),
        'direct_templates' => ['ugc_chat_turn', 'ugc_shot_plan', 'ugc_shot_reanchor'],
        'premium_templates' => [
            'script_from_prompt', 'script_from_url', 'script_from_product',
            'script_from_pdf', 'script_from_csv', 'script_from_audio_reference',
            'script_from_video_reference', 'script_polish',
            'scene_breakdown', 'hook_options', 'scene_rewrite', 'scene_insert',
            'visual_brief', 'summarize_document', 'scene_visual_concepts',
            'ugc_shot_plan', 'ugc_shot_reanchor', 'ugc_reference_read', 'ugc_hook_variants',
            'one_shot_plan', 'one_shot_plan_multi',
            'ugc_brief_suggestion', 'ugc_chat_turn', 'ugc_script_rewrite',
        ],
    ],

    'posthog' => [
        'key'  => env('POSTHOG_KEY', ''),
        'host' => env('POSTHOG_HOST', 'https://us.i.posthog.com'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
    ],

    // The editor assistant (Cruise): Claude by default, OpenAI as the fallback (2026-10-28).
    'cruise' => [
        'provider' => env('CRUISE_PROVIDER', 'anthropic'),
        'model' => env('CRUISE_MODEL', 'claude-sonnet-5-5'),
        'timeout' => (int) env('CRUISE_TIMEOUT', 60),
    ],

    // OpenRouter's video API (owner, 2026-10-18): Seedance 2.5 for UGC this week, in place of Replicate's.
    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY', ''),
        'url' => env('OPENROUTER_URL', 'https://openrouter.ai/api/v1'),
        // Where files put on the public media disk (minio) can be fetched over HTTPS; OpenRouter takes audio only by URL.
        'public_media_url' => rtrim((string) env('OPENROUTER_PUBLIC_MEDIA_URL', ''), '/'),
    ],

    'replicate' => [
        'api_token' => env('REPLICATE_API_TOKEN'),

        // ── Image-to-video (rung 4) — three tiers, each a different upstream model.
        // Slugs use Replicate's official model-versioned endpoint (no hash needed —
        // the adapter calls /v1/models/{slug}/predictions and gets the current
        // official version automatically). Set REPLICATE_I2V_*_VERSION to pin a
        // specific community-model hash instead.
        'i2v_quick_model'      => env('REPLICATE_I2V_QUICK_MODEL',    'wan-video/wan-2.5-i2v'),
        'i2v_quick_version'    => env('REPLICATE_I2V_QUICK_VERSION',  ''),
        'i2v_balanced_model'   => env('REPLICATE_I2V_BALANCED_MODEL', 'minimax/hailuo-2.3-fast'),
        'i2v_balanced_version' => env('REPLICATE_I2V_BALANCED_VERSION', ''),
        'i2v_premium_model'    => env('REPLICATE_I2V_PREMIUM_MODEL',  'kwaivgi/kling-v2.1'),
        'i2v_premium_version'  => env('REPLICATE_I2V_PREMIUM_VERSION', ''),
        // ByteDance Seedance — two flavors. Lite for cheap iteration,
        // Pro for higher fidelity. Both versionless endpoints work
        // (official Replicate models, no version pin required).
        'i2v_seedance_lite_model'   => env('REPLICATE_I2V_SEEDANCE_LITE_MODEL', 'bytedance/seedance-1-lite'),
        'i2v_seedance_lite_version' => env('REPLICATE_I2V_SEEDANCE_LITE_VERSION', ''),
        'i2v_seedance_pro_model'    => env('REPLICATE_I2V_SEEDANCE_PRO_MODEL',  'bytedance/seedance-1-pro'),
        // Veo 3.1 Fast — billed per second; generate_audio=false halves the
        // price ($0.10/s vs $0.20/s on full veo-3.1) and our clips are silent
        // b-roll anyway (voiceover is mixed at render).
        'i2v_veo_fast_model'        => env('REPLICATE_I2V_VEO_FAST_MODEL', 'google/veo-3.1-fast'),
        'i2v_veo_fast_version'      => env('REPLICATE_I2V_VEO_FAST_VERSION'),
        // Seedance 2.5 — per-second, non_video_in variant (plain i2v):
        // 480p $0.1028/s, 720p $0.2312/s.
        'i2v_seedance_25_model'     => env('REPLICATE_I2V_SEEDANCE_25_MODEL', 'bytedance/seedance-2.5'),
        'i2v_seedance_25_version'   => env('REPLICATE_I2V_SEEDANCE_25_VERSION'),
        'i2v_seedance_pro_version'  => env('REPLICATE_I2V_SEEDANCE_PRO_VERSION', ''),

        // MusicGen for the one-shot prompt flow's background music.
        // 'meta/musicgen' is the cheap workhorse; switch to 'meta/musicgen-melody-large'
        // for higher-quality output at ~5x the cost.
        //
        // The versionless endpoint (/v1/models/meta/musicgen/predictions)
        // returns 404 for this model — Replicate only routes a subset of
        // "official models" via that path, and meta/musicgen isn't one.
        // Default to a known-good version hash so the flow works out of
        // the box; override via env if you want a newer pin.
        'musicgen_model'   => env('REPLICATE_MUSICGEN_MODEL',   'meta/musicgen'),
        'musicgen_version' => env('REPLICATE_MUSICGEN_VERSION', '671ac645ce5e552cc63a54a2bbff63fcf798043055d2dac5fc9e36a837eedcfb'),
    ],

    // VEED Fabric 1.0 (image + audio -> lip-synced talking video) for the
    // talking-spokesperson scene mode (GenerateTalkingVideoJob). Runs on
    // Replicate — reuses the existing replicate.api_token, no new key.
    'fabric' => [
        'model'      => env('REPLICATE_FABRIC_MODEL', 'veed/fabric-1.0'),
        'resolution' => env('FABRIC_RESOLUTION', '480p'), // 480p | 720p
    ],

    /*
    |--------------------------------------------------------------------------
    | Lip-sync engines
    |--------------------------------------------------------------------------
    |
    | VEED Fabric takes a still image plus approved audio for lip-sync.
    | Native speech generation uses the normal video model adapters instead.
    |
    */
    'lipsync' => [
        'default' => 'fabric',
        'engines' => [
            // cost_usd_per_second is what the provider charges. Credits are
            // derived from it (CreditService::spokespersonCost), so adding an
            // engine prices itself and no rate can drift from its model.
            'fabric' => [
                'label'          => 'Fabric — faster, smaller',
                'model'          => env('REPLICATE_FABRIC_MODEL', 'veed/fabric-1.0'),
                'resolution_key' => 'resolution',
                'resolution'     => env('FABRIC_RESOLUTION', '480p'),
                'output'         => '512x768',
                // $0.08/s at 480p, $0.15/s at 720p — the configured resolution
                // decides which applies.
                'cost_usd_per_second' => env('FABRIC_RESOLUTION', '480p') === '720p' ? 0.15 : 0.08,
            ],
            // UGC's long talking route (UgcFabric): always 720p, a customer-facing take.
            'fabric_720' => [
                'label'          => 'Fabric 720p',
                'model'          => env('REPLICATE_FABRIC_MODEL', 'veed/fabric-1.0'),
                'resolution_key' => 'resolution',
                'resolution'     => '720p',
                'output'         => '720x1280',
                'cost_usd_per_second' => 0.15,
            ],
        ],
    ],

    // Gemini 3.1 Flash TTS (rich, expressive voices with a free-text voice
    // direction + inline [tags]) — the default voice engine. Runs on
    // Replicate, reuses the existing replicate.api_token (no new key).
    'gemini_tts' => [
        'model'         => env('REPLICATE_GEMINI_TTS_MODEL', 'google/gemini-3.1-flash-tts'),
        'version'       => env('REPLICATE_GEMINI_TTS_VERSION', ''),
        'default_voice' => env('GEMINI_TTS_DEFAULT_VOICE', 'Kore'),
    ],

    // Chatterbox (Resemble AI) — zero-shot voice cloning. Synthesis passes the
    // user's reference sample as `audio_prompt` on every call (no trained
    // voice id). Runs on Replicate, reuses replicate.api_token. ~$0.009/run.
    'chatterbox' => [
        'model'       => env('REPLICATE_CHATTERBOX_MODEL', 'resemble-ai/chatterbox'),
        'version'     => env('REPLICATE_CHATTERBOX_VERSION', ''),
        'exaggeration' => (float) env('CHATTERBOX_EXAGGERATION', 0.5),
        'cfg_weight'   => (float) env('CHATTERBOX_CFG_WEIGHT', 0.5),
    ],

    'pixabay' => [
        'api_key' => env('PIXABAY_API_KEY'),
    ],

    // In-house headless-browser renderer (framecast-app/renderer/) — fetches
    // JS-rendered (SPA) pages as text for one-shot URL grounding. Internal
    // compose service, never publicly exposed. Empty URL disables the
    // fallback gracefully.
    // Content-extraction service (framecast-app/extract) — URL scraping and
    // PDF understanding. Internal only; see the service docstring for why it
    // must never be exposed publicly.
    'extract' => [
        'url' => env('EXTRACT_URL', 'http://extract:8000'),
    ],

    'renderer' => [
        'url' => env('RENDERER_URL', 'http://renderer:3000'),
    ],

    // Launchpad launch IPN: Launchpad signs nothing, so this token in the webhook URL is the secret. Unset = the
    // endpoint answers 404 to everything.
    'launchpad' => [
        'ipn_token' => env('LAUNCHPAD_IPN_TOKEN', ''),
    ],

    // JVZoo IPN (JVZIPN): the products' secret key in JVZoo, which signs each IPN (cverify). Unset = every IPN is refused.
    'jvzoo' => [
        'ipn_secret' => env('JVZOO_IPN_SECRET', ''),
    ],

];
