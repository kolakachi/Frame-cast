<?php

namespace App\Services\Generation\Video;

use App\Services\Generation\ProviderFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Seedance 2.5 through OpenRouter's video API (owner, 2026-10-18: a week's trial for UGC). A job is submitted, polled and
 * downloaded; ReplicateVeoAdapter hands its Seedance takes here while services.ugc.seedance_openrouter is on, with ids
 * prefixed "or:" so polling and cancelling find their way back.
 *
 * Seedance declines any picture it reads as a real person (InputImageSensitiveContentDetected.PrivacyInformation), at
 * submit and free of charge. That refusal is raised as FACE_DECLINED, so the chat can make the take on Omni instead.
 */
class OpenRouterVideoAdapter
{
    public const MODELS = ['seedance25' => 'bytedance/seedance-2.5', 'happywan' => 'alibaba/happywan'];

    /**
     * Each model's own limits here (OpenRouter's /api/v1/videos/models): clip lengths and resolutions. HappyWan (Classic's
     * "happywan" tier, owner 2026-12-18) makes 2 to 45 s at 480p, 720p or 1080p, from words, a first frame, a first and
     * last frame, or reference images.
     */
    private const LIMITS = [
        'seedance25' => ['min' => 4, 'max' => 30, 'resolutions' => ['480p', '720p']],
        'happywan' => ['min' => 2, 'max' => 45, 'resolutions' => ['480p', '720p', '1080p']],
    ];

    /** In every error for a presenter Seedance would not render; the chat keys its Omni fallback on it. */
    public const FACE_DECLINED = 'The video model declined this segment: it would not render the presenter from their picture. Nothing was charged.';

    public function configured(): bool
    {
        return (string) config('services.openrouter.api_key', '') !== '';
    }

    /**
     * @param  list<string>  $referenceImages  data URIs or URLs, at most 9
     * @return string the OpenRouter job id
     */
    public function start(string $engine, string $prompt, int $seconds, ?string $startFrame, array $referenceImages, ?int $seed, string $resolution, string $aspectRatio, string|array|null $audioUrl = null, ?string $endFrame = null, bool $withSound = true): string
    {
        // Seedance 2.5, or one of the UGC models offered through OpenRouter (UgcVideoModels, 2026-10-21): each with its own
        // lengths, size and inputs.
        $more = isset(self::MODELS[$engine]) ? null : (\App\Services\Ugc\UgcVideoModels::MODELS[$engine] ?? null);
        $model = self::MODELS[$engine] ?? $more['id'] ?? throw new \InvalidArgumentException('OpenRouter has no '.$engine.' model here.');
        $limits = self::LIMITS[$engine] ?? self::LIMITS['seedance25'];
        $body = [
            'model' => $model,
            'prompt' => $prompt,
            'duration' => $more ? \App\Services\Ugc\UgcVideoModels::snap($engine, $seconds) : max($limits['min'], min($limits['max'], $seconds)),
            // Always said outright: HappyWan makes 1080p, its dearest, when none is given.
            'resolution' => $more ? $more['resolution'] : (in_array($resolution, $limits['resolutions'], true) ? $resolution : '720p'),
            'aspect_ratio' => $aspectRatio,
            'generate_audio' => $withSound,
        ];
        // Reference photos only where the model takes them; the others start from the first frame alone.
        if ($more && empty($more['refs'])) { $referenceImages = []; $audioUrl = null; }
        if ($more) $audioUrl = null;
        if ($seed !== null) $body['seed'] = $seed;
        if ($startFrame !== null) {
            $body['frame_images'] = [['type' => 'image_url', 'image_url' => ['url' => $startFrame], 'frame_type' => 'first_frame']];
            if ($endFrame !== null) $body['frame_images'][] = ['type' => 'image_url', 'image_url' => ['url' => $endFrame], 'frame_type' => 'last_frame'];
        }
        $refs = array_map(fn ($url) => ['type' => 'image_url', 'image_url' => ['url' => $url]], array_slice(array_values($referenceImages), 0, 9));
        // One audio, or several voice samples in order (audio 1, audio 2: one per speaker).
        foreach (array_slice(array_values(array_filter((array) $audioUrl, 'is_string')), 0, 4) as $url) $refs[] = ['type' => 'audio_url', 'audio_url' => ['url' => $url]];
        if ($refs !== []) $body['input_references'] = $refs;

        $response = $this->http()->timeout(120)->post($this->url('/videos'), $body);
        $id = (string) ($response->json('id') ?? '');
        if (! $response->successful() || $id === '') {
            $why = mb_substr($response->body(), 0, 400);
            if (self::faceDeclined($why)) {
                \Illuminate\Support\Facades\Log::info('openrouter video: presenter declined', ['model' => $model, 'error' => $why]);
                throw new ProviderFailed(self::FACE_DECLINED);
            }
            if (stripos($why, 'SensitiveContent') !== false) {
                throw new ProviderFailed('The video model declined this segment — its moderation flags some content even in tasteful ads. Nothing was charged; rephrase the framing and retry.');
            }
            \App\Services\Vendors\VendorAlerts::observe('openrouter', 'OpenRouter video submit failed: '.$why, $response->status(), ['kind' => 'video:'.$engine]);
            $message = ($more['label'] ?? ['happywan' => 'HappyWan'][$engine] ?? 'Seedance').' submit failed: '.mb_substr($why, 0, 200);
            throw ProviderFailed::rejectedAtStart($response->status()) ? new ProviderFailed($message) : new \RuntimeException($message);
        }
        \App\Services\Vendors\VendorAlerts::recovered('openrouter');
        // The poll's answer names no model; the usage recorder reads it from here.
        Cache::put('openrouter-video-model:'.$id, $model, now()->addDays(3));

        return $id;
    }

