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
}
