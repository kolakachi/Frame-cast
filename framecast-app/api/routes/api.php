<?php

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\Admin\AdminController;
use App\Http\Controllers\Api\V1\Billing\BillingController;
use App\Http\Controllers\Api\V1\Niche\NicheController;
use App\Http\Controllers\Api\V1\Asset\AssetController;
use App\Http\Controllers\Api\V1\Sfx\SfxController;
use App\Http\Controllers\Api\V1\Approval\ApprovalController;
use App\Http\Controllers\Api\V1\Asset\CollectionController;
use App\Http\Controllers\Api\V1\Asset\ImageStyleController;
use App\Http\Controllers\Api\V1\BrandKit\BrandKitController;
use App\Http\Controllers\Api\V1\Channel\ChannelController;
use App\Http\Controllers\Api\V1\Series\SeriesController;
use App\Http\Controllers\Api\V1\Localization\LocalizationController;
use App\Http\Controllers\Api\V1\Project\ProjectController;
use App\Http\Controllers\Api\V1\Project\CreditEstimateController;
use App\Http\Controllers\Api\V1\Scene\SceneController;
use App\Http\Controllers\Api\V1\System\FontController;
use App\Http\Controllers\Api\V1\System\HealthCheckController;
use App\Http\Controllers\Api\V1\System\NotificationController;
use App\Http\Controllers\Api\V1\System\VerificationController;
use App\Http\Controllers\Api\V1\Variant\VariantController;
use App\Http\Controllers\Api\V1\CaptionPreset\CaptionPresetController;
use App\Http\Controllers\Api\V1\VoiceProfile\VoiceProfileController;
use App\Http\Controllers\Api\V1\Character\CharacterController;
use App\Http\Controllers\Api\V1\Ugc\UgcController;
use App\Http\Controllers\Api\V1\Workspace\WorkspaceController;
use App\Http\Controllers\Api\V1\Publishing\SocialAccountController;
use App\Http\Controllers\Api\V1\Publishing\ScheduledPostController;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Support\Facades\Route;

// Private local coordinator. Separate credential, no browser/session access.
Route::prefix('internal/create')->middleware('throttle:120,1,create-internal')->group(function (): void {
    Route::post('/claim', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'claim']);
    Route::post('/runs/{id}/stopped', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'stopped']);
    Route::post('/runs/{id}/heartbeat', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'heartbeat']);
    Route::post('/runs/{id}/trajectory', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'trajectory']);
    Route::post('/runs/{id}/inputs/{assetId}', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'inputFile'])->whereNumber('assetId');
    Route::post('/runs/{id}/derived', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'derived']);
    Route::post('/runs/{id}/attempts', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'beginAttempt']);
    Route::post('/runs/{id}/attempts/{attemptId}/prediction', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'bindPrediction']);
    Route::post('/runs/{id}/plan-media/adhoc', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'planMediaAdHoc']);
    Route::post('/runs/{id}/plan-media/{index}', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'planMedia'])->whereNumber('index');
    Route::post('/runs/{id}/transcripts', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'transcript']);
    Route::post('/runs/{id}/listen', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'listen']);
    Route::post('/runs/{id}/look', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'look']);
    Route::post('/runs/{id}/replicate/prepare', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'prepareReplicate']);
    Route::post('/runs/{id}/attempts/{attemptId}/replicate', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'replicate']);
    Route::post('/runs/{id}/attempts/{attemptId}/anthropic', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'anthropic']);
    Route::post('/runs/{id}/attempts/{attemptId}/settle', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'settleAttempt']);
    Route::post('/runs/{id}/finish', [\App\Http\Controllers\Api\V1\Create\WorkerController::class, 'finish']);
});

// OAuth for MCP connectors (ChatGPT, Claude web). Public clients, PKCE,
// dynamic registration. The consent page is the SPA route /oauth/authorize;
// it calls context/decide with the user's session.
Route::prefix('v1/oauth')->group(function (): void {
    Route::post('/register', [\App\Http\Controllers\Api\V1\OAuth\OAuthController::class, 'register'])->middleware('throttle:10,1,oauth-register');
    Route::post('/token', [\App\Http\Controllers\Api\V1\OAuth\OAuthController::class, 'token'])->middleware('throttle:60,1,oauth-token');
    Route::post('/revoke', [\App\Http\Controllers\Api\V1\OAuth\OAuthController::class, 'revoke'])->middleware('throttle:60,1,oauth-revoke');
    Route::middleware(['auth.jwt', \App\Http\Middleware\GuardCompositionAccess::class])->group(function (): void {
        Route::post('/authorize/context', [\App\Http\Controllers\Api\V1\OAuth\OAuthController::class, 'context']);
        Route::post('/authorize/decide', [\App\Http\Controllers\Api\V1\OAuth\OAuthController::class, 'decide']);
    });
});