    /** A URL the finished video downloads from (or a local file), null on timeout; throws on failure. */
    public function pollUntilDone(string $id, int $maxSeconds = 900): ?string
    {
        $deadline = time() + $maxSeconds;
        while (time() < $deadline) {
            $state = $this->check($id);
            if ($state['status'] === 'succeeded') return $state['file'];
            if ($state['status'] === 'failed') {
                if ($state['face_declined']) throw new ProviderFailed(self::FACE_DECLINED);
                if ($state['declined']) {
                    throw new ProviderFailed('The video model declined this segment — its moderation flags some content even in tasteful ads. Nothing was charged; rephrase the framing and retry.');
                }
                throw new ProviderFailed('The video model failed: '.mb_substr($state['error'], 0, 300));
            }
            sleep(10);
        }

        return null;
    }

    /**
     * One look at a job, without waiting (2026-12-14: Create's plan media checks its clips this way; it asked Replicate
     * for OpenRouter ids and waited on clips that were long done). A finished clip is downloaded here, since its
     * content link needs our key: 'file' is a local path, or the signed link when OpenRouter gives one.
     *
     * @return array{status: 'running'|'failed'|'succeeded', file?: ?string, error?: string, declined?: bool, face_declined?: bool, cost_usd?: ?float}
     */
    public function check(string $id): array
    {
        $job = $this->http()->timeout(30)->get($this->url('/videos/'.$id))->json() ?? [];
        $status = (string) ($job['status'] ?? '');
        $cost = isset($job['usage']['cost']) ? (float) $job['usage']['cost'] : null;
        if ($status === 'completed') {
            $url = (string) ($job['urls'][0] ?? '');
            if ($url !== '') return ['status' => 'succeeded', 'file' => $url, 'cost_usd' => $cost];
            $base = tempnam(sys_get_temp_dir(), self::TEMP_PREFIX); @unlink($base); $path = $base.'.mp4';
            file_put_contents($path, $this->http()->timeout(300)->get($this->url('/videos/'.$id.'/content'), ['index' => 0])->body());
            return filesize($path) ? ['status' => 'succeeded', 'file' => $path, 'cost_usd' => $cost] : ['status' => 'failed', 'error' => 'The video model finished without a clip.', 'declined' => false, 'face_declined' => false];
        }
        if (in_array($status, ['failed', 'cancelled', 'error'], true)) {
            $error = mb_substr((string) json_encode($job['error'] ?? $status), 0, 400);
            \Illuminate\Support\Facades\Log::info('openrouter video failed', ['id' => $id, 'error' => $error]);
            $face = self::faceDeclined($error);
            return ['status' => 'failed', 'error' => $error, 'face_declined' => $face, 'declined' => $face || stripos($error, 'sensitive') !== false];
        }

        return ['status' => 'running'];
    }

    /** Where check() puts a downloaded clip: fetch() in PlanMediaExecutor reads local files only under this prefix. */
    public const TEMP_PREFIX = 'openrouter-';

    public static function isOwnDownload(string $path): bool
    {
        $real = realpath($path);
        return $real !== false && is_file($real) && str_starts_with($real, rtrim((string) realpath(sys_get_temp_dir()), '/').'/'.self::TEMP_PREFIX);
    }

    public static function faceDeclined(string $error): bool
    {
        return str_contains($error, 'PrivacyInformation') || stripos($error, 'may contain real person') !== false;
    }

    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withToken((string) config('services.openrouter.api_key'))->acceptJson();
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.openrouter.url', 'https://openrouter.ai/api/v1'), '/').$path;
    }
}
