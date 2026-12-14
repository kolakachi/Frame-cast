<?php

namespace Tests\Feature;

use App\Services\Create\PlanMediaExecutor;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2026-12-13: Seedance on OpenRouter could not open Replicate file links, so every Create shot failed "resource download failed". */
class SeedanceInlineImagesTest extends TestCase
{
    public function test_seedance_on_openrouter_gets_images_inline_and_other_models_keep_replicate_links(): void
    {
        config(['services.ugc.seedance_openrouter' => true, 'services.openrouter.api_key' => 'test', 'services.replicate.api_token' => 'test']);
        Http::fake(['api.replicate.com/v1/files' => Http::response(['urls' => ['get' => 'https://api.replicate.com/v1/files/abc']], 201)]);
        $upload = (new \ReflectionClass(PlanMediaExecutor::class))->getMethod('uploadImages');
        $executor = app(PlanMediaExecutor::class);
        $images = [['bytes' => 'PNGDATA', 'mime' => 'image/png', 'name' => 'the mug']];

        $this->assertSame([['url' => 'data:image/png;base64,'.base64_encode('PNGDATA'), 'name' => 'the mug']], $upload->invoke($executor, $images, 'seedance25'));
        Http::assertNothingSent();

        $this->assertSame('https://api.replicate.com/v1/files/abc', $upload->invoke($executor, $images, 'omni')[0]['url']);
        // Seedance on Replicate (the OpenRouter route off) still reads Replicate links.
        config(['services.ugc.seedance_openrouter' => false]);
        $this->assertSame('https://api.replicate.com/v1/files/abc', $upload->invoke($executor, $images, 'seedance25')[0]['url']);
    }

    /** 2026-12-14: the clip checker asked Replicate about OpenRouter jobs, so a run waited on finished clips until it timed out. */
    public function test_openrouter_clips_are_checked_at_openrouter_and_collected_with_our_key(): void
    {
        config(['services.openrouter.api_key' => 'test', 'services.openrouter.url' => 'https://openrouter.ai/api/v1', 'services.replicate.api_token' => 'test']);
        Http::fake([
            'openrouter.ai/api/v1/videos/job-run' => Http::response(['status' => 'in_progress']),
            'openrouter.ai/api/v1/videos/job-done/content*' => Http::response('MP4BYTES'),
            'openrouter.ai/api/v1/videos/job-done' => Http::response(['status' => 'completed', 'unsigned_urls' => ['https://openrouter.ai/api/v1/videos/job-done/content?index=0'], 'usage' => ['cost' => 0.93]]),
            'openrouter.ai/api/v1/videos/job-bad' => Http::response(['status' => 'failed', 'error' => 'content flagged as sensitive']),
        ]);
        $executor = app(PlanMediaExecutor::class);

        $this->assertSame('running', $executor->pollJob('or:job-run')['status']);

        $done = $executor->pollJob('or:job-done');
        $this->assertSame('succeeded', $done['status']);
        $fetch = (new \ReflectionClass(PlanMediaExecutor::class))->getMethod('fetch');
        $target = sys_get_temp_dir().'/shot-'.uniqid().'.mp4';
        $this->assertSame($target, $fetch->invoke($executor, $done['url'], $target));
        $this->assertSame('MP4BYTES', file_get_contents($target));
        @unlink($target);

        $bad = $executor->pollJob('or:job-bad');
        $this->assertSame(['failed', true], [$bad['status'], $bad['declined']]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'api.replicate.com'));

        // Only files this adapter downloaded may be read from disk.
        $this->assertFalse(\App\Services\Generation\Video\OpenRouterVideoAdapter::isOwnDownload('/etc/passwd'));
    }
}
