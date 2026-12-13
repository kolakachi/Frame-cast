<?php

namespace Tests\Feature;

use App\Services\Generation\Video\ReplicateVeoAdapter;
use App\Services\Vendors\VendorAlerts;
use Illuminate\Support\Facades\{Cache, Http, Log};
use Tests\TestCase;

/** 2026-10-10: Replicate ran out of credit and every UGC video failed with nobody told. */
class ReplicateCreditAlertTest extends TestCase
{
    public function test_running_out_of_replicate_credit_marks_it_down_and_new_videos_are_refused_with_a_clear_message(): void
    {
        Cache::flush();
        Log::spy();
        config(['services.replicate.api_token' => 'test']);
        Http::fake(['api.replicate.com/*' => Http::response(['title' => 'Insufficient credit', 'detail' => 'You have insufficient credit to run this model.'], 402)]);

        try {
            app(ReplicateVeoAdapter::class)->start('a prompt', 6, null, 'omni');
            $this->fail('a refused submit throws');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Insufficient credit', $e->getMessage());
        }

        $this->assertSame('vendor_credit', VendorAlerts::down('replicate')['kind'] ?? null);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'Vendor alert')->once();

        try {
            VendorAlerts::assertUp(['replicate']);
            $this->fail('new work is held while the account is down');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
            $this->assertStringContainsString('temporarily unavailable on our side', $e->getMessage());
            $this->assertStringNotContainsString('Replicate', $e->getMessage(), 'users never see the vendor name');
        }
    }

    /** 2026-12-13: OpenRouter ran dry; Seedance takes held credits, failed and refunded one after another (ws 49). */
    public function test_running_out_of_openrouter_credit_marks_it_down_and_new_takes_are_refused_before_any_hold(): void
    {
        Cache::flush();
        config(['services.openrouter.api_key' => 'test']);
        $body = ['error' => ['message' => "This request's maximum cost exceeds your available credits. Add credits, or request a shorter or lower-resolution video.", 'code' => 402, 'metadata' => ['reason' => 'weight_exceeds_budget']]];
        Http::fake(['openrouter.ai/*' => Http::response($body, 402)]);

        try {
            app(\App\Services\Generation\Video\OpenRouterVideoAdapter::class)->start('seedance25', 'a prompt', 6, null, [], null, '720p', '9:16');
            $this->fail('a refused submit throws');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('exceeds your available credits', $e->getMessage());
        }
        $this->assertSame('vendor_credit', VendorAlerts::down('openrouter')['kind'] ?? null);
        // Read from the text alone too, whatever status it came with.
        $this->assertSame('vendor_credit', \App\Services\Vendors\VendorError::classify(json_encode($body)));

        // The check runs before anything else in the take's start, so nothing is held.
        $this->withoutMiddleware();
        $this->postJson('/api/v1/ugc/generate-one-shot', [])
            ->assertStatus(503)->assertSee('temporarily unavailable on our side')->assertDontSee('OpenRouter');
    }
}