// Developer API: the only surface an API key can reach (see
// AuthenticateWithJwt::API_KEY_NAMESPACE). Thin, versioned wrappers over the
// same services the dashboard uses; sessions may call it too.
Route::prefix('developer/v1')->middleware(['auth.jwt', \App\Http\Middleware\GuardCompositionAccess::class, \App\Http\Middleware\FreePlanScope::class, 'throttle.developer', \App\Http\Middleware\TrackApiOperation::class, \App\Http\Middleware\SerializeProjectMutation::class])->group(function (): void {
    Route::get('/capabilities', [\App\Http\Controllers\Api\Developer\V1\CapabilitiesController::class, 'show']);
    Route::post('/operations/{quoteId}/cancel', [\App\Http\Controllers\Api\Developer\V1\OperationController::class, 'cancel']);
    Route::get('/operations/{quoteId}', [\App\Http\Controllers\Api\Developer\V1\OperationController::class, 'show']);
    Route::post('/voices/clone', [\App\Http\Controllers\Api\Developer\V1\VoiceController::class, 'cloneVoice']);
    Route::post('/voices/preview', [\App\Http\Controllers\Api\Developer\V1\VoiceController::class, 'preview']);
    Route::post('/voices', [\App\Http\Controllers\Api\Developer\V1\VoiceController::class, 'save']);
    Route::post('/assets', [\App\Http\Controllers\Api\Developer\V1\MediaController::class, 'store']);
    Route::get('/assets/{assetId}', [\App\Http\Controllers\Api\Developer\V1\MediaController::class, 'show'])->whereNumber('assetId');
    Route::get('/voices', [\App\Http\Controllers\Api\Developer\V1\VoiceController::class, 'index']);
    Route::get('/options', [\App\Http\Controllers\Api\Developer\V1\LookupController::class, 'options']);
    Route::get('/brand-kits', [\App\Http\Controllers\Api\Developer\V1\LookupController::class, 'brandKits']);
    Route::get('/channels', [\App\Http\Controllers\Api\Developer\V1\LookupController::class, 'channels']);
    Route::get('/niches', [\App\Http\Controllers\Api\Developer\V1\LookupController::class, 'niches']);
    Route::get('/caption-presets', [\App\Http\Controllers\Api\Developer\V1\LookupController::class, 'captionPresets']);
    Route::get('/characters', [\App\Http\Controllers\Api\Developer\V1\LookupController::class, 'characters']);
    Route::get('/library', [\App\Http\Controllers\Api\Developer\V1\LookupController::class, 'library']);
    Route::post('/ugc/characters/{characterId}/preview/quotes', [\App\Http\Controllers\Api\Developer\V1\UgcController::class, 'previewQuote'])->whereNumber('characterId');
    Route::post('/ugc/characters/{characterId}/preview', [\App\Http\Controllers\Api\Developer\V1\UgcController::class, 'previewCreate'])->whereNumber('characterId');
    Route::post('/ugc/reference', [\App\Http\Controllers\Api\Developer\V1\UgcController::class, 'reference']);
    Route::post('/ugc/plans', [\App\Http\Controllers\Api\Developer\V1\UgcController::class, 'plans']);
    Route::post('/ugc/quotes', [\App\Http\Controllers\Api\Developer\V1\UgcController::class, 'quotes']);
    Route::post('/ugc/videos', [\App\Http\Controllers\Api\Developer\V1\UgcController::class, 'videos']);
    Route::get('/ugc/allowance', [\App\Http\Controllers\Api\Developer\V1\UgcController::class, 'allowance']);
    // The UGC Creative Director (MCP-BRIEF): brief in, question or priced pitch out, then make.
    Route::post('/ugc/chats', [\App\Http\Controllers\Api\Developer\V1\UgcChatController::class, 'start'])->middleware('throttle:20,1');
    Route::get('/ugc/chats/{id}', [\App\Http\Controllers\Api\Developer\V1\UgcChatController::class, 'show'])->whereUuid('id');
    Route::post('/ugc/chats/{id}/messages', [\App\Http\Controllers\Api\Developer\V1\UgcChatController::class, 'reply'])->whereUuid('id')->middleware('throttle:20,1');
    Route::post('/ugc/chats/{id}/make', [\App\Http\Controllers\Api\Developer\V1\UgcChatController::class, 'make'])->whereUuid('id');
    Route::post('/characters', [\App\Http\Controllers\Api\Developer\V1\CharacterController::class, 'store']);
    Route::patch('/characters/{characterId}', [\App\Http\Controllers\Api\Developer\V1\CharacterController::class, 'update'])->whereNumber('characterId');
    Route::post('/characters/{characterId}/images/quotes', [\App\Http\Controllers\Api\Developer\V1\CharacterController::class, 'imageQuote'])->whereNumber('characterId');
    Route::post('/characters/{characterId}/images', [\App\Http\Controllers\Api\Developer\V1\CharacterController::class, 'imageCreate'])->whereNumber('characterId');
    Route::get('/characters/{characterId}/images/{generationId}', [\App\Http\Controllers\Api\Developer\V1\CharacterController::class, 'imageStatus'])->whereNumber('characterId')->whereNumber('generationId');
    Route::post('/quotes', [\App\Http\Controllers\Api\Developer\V1\QuoteController::class, 'store']);
    Route::post('/videos', [\App\Http\Controllers\Api\Developer\V1\VideoController::class, 'store']);
    Route::get('/videos/{videoId}', [\App\Http\Controllers\Api\Developer\V1\VideoController::class, 'show'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/delivery/handoff', [\App\Http\Controllers\Api\Developer\V1\DeliveryController::class, 'handoff'])->whereNumber('videoId');
    Route::get('/assets/{assetId}/preview', [\App\Http\Controllers\Api\Developer\V1\PreviewController::class, 'asset'])->whereNumber('assetId');
    Route::get('/videos/{videoId}/scenes/{sceneId}/preview', [\App\Http\Controllers\Api\Developer\V1\PreviewController::class, 'scene'])->whereNumber('videoId')->whereNumber('sceneId');
    Route::get('/characters/{characterId}/preview', [\App\Http\Controllers\Api\Developer\V1\PreviewController::class, 'character'])->whereNumber('characterId');
    Route::post('/videos/{videoId}/share', [\App\Http\Controllers\Api\Developer\V1\ShareController::class, 'toggle'])->whereNumber('videoId');
    Route::get('/social-accounts', [\App\Http\Controllers\Api\Developer\V1\PublishController::class, 'accounts']);
    Route::post('/videos/{videoId}/posts', [\App\Http\Controllers\Api\Developer\V1\PublishController::class, 'publish'])->whereNumber('videoId');
    Route::get('/videos/{videoId}/posts', [\App\Http\Controllers\Api\Developer\V1\PublishController::class, 'posts'])->whereNumber('videoId');
    Route::get('/videos/{videoId}/posts/{postId}', [\App\Http\Controllers\Api\Developer\V1\PublishController::class, 'show'])->whereNumber('videoId')->whereNumber('postId');
    Route::get('/videos/{videoId}/result', [\App\Http\Controllers\Api\Developer\V1\VideoController::class, 'result'])->whereNumber('videoId');
    Route::get('/videos/{videoId}/project', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'project'])->whereNumber('videoId');
    Route::get('/videos/{videoId}/project/schema', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'schema'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/proposals', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'propose'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/segment-plans', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'planSegments'])->whereNumber('videoId');
    Route::get('/videos/{videoId}/segment-plans/{planId}', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'segmentPlan'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/proposals/{proposalId}/apply', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'apply'])->whereNumber('videoId')->middleware('edit.history');
    Route::post('/videos/{videoId}/exports', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'export'])->whereNumber('videoId');
    Route::get('/videos/{videoId}/exports', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'exports'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/retry-quotes', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'retryQuote'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/retry', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'retry'])->whereNumber('videoId');
    Route::get('/videos/{videoId}/history', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'history'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/undo', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'undo'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/redo', [\App\Http\Controllers\Api\Developer\V1\EditorController::class, 'redo'])->whereNumber('videoId');
    // Weave (Create) for assistants (L3, 2026-10-09): start, status, reply, price, approve, share, list.
    Route::get('/weave/templates', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'templates']);
    Route::post('/weave/templates/{templateId}/videos', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'fromTemplate'])->where('templateId', '[A-Za-z0-9-]{1,40}');
    Route::get('/weave/videos', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'index']);
    Route::post('/weave/videos', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'store']);
    Route::get('/weave/videos/{id}', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'show'])->whereUuid('id');
    Route::post('/weave/videos/{id}/messages', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'message'])->whereUuid('id');
    Route::post('/weave/videos/{id}/quotes', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'quote'])->whereUuid('id');
    Route::post('/weave/videos/{id}/runs', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'run'])->whereUuid('id');
    Route::post('/weave/videos/{id}/share', [\App\Http\Controllers\Api\Developer\V1\WeaveController::class, 'share'])->whereUuid('id');
    Route::get('/assistant/tools', [\App\Http\Controllers\Api\Developer\V1\AssistantController::class, 'tools']);
    Route::post('/videos/{videoId}/assistant/plans', [\App\Http\Controllers\Api\Developer\V1\AssistantController::class, 'plan'])->whereNumber('videoId');
    Route::post('/videos/{videoId}/assistant/plans/{planId}/apply', [\App\Http\Controllers\Api\Developer\V1\AssistantController::class, 'apply'])->whereNumber('videoId')->middleware('edit.history');
});

