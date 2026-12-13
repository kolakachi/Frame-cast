<?php

namespace App\Services\Generation\Image;

use App\Services\ApiUsageService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class DalleImageAdapter implements ImageGenerationAdapter
{
    /** OpenAI models that no longer exist; calls naming them use ImageAdapterFactory::DEFAULT_MODEL. */
    public const RETIRED_MODELS = ['gpt-image-1'];

    private const ASPECT_RATIO_MAP = [
        '9:16' => '1024x1536',
        '16:9' => '1536x1024',
        '1:1'  => '1024x1024',
    ];

    private const ASPECT_RATIO_COMPOSITION = [
        '9:16' => 'Vertical portrait frame. Compose the scene upright — subjects stand or scene elements fill the frame top-to-bottom, not left-to-right. Do not rotate.',
        '16:9' => 'Horizontal landscape frame. Wide cinematic composition, left-to-right.',
        '1:1'  => 'Square frame. Centered balanced composition.',
    ];

    private const STYLE_PROMPT_MAP = [
        'cinematic'    => 'cinematic photography, dramatic lighting, film grain, shallow depth of field,',
        'dark'         => 'dark moody atmosphere, deep shadows, high contrast, noir style,',
        'anime'        => 'anime illustration style, vibrant colors, cel-shaded,',
        'documentary'  => 'documentary photography style, natural lighting, realistic,',
        'minimalist'   => 'minimalist composition, clean background, simple shapes, muted tones,',
        'realistic'    => 'photorealistic, highly detailed, sharp focus, natural lighting,',
        'vintage'      => 'vintage film photography, faded colors, grain texture, retro aesthetic,',
        'neon'         => 'neon lights, cyberpunk aesthetic, glowing colors, night scene,',
        'photorealistic' => 'photorealistic cinematic still, natural skin texture, dramatic practical lighting,',
        'cyberpunk_80s' => '1980s cyberpunk film still, neon haze, retro futurist tech,',
        'anime_80s' => '1980s anime style, hand-painted cel animation, soft film grain,',
        'anime_90s' => '1990s anime style, painted backgrounds, expressive cinematic framing,',
        'dark_fantasy' => 'dark fantasy art, gothic atmosphere, ethereal lighting, dramatic shadows,',
        'fantasy_retro' => 'retro fantasy illustration, painterly wizard-core atmosphere, storybook lighting,',
        'comic' => 'dynamic comic book illustration, bold ink, vivid color, dramatic panel composition,',
        'film_noir' => 'black and white film noir, hard shadows, moody cinematic lighting,',
        'line_drawing' => 'clean pencil line drawing, monochrome sketch, minimal shading,',
        'watercolor' => 'soft watercolor illustration, paper texture, delicate color washes,',
        'paper_cutout' => 'paper cutout collage style, layered paper texture, graphic shapes,',
        'cartoon' => 'modern cartoon illustration, clean shapes, expressive character style,',
        '3d_animated' => '3D animated film style, Pixar-quality rendering, volumetric lighting, subsurface scattering, soft rim light, cinematic depth of field, detailed facial features,',
    ];

    public function __construct(
        private readonly ApiUsageService $usage,
    ) {
    }

    public function generate(
        string $prompt,
        string $style,
        string $aspectRatio = '9:16',
        array $options = []
    ): array {
        $apiKey = config('services.openai.api_key');

        $size = self::ASPECT_RATIO_MAP[$aspectRatio] ?? '1024x1792';
        // STYLE_PROMPT_MAP is kept for the trailing-comma DALL-E phrasing; if a key isn't
        // in the local map, fall back to the shared ImageStyleDescriptors so new picker
        // styles don't silently drop.
        // 'custom' bypasses the local STYLE_PROMPT_MAP and pulls the user's
        // free-text descriptor straight from options.
        $stylePrefix = ($style === ImageStyleDescriptors::CUSTOM)
            ? ImageStyleDescriptors::for(ImageStyleDescriptors::CUSTOM, $options['custom_style'] ?? null)
            : (self::STYLE_PROMPT_MAP[$style] ?? ImageStyleDescriptors::for($style));
        if ($stylePrefix !== '' && substr($stylePrefix, -1) !== ',') {
            $stylePrefix .= ',';
        }
        $composition = self::ASPECT_RATIO_COMPOSITION[$aspectRatio] ?? self::ASPECT_RATIO_COMPOSITION['9:16'];
        $fullPrompt = trim("{$stylePrefix} {$prompt}. {$composition} No text, no writing, no letters, no words, no watermarks, no captions, no signs with readable text.");
        // options['openai_model_override'] lets the picker route a specific
        // OpenAI model name (e.g. gpt-image-2 for text-to-image, not just
        // for the /edits character path) without changing the global config.
        $model = (string) ($options['openai_model_override'] ?? config('services.openai.image_model', ImageAdapterFactory::DEFAULT_MODEL));
        // OpenAI retired gpt-image-1 ("does not exist", 2026-12-13): every call still naming it, including prod's
        // OPENAI_IMAGE_MODEL, goes to the default model instead of failing.
        if (in_array($model, self::RETIRED_MODELS, true)) $model = ImageAdapterFactory::DEFAULT_MODEL;
        // gpt-image-1 uses low/medium/high; dall-e-3 used standard/hd
        $rawQuality = (string) ($options['quality'] ?? 'medium');
        $quality = match ($rawQuality) {
            'hd', 'high'        => 'high',
            'standard', 'medium' => 'medium',
            'low'               => 'low',
            default             => 'medium',
        };
        $usageContext = $this->usage->contextFromOptions($options);

        if (empty($apiKey)) {
            return $this->localFallback($prompt, $style, $size);
        }

        try {
            $response = Http::withToken($apiKey)
                // gpt-image-1 can take 60-90s under load; 60s was timing out
                // ("cURL error 28"). The job timeout is 300s, so there's room.
                ->timeout(120)
                ->post('https://api.openai.com/v1/images/generations', [
                    'model'   => $model,
                    'prompt'  => $fullPrompt,
                    'n'       => 1,
                    'size'    => $size,
                    'quality' => $quality,
                ])
                ->throw()
                ->json();

            $image = $response['data'][0];
            [$width, $height] = explode('x', $size);

            // gpt-image-1 may return b64_json instead of url — normalise to a data URI so
            // downstream storeImage() can still Http::get() it or we decode directly.
            $imageUrl = $image['url'] ?? null;
            $imageB64 = ($imageUrl === null && isset($image['b64_json'])) ? $image['b64_json'] : null;

            $this->usage->record([
                ...$usageContext,
                'provider' => 'openai',
                'service' => 'image_generation',
                'operation' => 'image',
                'model' => $model,
                'status' => 'succeeded',
                'units' => 1,
                'estimated_cost_usd' => $this->usage->estimateImageCost($model, $quality, $size),
                'metadata_json' => [
                    ...($usageContext['metadata_json'] ?? []),
                    'style' => $style,
                    'size' => $size,
                    'quality' => $quality,
                ],
            ]);

            return [
                'provider_key'    => 'dalle',
                'image_url'       => $imageUrl,
                'image_b64'       => $imageB64,
                'width'           => (int) $width,
                'height'          => (int) $height,
                'seed'            => null,
                'revised_prompt'  => $image['revised_prompt'] ?? null,
            ];
        } catch (RequestException $e) {
            $message = $this->friendlyExceptionMessage($e);
            $this->usage->record([
                ...$usageContext,
                'provider' => 'openai',
                'service' => 'image_generation',
                'operation' => 'image',
                'model' => $model,
                'status' => 'failed',
                'units' => 1,
                'estimated_cost_usd' => 0,
                'error_code' => (string) $e->response?->status(),
                'error_message' => $message,
                'metadata_json' => [
                    ...($usageContext['metadata_json'] ?? []),
                    'style' => $style,
                    'size' => $size,
                    'quality' => $quality,
                ],
            ]);
            Log::error('DALL-E image generation failed', [
                'prompt' => $fullPrompt,
                'error'  => $e->getMessage(),
                'friendly_error' => $message,
            ]);
            throw new RuntimeException($message, previous: $e);
        }
    }

    public function providerKey(): string
    {
        return 'dalle';
    }

    private function localFallback(string $prompt, string $style, string $size): array
    {
        [$width, $height] = explode('x', $size);

        return [
            'provider_key'   => 'dalle_fallback',
            'image_url'      => "https://picsum.photos/{$width}/{$height}?blur=2",
            'width'          => (int) $width,
            'height'         => (int) $height,
            'seed'           => null,
            'revised_prompt' => "[Fallback] {$style}: {$prompt}",
        ];
    }

    private function friendlyExceptionMessage(RequestException $exception): string
    {
        $response = $exception->response;
        $status = $response?->status();
        $payload = $response?->json() ?? [];
        $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
        $code = strtolower((string) ($error['code'] ?? ''));
        $type = strtolower((string) ($error['type'] ?? ''));
        $message = strtolower((string) ($error['message'] ?? $exception->getMessage()));

        if (
            str_contains($code, 'content_policy') ||
            str_contains($type, 'content_policy') ||
            str_contains($message, 'safety') ||
            str_contains($message, 'policy')
        ) {
            return 'This image could not be generated because the prompt may violate the image safety policy. Please revise the prompt and try again.';
        }

        // Provider account problems (billing hard limit, exhausted quota) are
        // OUR outage, not the user's prompt. Say so, page the team via Sentry,
        // and never blame the prompt — that misdirects users into rewriting
        // perfectly good prompts while generation is actually down.
        if (
            str_contains($code, 'billing') ||
            str_contains($code, 'insufficient_quota') ||
            str_contains($message, 'billing hard limit') ||
            str_contains($message, 'exceeded your current quota')
        ) {
            report(new \RuntimeException('OpenAI image billing/quota exhausted: '.$message));

            return 'Image generation is temporarily unavailable on our side — the team has been notified. Your credits were not charged; please try again later.';
        }

        if ($status === 401 || str_contains($code, 'invalid_api_key')) {
            return 'Image generation is not configured correctly. Please contact support.';
        }

        if ($status === 429) {
            return 'Image generation is temporarily busy. Please wait a moment and try again.';
        }

        if ($status !== null && $status >= 500) {
            return 'The image provider is temporarily unavailable. Please try again shortly.';
        }

        return 'Image generation failed. Please revise the prompt and try again.';
    }
}
