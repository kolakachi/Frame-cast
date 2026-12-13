<?php

namespace Tests\Unit;

use App\Services\Generation\Image\DalleImageAdapter;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DalleRetiredModelTest extends TestCase
{
    public function test_a_call_naming_the_retired_gpt_image_1_uses_the_default_model(): void
    {
        // OpenAI answered "The model 'gpt-image-1' does not exist" (2026-12-13) and prod's env still named it.
        config(['services.openai.api_key' => 'test', 'services.openai.image_model' => 'gpt-image-1']);
        Http::fake(['api.openai.com/*' => Http::response(['data' => [['b64_json' => base64_encode('png')]]])]);
        rescue(fn () => app(DalleImageAdapter::class)->generate('A mug', 'realistic', '9:16'), null, false);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'images/generations') && $r['model'] === 'gpt-image-2');
    }
}