Route::prefix('v1')->group(function (): void {
    require __DIR__.'/agency.php';
    Route::get('/health', HealthCheckController::class);

    // Kelviq (Merchant of Record) webhook — unauthenticated, signature-verified
    // (Svix scheme) inside the controller. Kelviq is our sole billing provider.
    Route::post('/webhooks/kelviq', \App\Http\Controllers\Api\V1\Billing\KelviqWebhookController::class);

    // AppSumo lifetime-deal (LTD) — all unauthenticated, verified inside the
    // controllers. Webhook is HMAC-signed; OAuth callback + activate finish
    // account creation for a purchased license.
    Route::post('/webhooks/appsumo', \App\Http\Controllers\Api\V1\Billing\AppSumoWebhookController::class);
    // Launchpad launch IPN — unsigned; the secret is the token in the URL, checked in the controller.
    Route::post('/webhooks/launchpad/{token}', \App\Http\Controllers\Api\V1\Billing\LaunchpadWebhookController::class);
    // JVZoo IPN (OfferIQ's funnel on JVZoo) — signed with cverify, checked in the controller.
    Route::post('/webhooks/jvzoo', \App\Http\Controllers\Api\V1\Billing\JvzooWebhookController::class);
    Route::match(['get', 'post'], '/appsumo/oauth/callback', [\App\Http\Controllers\Api\V1\Billing\AppSumoOAuthController::class, 'callback']);
    Route::post('/appsumo/activate', [\App\Http\Controllers\Api\V1\Billing\AppSumoOAuthController::class, 'activate']);

    // Public content-report endpoint (anyone can submit, no auth required).
    // Rate-limited per-IP inside the controller. Backs the form at /report.
    Route::post('/report-content', [\App\Http\Controllers\Api\V1\Public\ReportContentController::class, 'store']);

    Route::prefix('/auth')->group(function (): void {
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/magic-link', [AuthController::class, 'magicLink']);
        Route::get('/magic-link/verify', [AuthController::class, 'verifyMagicLink']);
        Route::post('/refresh', [AuthController::class, 'refresh']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/logout-all', [AuthController::class, 'logoutAll'])->middleware('auth.jwt');

        // Password reset (unauthenticated forgot-password flow)
        Route::post('/password/forgot', [AuthController::class, 'requestPasswordReset']);
        Route::get('/password/verify',  [AuthController::class, 'verifyPasswordResetToken']);
        Route::post('/password/reset',  [AuthController::class, 'resetPassword']);

        // Set / change password from inside Settings (authenticated)
        Route::post('/password/change', [AuthController::class, 'changePassword'])->middleware('auth.jwt');
    });

    // Public release notes — powers the marketing /changelog.html page.
    // No auth: a release note contains nothing private.
    Route::get('/public/changelog', [\App\Http\Controllers\Api\V1\System\ChangelogController::class, 'publicIndex']);
    // Unauthenticated: lets the register page know whether a plan is required
    // before it will accept a signup, without hardcoding the rule in the SPA.
    Route::get('/public/signup-policy', function () {
        return response()->json(['data' => [
            'require_plan' => (bool) config('billing.require_plan_on_register'),
            'free_signup' => (bool) config('billing.free_signup'),
            'pass_link' => (string) config('billing.kelviq.ugc_pass_link') ?: null,
        ], 'meta' => []]);
    });

    Route::post('/broadcasting/auth', [BroadcastController::class, 'authenticate'])->middleware('auth.jwt');

    // OAuth callbacks — unauthenticated (platform redirects here after approval)
    Route::get('/social/{platform}/callback', [SocialAccountController::class, 'callback'])->where('platform', 'youtube|tiktok|instagram|facebook');

    // Public approval review (token-gated, no auth)
    Route::get('/approve/{token}', [ApprovalController::class, 'publicShow']);
    Route::post('/approve/{token}/decide', [ApprovalController::class, 'publicDecide']);

    // Delivery events from Resend. Public because it is called by them, and
    // verified by signature rather than by session.
    Route::post('/webhooks/resend', \App\Http\Controllers\Api\V1\Webhooks\ResendWebhookController::class);

    // Affiliate portal. Public because affiliates have no user account; each
    // route resolves its own session token and is scoped to that affiliate.
    Route::post('/affiliate/portal/login', [\App\Http\Controllers\Api\V1\Affiliate\PortalController::class, 'login']);
    Route::post('/affiliate/portal/logout', [\App\Http\Controllers\Api\V1\Affiliate\PortalController::class, 'logout']);
    Route::get('/affiliate/portal/summary', [\App\Http\Controllers\Api\V1\Affiliate\PortalController::class, 'summary']);
    Route::get('/affiliate/portal/daily', [\App\Http\Controllers\Api\V1\Affiliate\PortalController::class, 'daily']);
    Route::get('/affiliate/portal/payouts', [\App\Http\Controllers\Api\V1\Affiliate\PortalController::class, 'payouts']);
    Route::post('/affiliate/portal/payment-details', [\App\Http\Controllers\Api\V1\Affiliate\PortalController::class, 'savePaymentDetails']);

    // Records an arrival from ?ref= and returns a cookie. Deliberately public:
    // affiliate traffic has no account yet, and most of it never will at the
    // moment it lands.
    Route::post('/affiliate/click', function (
        \Illuminate\Http\Request $request,
        \App\Services\Affiliate\AffiliateAttribution $attribution,
    ) {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/'],
            'event_id' => ['nullable', 'uuid'],
            'landing_path' => ['nullable', 'string', 'max:255'],
        ]);
        $code = $attribution->recordClick($request, $validated['code']);

        $response = response()->json(['data' => ['tracked' => $code !== null], 'meta' => []]);
        if ($code === null) {
            return $response;
        }

        // Readable by the SPA so it can forward the code into checkout, hence
        // httpOnly false; SameSite lax so it survives the trip back from
        // Kelviq.
        return $response->cookie(
            \App\Services\Affiliate\AffiliateAttribution::COOKIE,
            $code,
            60 * 24 * \App\Services\Affiliate\AffiliateAttribution::WINDOW_DAYS,
            '/', null, true, false, false, 'lax',
        );
    });

    Route::get('/public/creations/{token}', [\App\Http\Controllers\Api\V1\Create\DeliveryController::class, 'show']);

    // Public share page for the /sample/<token> cold-DM motion.
    Route::get('/public/projects/{token}', [\App\Http\Controllers\Api\V1\Project\PublicShareController::class, 'show']);

    Route::middleware(['auth.jwt', \App\Http\Middleware\GuardCompositionAccess::class, \App\Http\Middleware\FreePlanScope::class])->group(function (): void {
        Route::prefix('create')->group(function (): void {
            $controller = \App\Http\Controllers\Api\V1\Create\CreateController::class;
            Route::get('/capabilities', [$controller, 'capabilities']);
            Route::get('/conversations', [$controller, 'index']);
            Route::get('/styles', [$controller, 'styles']);
            Route::get('/brand-library', [$controller, 'brandLibrary']);
            Route::post('/brand-library', [$controller, 'saveBrandItem']);
            Route::delete('/brand-library/{assetId}', [$controller, 'removeBrandItem'])->whereNumber('assetId');
            Route::get('/pronunciations', [$controller, 'pronunciations']);
            Route::put('/pronunciations', [$controller, 'savePronunciations']);
            Route::post('/styles', [$controller, 'saveStyle']);
            Route::patch('/styles/{styleId}', [$controller, 'updateStyle'])->whereUuid('styleId');
            Route::delete('/styles/{styleId}', [$controller, 'deleteStyle'])->whereUuid('styleId');
            Route::post('/conversations', [$controller, 'store']);
            // Script Writer for the dashboard's card modal (2026-10-09): one draft, free, 20 a day per workspace.
            Route::post('/script-writer', [$controller, 'scriptWriter']);
            Route::get('/conversations/{id}', [$controller, 'show']);
            Route::patch('/conversations/{id}', [$controller, 'update']);
            Route::post('/conversations/{id}/messages', [$controller, 'message']);
            // Another concept from the same brief, in a new conversation (owner, 2026-10-15).
            Route::post('/conversations/{id}/concepts', [$controller, 'concept']);
            Route::post('/conversations/{id}/uploads', [$controller, 'upload']);
            Route::post('/conversations/{id}/attachments', [$controller, 'attach']);
            // Documents in Weave (2026-10-09): read in the background; the drawer picks what the video may show.
            Route::post('/conversations/{id}/documents', [$controller, 'addDocument'])->middleware('throttle:20,1,create-documents');
            Route::get('/conversations/{id}/documents/{docId}', [$controller, 'document'])->whereUuid('docId');
            Route::post('/conversations/{id}/documents/{docId}/use', [$controller, 'useDocument'])->whereUuid('docId');
            Route::delete('/conversations/{id}/documents/{docId}', [$controller, 'removeDocument'])->whereUuid('docId');
            Route::post('/conversations/{id}/references', [$controller, 'reference']);
            // C2: our example videos on the empty screen; "Make one like this" attaches one as the style reference.
            Route::get('/samples', [$controller, 'samples']);
            // Templates (owner, 2026-10-16): one library with the examples; the page is staff-only until it is made public.
            $templates = \App\Http\Controllers\Api\V1\Create\TemplateController::class;
            Route::get('/templates', [$templates, 'index']);
            Route::post('/templates', [$templates, 'store']);
            Route::post('/templates/suggest', [$templates, 'suggest'])->middleware('throttle:30,1,create-template-suggest');
            Route::get('/templates/{id}', [$templates, 'show']);
            Route::patch('/templates/{id}', [$templates, 'update']);
            Route::delete('/templates/{id}', [$templates, 'destroy']);
            Route::post('/templates/{id}/use', [$templates, 'use'])->middleware('throttle:20,1,create-template-use');
            Route::get('/conversations/{id}/revisions/{revisionId}/template-draft', [$templates, 'draft']);
            Route::post('/conversations/{id}/samples', [$controller, 'useSample']);
            Route::delete('/conversations/{id}/attachments/{assetId}', [$controller, 'detach'])->whereNumber('assetId');
            Route::post('/conversations/{id}/plans', [$controller, 'plan']);
            Route::get('/conversations/{id}/plan-activity', [$controller, 'planActivity']);
            Route::patch('/conversations/{id}/plans/{planId}', [$controller, 'selectPlan']);
            Route::post('/conversations/{id}/plans/{planId}/approve-step', [$controller, 'approveStep']);
            Route::post('/conversations/{id}/plans/{planId}/directions', [$controller, 'moreDirections']);
            Route::post('/conversations/{id}/quotes', [$controller, 'quote']);
            Route::post('/conversations/{id}/runs', [$controller, 'approve']);
            Route::post('/conversations/{id}/runs/{runId}/retry', [$controller, 'retry']);
            Route::post('/conversations/{id}/runs/{runId}/cancel', [$controller, 'cancel']);
            Route::post('/conversations/{id}/revisions/{revisionId}/save-output', [$controller, 'saveOutput']);
            Route::post('/conversations/{id}/revisions/{revisionId}/restore', [$controller, 'restore']);
            Route::post('/conversations/{id}/revisions/{revisionId}/edits', [$controller, 'freeEdit']);
            Route::get('/conversations/{id}/revisions/{revisionId}/parts', [$controller, 'changeParts']);
            Route::post('/conversations/{id}/revisions/{revisionId}/suggest', [$controller, 'suggestChange']);
            Route::post('/conversations/{id}/revisions/{revisionId}/change', [$controller, 'change']);
            Route::post('/conversations/{id}/revisions/{revisionId}/delivery', [\App\Http\Controllers\Api\V1\Create\DeliveryController::class, 'store']);
            Route::get('/conversations/{id}/revisions/{revisionId}/artifact', [$controller, 'artifact']);
            Route::post('/conversations/{id}/revisions/{revisionId}/note', [$controller, 'noteRevision']);
        });

        // Client workspaces. An agency works for several clients, each kept
        // apart, all spending the agency's one pool of credits.
        // An agency's team: collaborators with a monthly allowance and the clients they may work in (phase 3).
        Route::get('/team', [\App\Http\Controllers\Api\V1\Workspace\TeamController::class, 'index']);
        Route::post('/team', [\App\Http\Controllers\Api\V1\Workspace\TeamController::class, 'store']);
        Route::patch('/team/{userId}', [\App\Http\Controllers\Api\V1\Workspace\TeamController::class, 'update'])->whereNumber('userId');
        Route::post('/team/{userId}/invite', [\App\Http\Controllers\Api\V1\Workspace\TeamController::class, 'resend'])->whereNumber('userId');
        Route::delete('/team/{userId}', [\App\Http\Controllers\Api\V1\Workspace\TeamController::class, 'destroy'])->whereNumber('userId');
        Route::get('/workspaces/clients', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'index']);
        Route::post('/workspaces/clients', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'store']);
        Route::patch('/workspaces/clients/{id}', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'update'])->whereNumber('id');
        Route::delete('/workspaces/clients/{id}', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'destroy'])->whereNumber('id');
        Route::post('/workspaces/clients/{id}/viewers', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'inviteViewer'])->whereNumber('id');
        Route::delete('/workspaces/clients/{id}/viewers/{userId}', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'removeViewer'])->whereNumber('id')->whereNumber('userId');
        Route::post('/workspaces/clients/{id}/credits', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'fund'])->whereNumber('id');
        Route::delete('/workspaces/clients/{id}/credits', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'unfund'])->whereNumber('id');
        Route::get('/workspaces/clients/{id}/viewers', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'viewers'])->whereNumber('id');
        Route::patch('/workspaces/clients/{id}/viewers/{userId}', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'updateViewer'])->whereNumber('id')->whereNumber('userId');
        Route::get('/workspaces/clients/usage', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'usage']);
        Route::post('/workspaces/switch/{id}', [\App\Http\Controllers\Api\V1\Workspace\ClientWorkspaceController::class, 'switch'])->whereNumber('id');

        Route::get('/billing/confirmation/{attempt}', [BillingController::class, 'confirmation'])->whereUuid('attempt');
        Route::get('/billing/status', [BillingController::class, 'status']);
        Route::post('/billing/portal', [BillingController::class, 'portal']);
        // Kelviq (MOR) hosted checkout — returns a checkoutUrl to redirect to.
        Route::post('/billing/kelviq/checkout', [BillingController::class, 'kelviqCheckout']);
        Route::get('/me', [VerificationController::class, 'me']);
        // Frustration feedback from the rageclick prompt (and anywhere else).
        Route::post('/feedback', [\App\Http\Controllers\Api\V1\FeedbackController::class, 'store']);
        Route::post('/feedback/export', [\App\Http\Controllers\Api\V1\FeedbackController::class, 'rate']);
        // Daily streak — Spin & Win retention gamification
        Route::get('/daily-streak', [\App\Http\Controllers\Api\V1\Workspace\DailyStreakController::class, 'show']);
        Route::post('/daily-streak/claim', [\App\Http\Controllers\Api\V1\Workspace\DailyStreakController::class, 'claim']);

        // Cruise Control — chat-driven editor (see spec/CRUISE_CONTROL_PLAN.md)
        Route::post('/cruise/resolve', [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'resolve']);
        Route::post('/cruise/apply',   [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'apply'])->middleware('edit.history');
        Route::post('/cruise/skip',    [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'skip']);
        Route::get('/cruise/conversation/{projectId}', [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'conversation'])->whereNumber('projectId');
        Route::patch('/cruise/settings', [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'updateSettings']);
        Route::patch('/cruise/brief/{projectId}', [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'updateBrief'])->whereNumber('projectId');
        Route::post('/cruise/brief/{projectId}/refresh', [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'refreshBrief'])->whereNumber('projectId');
        Route::post('/cruise/conversation/{projectId}/reset', [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'resetConversation'])->whereNumber('projectId');
        Route::post('/cruise/undo', [\App\Http\Controllers\Api\V1\CruiseControl\CruiseControlController::class, 'undo'])->middleware('edit.history');
        Route::patch('/me', [VerificationController::class, 'updateMe']);
        // The Weave onboarding (2026-10-09): the brand from a website (or a typed name), then the answers and a first brief.
        Route::post('/onboarding/brand', [\App\Http\Controllers\Api\V1\Onboarding\OnboardingController::class, 'brand'])->middleware('throttle:10,1,onboarding-brand');
        Route::post('/onboarding', [\App\Http\Controllers\Api\V1\Onboarding\OnboardingController::class, 'finish'])->middleware('throttle:20,1,onboarding-finish');
        Route::get('/me/export', [VerificationController::class, 'exportMe']);
        Route::delete('/me', [VerificationController::class, 'deleteMe']);
        Route::get('/me/credit-history', [VerificationController::class, 'creditHistory']);
        Route::post('/verification/storage-smoke', [VerificationController::class, 'storageSmoke']);
        // Public catalog of image-gen models the user can pick. Read by the
        // editor's regen modal + wizard one-shot step's model picker.
        Route::get('/image-models', function () {
            return response()->json([
                'data' => ['models' => \App\Services\Generation\Image\ImageAdapterFactory::publicCatalog()],
                'meta' => [],
            ]);
        });

        // Fixed per-operation credit costs the editor prints next to a button.
        // Same reasoning as lipsync-engines below: a number typed into a Vue
        // template is a copy of the pricing that drifts the moment the constant
        // moves. It already had — the music panel advertised "Costs 3 credits"
        // on one line and "Generate music (5 cr)" on the next, while the server
        // charged 2.
        Route::get('/credit-costs', function () {
            $images = app(\App\Services\Generation\Image\ImageAdapterFactory::class);
            $imageModels = [];
            foreach (['nano-banana-pro', 'nano-banana', 'gpt-image-1', 'gpt-image-2', 'flux-schnell', 'sdxl-lightning'] as $key) {
                $imageModels[$key] = [
                    'credits' => $images->costFor($key),
                    // What it costs when a character reference is attached —
                    // a different number for four of the six.
                    'credits_with_reference' => $images->referenceGenerationCost($key),
                ];
            }

            // A tier's price depends on the quality it runs at and doubles past
            // ten seconds, so the label gets the tier's own default quality and
            // says what that default is.
            $videoTiers = [];
            // How long each model has been taking lately, so a backed-up one is flagged before it is picked.
            $speed = rescue(fn () => \App\Services\Generation\AnimationSpeed::recent(), [], false);
            foreach (\App\Services\CreditService::VIDEO_PRICING as $tier => $cfg) {
                $quality = \App\Services\CreditService::videoQuality($tier, null);
                $videoTiers[$tier] = [
                    'quality' => $quality,
                    // Every quality the tier offers, priced for a short clip (a long one is 2×).
                    'qualities' => array_map(fn ($opt) => (int) $opt['cr'], $cfg['options'] ?? []),
                    'credits' => \App\Services\CreditService::animationCost($tier, $quality, 5),
                    'credits_10s_plus' => \App\Services\CreditService::animationCost($tier, $quality, 10),
                    // Each model's own lengths (a list, or min/max), and how its price scales: by the second from
                    // per_second_base, else 10 s and up = 2x. sound: it can make the clip's own sound, at that multiplier.
                    'lengths' => \App\Services\Generation\Video\ReplicateI2VAdapter::LENGTHS[$tier] ?? [5, 10],
                    'per_second_base' => \App\Services\CreditService::VIDEO_PER_SECOND_BASE[$tier] ?? null,
                    'sound' => \App\Services\Generation\Video\ReplicateI2VAdapter::takesSound($tier),
                    'sound_multiplier' => \App\Services\CreditService::VIDEO_SOUND_MULTIPLIER[$tier] ?? 1.0,
                    'recent_minutes' => $speed[$tier]['median_minutes'] ?? null,
                    'slow' => (bool) ($speed[$tier]['slow'] ?? false),
                ];
            }

            return response()->json(['data' => ['costs' => [
                'ai_music' => \App\Services\CreditService::AI_MUSIC,
                'video_restyle_per_second' => \App\Services\CreditService::VIDEO_RESTYLE_PER_SECOND, // keyed by engine
                'video_oneshot_per_second' => \App\Services\CreditService::VIDEO_ONESHOT_PER_SECOND,
                'tts'      => \App\Services\CreditService::TTS_GEMINI,
                'tts_clone' => \App\Services\CreditService::TTS_CLONE,
                'tts_standard' => \App\Services\CreditService::TTS,
                // A scene bound to a character with a reference photo is priced at this, whatever the model.
                'ai_character' => \App\Services\CreditService::AI_CHARACTER,
                // "Change something, keep the shot" runs the edit model against the scene's own picture.
                'image_edit' => $images->referenceGenerationCost(\App\Jobs\EditSceneImageJob::EDIT_MODEL),
                // The AI video tab's storyboard: three frames, priced per model, with and without a reference image.
                'storyboard' => collect(\App\Jobs\DrawStoryboardJob::MODELS)->mapWithKeys(fn (string $m) => [$m => [
                    'reference' => \App\Jobs\DrawStoryboardJob::cost($m, true),
                    'no_reference' => \App\Jobs\DrawStoryboardJob::cost($m, false),
                ]])->all(),
                'pdf_vision_page' => \App\Services\CreditService::PDF_VISION_PAGE,
                'image_models' => $imageModels,
                'video_tiers'  => $videoTiers,
            ]], 'meta' => []]);
        });

        // Lip-sync engines the spokesperson tier can run on. The editor needs
        // the per-second rate to price a clip, and shipping the formula to the
        // client instead left a copy of the pricing in JavaScript that drifted
        // the moment the server's changed.
        Route::get('/lipsync-engines', function () {
            $engines = [];
            foreach ((array) config('services.lipsync.engines', []) as $key => $engine) {
                $engines[] = [
                    'key'    => $key,
                    'label'  => $engine['label'] ?? $key,
                    'output' => $engine['output'] ?? null,
                    // Credits per second, already on the house video peg, so
                    // the client multiplies by length and nothing else.
                    'credits_per_second' => (int) ceil(
                        (float) ($engine['cost_usd_per_second'] ?? 0.14)
                        / \App\Services\CreditService::VIDEO_COGS_PER_CREDIT
                    ),
                ];
            }

            return response()->json([
                'data' => [
                    'engines' => $engines,
                    'default' => (string) config('services.lipsync.default', 'fabric'),
                    'min_seconds' => \App\Services\CreditService::SPOKESPERSON_MIN_SECONDS,
                ],
                'meta' => [],
            ]);
        });

        // Catalog of image styles with sample thumbnail URLs (rendered by
        // `php artisan generate:style-samples` and stored in B2 at
        // style-samples/<key>.jpg). Drives the editor's style picker.
        Route::get('/image-styles', function (\App\Services\Media\StorageService $storage) {
            $styles = [];
            foreach (\App\Services\Generation\Image\ImageStyleDescriptors::META as $key => $meta) {
                $styles[] = [
                    'key'         => $key,
                    'label'       => $meta['label'],
                    'description' => $meta['description'],
                    'sample_url'  => $storage->url("style-samples/{$key}.jpg"),
                ];
            }
            return response()->json([
                'data' => ['styles' => $styles],
                'meta' => [],
            ]);
        });
        Route::get('/changelog', [\App\Http\Controllers\Api\V1\System\ChangelogController::class, 'index']);
        Route::post('/changelog/seen', [\App\Http\Controllers\Api\V1\System\ChangelogController::class, 'markSeen']);
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/{notificationId}/read', [NotificationController::class, 'markRead'])->whereNumber('notificationId');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::get('/voice-profiles', [VoiceProfileController::class, 'index']);
        Route::post('/voice-profiles', [VoiceProfileController::class, 'store']);
        Route::post('/voice-profiles/clone', [VoiceProfileController::class, 'clone']);
        Route::post('/voice-profiles/preview', [VoiceProfileController::class, 'preview']);
        Route::delete('/voice-profiles/{voiceProfileId}', [VoiceProfileController::class, 'destroy'])->whereNumber('voiceProfileId');
        Route::get('/caption-presets', [CaptionPresetController::class, 'index']);
        Route::post('/caption-presets', [CaptionPresetController::class, 'store']);
        Route::delete('/caption-presets/{presetId}', [CaptionPresetController::class, 'destroy'])->whereNumber('presetId');
        Route::get('/characters', [CharacterController::class, 'index']);
        Route::post('/characters', [CharacterController::class, 'store']);
        Route::get('/characters/{characterId}', [CharacterController::class, 'show'])->whereNumber('characterId');
        Route::patch('/characters/{characterId}', [CharacterController::class, 'update'])->whereNumber('characterId');
        Route::delete('/characters/{characterId}', [CharacterController::class, 'destroy'])->whereNumber('characterId');
        Route::post('/characters/{characterId}/generate-image', [CharacterController::class, 'generateImage'])->whereNumber('characterId');
        Route::post('/characters/{characterId}/generate-sheet', [CharacterController::class, 'generateSheet'])->whereNumber('characterId');
        Route::get('/characters/{characterId}/sheet', [CharacterController::class, 'sheet'])->whereNumber('characterId');
        Route::get('/character-image-generations/{generationId}', [CharacterController::class, 'generationStatus'])->whereNumber('generationId');
        Route::get('/niches', [NicheController::class, 'index']);
        Route::get('/fonts', [FontController::class, 'index']);
        Route::get('/visual-styles', [ImageStyleController::class, 'index']);
        Route::get('/image-generation/styles', [ImageStyleController::class, 'index']);
        // UGC ads — released. Available to every plan except Free, which is
        // gated inside the controller (ugcGate) with an upgrade prompt so a
        // Free user can see the feature but not spend on it.
        Route::prefix('/ugc')->group(function (): void {
            Route::get('/takes', [UgcController::class, 'takes']);
            Route::post('/plan', [UgcController::class, 'plan']);
            Route::post('/suggest', [UgcController::class, 'suggest']);
            Route::post('/quote', [UgcController::class, 'quote']);
            Route::post('/reanchor', [UgcController::class, 'reanchor']);
            Route::post('/reference', [UgcController::class, 'reference']);
            Route::post('/variants', [UgcController::class, 'variants']);
            Route::post('/generate', [UgcController::class, 'generate']);
            Route::post('/generate-one-shot', [UgcController::class, 'generateOneShot']);
            Route::post('/characters/{characterId}/variant-preview', [UgcController::class, 'variantPreview'])->whereNumber('characterId');
            Route::post('/read-link', [UgcController::class, 'readLink']);
            Route::post('/fetch-video', [UgcController::class, 'fetchVideo']);
            Route::post('/scenes/{sceneId}/retry', [UgcController::class, 'sceneRetry'])->whereNumber('sceneId');
            // UGC Ads as a conversation (2026-10-10).
            Route::get('/settings', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'settings']);
            Route::get('/chats', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'index']);
            Route::post('/chats', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'store'])->middleware('throttle:20,1');
            Route::get('/chats/{id}', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'show'])->whereUuid('id');
            Route::post('/chats/{id}/messages', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'message'])->whereUuid('id')->middleware('throttle:20,1');
            Route::post('/chats/{id}/make', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'make'])->whereUuid('id');
            Route::post('/chats/{id}/rewrite', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'rewrite'])->whereUuid('id')->middleware('throttle:10,1');
            Route::post('/chats/{id}/retry', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'retry'])->whereUuid('id');
            Route::post('/chats/{id}/attachments/remove', [\App\Http\Controllers\Api\V1\Ugc\UgcChatController::class, 'removeAttachment'])->whereUuid('id');
            // SECTIONS: remake one section of a delivered one-take, or step back to the version before.
            Route::get('/takes/{projectId}/sections', [\App\Http\Controllers\Api\V1\Ugc\UgcSectionController::class, 'index'])->whereNumber('projectId');
            Route::post('/takes/{projectId}/sections/{index}/remake', [\App\Http\Controllers\Api\V1\Ugc\UgcSectionController::class, 'remake'])->whereNumber('projectId')->whereNumber('index');
            Route::post('/takes/{projectId}/sections/revert', [\App\Http\Controllers\Api\V1\Ugc\UgcSectionController::class, 'revert'])->whereNumber('projectId');

            // My Footage: bring a video, correct our read of it, plan and
            // produce your version. Same gate as the rest of UGC.
            Route::get('/footage', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'index']);
            Route::post('/footage', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'store']);
            Route::get('/footage/{id}', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'show'])->whereNumber('id');
            Route::patch('/footage/{id}', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'update'])->whereNumber('id');
            Route::post('/footage/{id}/read', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'read'])->whereNumber('id');
            Route::post('/footage/{id}/plan', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'plan'])->whereNumber('id');
            Route::post('/footage/{id}/restyle', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'restyle'])->whereNumber('id');
            Route::post('/footage/{id}/produce', [\App\Http\Controllers\Api\V1\Ugc\FootageController::class, 'produce'])->whereNumber('id');
        });

        // Key management is session-only: a key must not be able to mint more
        // of itself (enforced in AuthenticateWithJwt::FORBIDDEN).
        Route::get('/api-keys', [\App\Http\Controllers\Api\V1\Developer\ApiKeyController::class, 'index']);
        Route::post('/api-keys', [\App\Http\Controllers\Api\V1\Developer\ApiKeyController::class, 'store']);
        Route::delete('/api-keys/{keyId}', [\App\Http\Controllers\Api\V1\Developer\ApiKeyController::class, 'destroy'])->whereNumber('keyId');
        Route::post('/api-keys/{keyId}/rotate', [\App\Http\Controllers\Api\V1\Developer\ApiKeyController::class, 'rotate'])->whereNumber('keyId');

        Route::prefix('/admin')->middleware(['admin', 'admin.ip'])->group(function (): void {
            // Customer economics: money in against real cost, per workspace (2026-10-11).
            Route::get('/economics', [\App\Http\Controllers\Api\V1\Admin\EconomicsController::class, 'index']);
            Route::get('/create-trajectories', [\App\Http\Controllers\Api\V1\Admin\CreateTrajectoryController::class, 'index']);
            Route::get('/create-trajectories/{id}', [\App\Http\Controllers\Api\V1\Admin\CreateTrajectoryController::class, 'show'])->whereUuid('id');
            Route::get('/affiliates', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'index']);
            Route::post('/affiliates', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'store']);
            Route::patch('/affiliates/{id}', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'update'])->whereNumber('id');
            Route::post('/affiliates/{id}/regenerate-key', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'regenerateKey'])->whereNumber('id');
            Route::get('/affiliates/{id}/conversions', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'conversions'])->whereNumber('id');
            Route::get('/affiliates/{id}/statement.csv', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'statement'])->whereNumber('id');
            Route::get('/affiliates/{id}/payouts', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'payouts'])->whereNumber('id');
            Route::get('/affiliates/{id}/payment-details', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'paymentDetails'])->whereNumber('id');
            Route::post('/affiliates/{id}/payment-details/verify', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'verifyPaymentDetails'])->whereNumber('id');
            Route::post('/affiliates/{id}/payouts/{payoutId}/status', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'updatePayoutStatus'])->whereNumber('id')->whereNumber('payoutId');
            Route::post('/affiliates/{id}/payouts', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'createPayout'])->whereNumber('id');
            Route::get('/affiliates/{id}/payouts/{payoutId}/statement.csv', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'statement'])->whereNumber('id')->whereNumber('payoutId');
            Route::post('/affiliates/{id}/payouts/{payoutId}/void', [\App\Http\Controllers\Api\V1\Admin\AffiliateController::class, 'voidPayout'])->whereNumber('id')->whereNumber('payoutId');
            Route::get('/overview', [AdminController::class, 'overview']);
            Route::get('/users', [AdminController::class, 'users']);
            Route::get('/users/{userId}', [AdminController::class, 'userDetail'])->whereNumber('userId');
            Route::post('/users/{userId}/impersonate', [AdminController::class, 'impersonate'])->whereNumber('userId');
            Route::get('/workspaces', [AdminController::class, 'workspaces']);
            // Client sub-accounts and their members, kept out of the users
            // and workspaces lists so neither count is overstated.
            Route::get('/client-workspaces', [AdminController::class, 'clientWorkspaces']);
            Route::patch('/workspaces/{workspaceId}/plan', [AdminController::class, 'updateWorkspacePlan'])->whereNumber('workspaceId');
            Route::patch('/workspaces/{workspaceId}/status', [AdminController::class, 'updateWorkspaceStatus'])->whereNumber('workspaceId');
            Route::get('/workspaces/{workspaceId}/credit-ledger', [AdminController::class, 'workspaceCreditLedger'])->whereNumber('workspaceId');
            Route::get('/videos', [AdminController::class, 'videos']);
            Route::get('/jobs', [AdminController::class, 'jobs']);
            Route::get('/spend-chart', [AdminController::class, 'spendChart']);
            Route::get('/audit-log', [AdminController::class, 'auditLog']);
            // Inbound billing webhooks (?provider=kelviq|appsumo).
            Route::get('/billing-webhooks', [AdminController::class, 'billingWebhooks']);
            Route::get('/failure-traces', [AdminController::class, 'failureTraces']);
            Route::get('/storage', [AdminController::class, 'storage']);

            // Admin mail — single customer or segment broadcast from hello@
            Route::get('/mail/recipients', [\App\Http\Controllers\Api\V1\Admin\AdminMailController::class, 'recipients']);
            Route::post('/mail/send', [\App\Http\Controllers\Api\V1\Admin\AdminMailController::class, 'send']);
            Route::get('/mail/history', [\App\Http\Controllers\Api\V1\Admin\AdminMailController::class, 'history']);
            Route::get('/mail/draft', [\App\Http\Controllers\Api\V1\Admin\AdminMailController::class, 'draft']);
            // POST too: an instruction can run to a paragraph, which does not
            // belong in a query string.
            Route::post('/mail/draft', [\App\Http\Controllers\Api\V1\Admin\AdminMailController::class, 'draft']);
            Route::get('/mail/log', [\App\Http\Controllers\Api\V1\Admin\AdminMailController::class, 'log']);

            // Trust & Safety — moderation events triage
            Route::get('/moderation/events', [\App\Http\Controllers\Api\V1\Admin\AdminModerationController::class, 'index']);
            Route::get('/moderation/events/{eventId}', [\App\Http\Controllers\Api\V1\Admin\AdminModerationController::class, 'show'])->whereNumber('eventId');
            Route::patch('/moderation/events/{eventId}', [\App\Http\Controllers\Api\V1\Admin\AdminModerationController::class, 'review'])->whereNumber('eventId');

            // SFX library
            // Stock presenters' pencil sheets for Seedance (owner, 2026-10-19).
            Route::get('/presenters', [\App\Http\Controllers\Api\V1\Admin\AdminPresenterController::class, 'index']);
            Route::post('/presenters/sheets/missing', [\App\Http\Controllers\Api\V1\Admin\AdminPresenterController::class, 'makeMissing']);
            Route::post('/presenters/{characterId}/sheet', [\App\Http\Controllers\Api\V1\Admin\AdminPresenterController::class, 'upload'])->whereNumber('characterId');
            Route::post('/presenters/{characterId}/sheet/remake', [\App\Http\Controllers\Api\V1\Admin\AdminPresenterController::class, 'remake'])->whereNumber('characterId');
            Route::get('/sfx', [\App\Http\Controllers\Api\V1\Admin\AdminSfxController::class, 'index']);
            Route::post('/sfx', [\App\Http\Controllers\Api\V1\Admin\AdminSfxController::class, 'store']);
            Route::patch('/sfx/{soundId}', [\App\Http\Controllers\Api\V1\Admin\AdminSfxController::class, 'update'])->whereNumber('soundId');
            Route::delete('/sfx/{soundId}', [\App\Http\Controllers\Api\V1\Admin\AdminSfxController::class, 'destroy'])->whereNumber('soundId');
        });
        Route::prefix('/assets')->group(function (): void {
            Route::get('/orphaned', [AssetController::class, 'orphaned']);
            Route::get('/', [AssetController::class, 'index']);
            Route::post('/', [AssetController::class, 'store']);
            Route::get('/{assetId}', [AssetController::class, 'show'])->whereNumber('assetId');
            Route::patch('/{assetId}', [AssetController::class, 'update'])->whereNumber('assetId');
            Route::delete('/{assetId}', [AssetController::class, 'destroy'])->whereNumber('assetId');
        });

        // Bundled royalty-free SFX library
        Route::get('/sfx', [SfxController::class, 'index']);
        Route::post('/sfx/{soundId}/import', [SfxController::class, 'import'])->whereNumber('soundId');
        Route::prefix('/collections')->group(function (): void {
            Route::get('/', [CollectionController::class, 'index']);
            Route::post('/', [CollectionController::class, 'store']);
            Route::patch('/{collectionId}', [CollectionController::class, 'update'])->whereNumber('collectionId');
            Route::delete('/{collectionId}', [CollectionController::class, 'destroy'])->whereNumber('collectionId');
        });
        Route::prefix('/workspaces')->group(function (): void {
            Route::get('/', [WorkspaceController::class, 'index']);
            Route::post('/', [WorkspaceController::class, 'store']);
            Route::get('/{workspaceId}', [WorkspaceController::class, 'show'])->whereNumber('workspaceId');
            Route::patch('/{workspaceId}', [WorkspaceController::class, 'update'])->whereNumber('workspaceId');
            Route::delete('/{workspaceId}', [WorkspaceController::class, 'destroy'])->whereNumber('workspaceId');
        });

        Route::prefix('/series')->group(function (): void {
            Route::get('/', [SeriesController::class, 'index']);
            Route::post('/', [SeriesController::class, 'store']);
            Route::get('/{seriesId}', [SeriesController::class, 'show'])->whereNumber('seriesId');
            Route::patch('/{seriesId}', [SeriesController::class, 'update'])->whereNumber('seriesId');
            Route::delete('/{seriesId}', [SeriesController::class, 'destroy'])->whereNumber('seriesId');
            Route::get('/{seriesId}/episodes', [SeriesController::class, 'episodes'])->whereNumber('seriesId');
        });

        Route::prefix('/channels')->group(function (): void {
            Route::get('/', [ChannelController::class, 'index']);
            Route::post('/', [ChannelController::class, 'store']);
            Route::get('/{channelId}', [ChannelController::class, 'show'])->whereNumber('channelId');
            Route::patch('/{channelId}', [ChannelController::class, 'update'])->whereNumber('channelId');
            Route::delete('/{channelId}', [ChannelController::class, 'destroy'])->whereNumber('channelId');
        });

        Route::prefix('/brand-kits')->group(function (): void {
            Route::get('/', [BrandKitController::class, 'index']);
            Route::post('/', [BrandKitController::class, 'store']);
            Route::get('/{brandKitId}', [BrandKitController::class, 'show'])->whereNumber('brandKitId');
            Route::patch('/{brandKitId}', [BrandKitController::class, 'update'])->whereNumber('brandKitId');
            Route::delete('/{brandKitId}', [BrandKitController::class, 'destroy'])->whereNumber('brandKitId');
        });

        Route::post('/projects/estimate-credits', [CreditEstimateController::class, 'estimate']);
        // Dry run for an uploaded PDF — free, no rendering, no credits spent.
        Route::post('/projects/analyze-pdf', \App\Http\Controllers\Api\V1\Project\PdfAnalysisController::class);
        // Animate every scene at once. Returns a costed preview unless confirm=true.
        Route::post('/projects/{projectId}/animate-all', \App\Http\Controllers\Api\V1\Project\BulkAnimateController::class)->whereNumber('projectId')->middleware('edit.history');
        // Restyle every scene's image at once. Costed preview unless confirm=true.
        Route::post('/projects/{projectId}/restyle-all', \App\Http\Controllers\Api\V1\Project\BulkVisualController::class)->whereNumber('projectId')->middleware('edit.history');
        // Re-record every scene's voiceover. Costed preview unless confirm=true.
        Route::post('/projects/{projectId}/rerecord-all', \App\Http\Controllers\Api\V1\Project\BulkVoiceController::class)->whereNumber('projectId')->middleware('edit.history');

        // The dashboard's setup steps (2026-10-08).
        Route::get('/dashboard/setup', [\App\Http\Controllers\Api\V1\DashboardController::class, 'setup']);
        Route::get('/dashboard/recent', [\App\Http\Controllers\Api\V1\DashboardController::class, 'recent']);
        Route::get('/dashboard/ideas', [\App\Http\Controllers\Api\V1\DashboardController::class, 'ideas']);
        Route::get('/dashboard/agency', [\App\Http\Controllers\Api\V1\DashboardController::class, 'agency']);
        Route::get('/client-home', [\App\Http\Controllers\Api\V1\Workspace\ClientHomeController::class, 'show']);

        Route::prefix('/projects')->group(function (): void {
            Route::get('/', [ProjectController::class, 'index']);
            Route::get('/queue', [ProjectController::class, 'queue']);
            Route::post('/', [ProjectController::class, 'store']);
            Route::post('/one-shot/plan', [ProjectController::class, 'planOneShot']);
            Route::post('/one-shot', [ProjectController::class, 'storeOneShot']);
            Route::get('/{projectId}', [ProjectController::class, 'show'])->whereNumber('projectId');
            Route::patch('/{projectId}', [ProjectController::class, 'update'])->whereNumber('projectId')->middleware('edit.history');
            Route::post('/{projectId}/editor-opened', [ProjectController::class, 'editorOpened'])->whereNumber('projectId');
            Route::get('/{projectId}/exports/{exportId}/freshness', [ProjectController::class, 'exportFreshness'])->whereNumber(['projectId', 'exportId']);
            Route::get('/{projectId}/exports', [ProjectController::class, 'exports'])->whereNumber('projectId');
            Route::get('/{projectId}/script-review', [ProjectController::class, 'scriptReview'])->whereNumber('projectId');
            Route::post('/{projectId}/script-review', [ProjectController::class, 'approveScriptReview'])->whereNumber('projectId');
            Route::get('/{projectId}/variants', [VariantController::class, 'index'])->whereNumber('projectId');
            Route::post('/{projectId}/variants', [VariantController::class, 'store'])->whereNumber('projectId');
            Route::get('/{projectId}/localizations', [LocalizationController::class, 'index'])->whereNumber('projectId');
            Route::post('/{projectId}/localizations', [LocalizationController::class, 'store'])->whereNumber('projectId');
            Route::post('/{projectId}/export', [ProjectController::class, 'export'])->whereNumber('projectId');
            // On-demand hook generation + scoring (C9) — re-roll ranked hook options
            Route::post('/{projectId}/hooks/generate', [ProjectController::class, 'generateHooks'])->whereNumber('projectId');
            // Toggle public share link for the /sample/<token> page
            Route::post('/{projectId}/share', [\App\Http\Controllers\Api\V1\Project\PublicShareController::class, 'toggle'])->whereNumber('projectId');
            Route::post('/{projectId}/resume-failed', [ProjectController::class, 'resumeFailed'])->whereNumber('projectId')->middleware('edit.history');
            Route::post('/{projectId}/retry-generation', [ProjectController::class, 'retryGeneration'])->whereNumber('projectId')->middleware('edit.history');
            Route::post('/{projectId}/duplicate', [ProjectController::class, 'duplicate'])->whereNumber('projectId');
            // Undo / redo (2026-10-10).
            Route::get('/{projectId}/history', [\App\Http\Controllers\Api\V1\Project\EditHistoryController::class, 'show'])->whereNumber('projectId');
            Route::post('/{projectId}/undo', [\App\Http\Controllers\Api\V1\Project\EditHistoryController::class, 'undo'])->whereNumber('projectId');
            Route::post('/{projectId}/redo', [\App\Http\Controllers\Api\V1\Project\EditHistoryController::class, 'redo'])->whereNumber('projectId');
            Route::delete('/{projectId}', [ProjectController::class, 'destroy'])->whereNumber('projectId');
        });

        Route::prefix('/variant-sets')->group(function (): void {
            Route::post('/{variantSetId}/export', [VariantController::class, 'export'])->whereNumber('variantSetId');
            Route::post('/{variantSetId}/retry-failed', [VariantController::class, 'retryFailed'])->whereNumber('variantSetId');
        });

        Route::delete('/variants/{variantId}', [VariantController::class, 'destroy'])->whereNumber('variantId');

        // ── Social accounts & publishing ─────────────────────────────────────
        Route::prefix('/social')->group(function (): void {
            Route::get('/accounts', [SocialAccountController::class, 'index']);
            Route::get('/{platform}/connect', [SocialAccountController::class, 'connect'])->where('platform', 'youtube|tiktok|instagram|facebook');
            // Finish a Meta connection where the grant covered several Pages.
            Route::post('/select-page', [SocialAccountController::class, 'selectPage']);
            Route::delete('/accounts/{accountId}', [SocialAccountController::class, 'destroy'])->whereNumber('accountId');
            Route::post('/generate-caption', [SocialAccountController::class, 'generateCaption']);
        });

        Route::get('/exports/completed', [ScheduledPostController::class, 'completedExports']);

        Route::prefix('/scheduled-posts')->group(function (): void {
            Route::get('/', [ScheduledPostController::class, 'index']);
            Route::post('/', [ScheduledPostController::class, 'store']);
            Route::patch('/{postId}', [ScheduledPostController::class, 'update'])->whereNumber('postId');
            Route::delete('/{postId}', [ScheduledPostController::class, 'destroy'])->whereNumber('postId');
            Route::post('/{postId}/retry', [ScheduledPostController::class, 'retry'])->whereNumber('postId');
        });
        Route::post('/localization-links/{localizationLinkId}/retry', [LocalizationController::class, 'retry'])->whereNumber('localizationLinkId');

        // Client approval links
        Route::prefix('/approvals')->group(function (): void {
            Route::get('/', [ApprovalController::class, 'index']);
            Route::post('/', [ApprovalController::class, 'store']);
            Route::delete('/{approvalId}', [ApprovalController::class, 'revoke'])->whereNumber('approvalId');
            // Decide while signed in. The public token route still exists for
            // reviewers who were only ever sent a link.
            Route::post('/{approvalId}/decide', [ApprovalController::class, 'decide'])->whereNumber('approvalId');
        });

        Route::prefix('/scenes')->middleware('edit.history')->group(function (): void {
            Route::post('/', [SceneController::class, 'store']);
            Route::post('/generate-draft', [SceneController::class, 'generateDraft']);
            Route::patch('/reorder', [SceneController::class, 'reorder']);
            Route::patch('/{sceneId}', [SceneController::class, 'update'])->whereNumber('sceneId');
            Route::get('/{sceneId}/preview', [SceneController::class, 'preview'])->whereNumber('sceneId');
            Route::post('/{sceneId}/regenerate-voice', [SceneController::class, 'regenerateVoice'])->whereNumber('sceneId');
            Route::post('/{sceneId}/swap-visual', [SceneController::class, 'swapVisual'])->whereNumber('sceneId');
            Route::get('/{sceneId}/visual-candidates', [SceneController::class, 'visualCandidates'])->whereNumber('sceneId')->middleware('throttle:30,1');
            Route::post('/{sceneId}/generate-image', [SceneController::class, 'generateImage'])->whereNumber('sceneId');
            Route::post('/{sceneId}/edit-image', [SceneController::class, 'editImage'])->whereNumber('sceneId');
            Route::post('/{sceneId}/animate', [SceneController::class, 'animate'])->whereNumber('sceneId');
            Route::post('/{sceneId}/animate/revert', [SceneController::class, 'revertAnimation'])->whereNumber('sceneId');
            Route::post('/{sceneId}/animate/cancel', [SceneController::class, 'cancelAnimation'])->whereNumber('sceneId');
            Route::post('/{sceneId}/animate/use-history', [SceneController::class, 'useAnimationFromHistory'])->whereNumber('sceneId');
            Route::post('/{sceneId}/storyboard', [SceneController::class, 'storyboard'])->whereNumber('sceneId');
            Route::post('/{sceneId}/clip-check', [SceneController::class, 'clipCheck'])->whereNumber('sceneId')->middleware('throttle:30,1');
            Route::post('/{sceneId}/clip-sound', [SceneController::class, 'clipSound'])->whereNumber('sceneId');
            Route::post('/{sceneId}/transition', [SceneController::class, 'transition'])->whereNumber('sceneId');
            Route::post('/{sceneId}/transition/all', [SceneController::class, 'transitionAll'])->whereNumber('sceneId');
            Route::get('/{sceneId}/previous-frame', [SceneController::class, 'previousFrame'])->whereNumber('sceneId')->middleware('throttle:30,1');
            Route::get('/{sceneId}/edge-frame', [SceneController::class, 'edgeFrame'])->whereNumber('sceneId')->middleware('throttle:120,1');
            Route::post('/{sceneId}/regenerate-music', [SceneController::class, 'regenerateMusic'])->whereNumber('sceneId');
            Route::post('/{sceneId}/rewrite', [SceneController::class, 'rewrite'])->whereNumber('sceneId');
            Route::post('/{sceneId}/duplicate', [SceneController::class, 'duplicate'])->whereNumber('sceneId');
            Route::delete('/{sceneId}', [SceneController::class, 'destroy'])->whereNumber('sceneId');
        });
    });
});
