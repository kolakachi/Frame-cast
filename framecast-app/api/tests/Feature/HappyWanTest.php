<?php

namespace Tests\Feature;

use App\Services\CreditService;
use App\Services\Generation\ProviderFailed;
use App\Services\Generation\Video\ReplicateI2VAdapter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * HappyWan in Classic (owner, 2026-12-18): Alibaba's model through OpenRouter, at 480p, 720p or 1080p. These pin what
 * it is sent, that the chosen resolution is always said (it makes 1080p, its dearest, when none is), its price, and
 * that its clips are collected and resumed at OpenRouter, never asked of Replicate.
 */
class HappyWanTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'services.openrouter.api_key' => 'or-test', 'services.openrouter.url' => 'https://openrouter.test/api/v1']);
        Http::preventStrayRequests();
    }

    /** At cost since 2026-12-19: $0.05 / $0.10 / $0.20 a second at 1.15 cents a credit, by the second. */
    public function test_it_costs_its_provider_price_by_the_second_at_each_resolution(): void
    {
        $this->assertSame(22, CreditService::animationCost('happywan', '480p', 5));
        $this->assertSame(44, CreditService::animationCost('happywan', '480p', 10));
        $this->assertSame(36, CreditService::animationCost('happywan', '480p', 8), '8 s at $0.40');
        $this->assertSame(44, CreditService::animationCost('happywan', '720p', 5));
        $this->assertSame(87, CreditService::animationCost('happywan', '1080p', 5));
        $this->assertSame(44, CreditService::animationCost('happywan', null, 5), 'default 720p');
        $this->assertSame(22, CreditService::animationCost('happywan', '480p', 5, true), 'sound costs nothing extra');
        $this->assertSame(0.25, CreditService::animationCogsUsd('happywan', '480p', 5));
        $this->assertSame(2, ReplicateI2VAdapter::lengthFor('happywan', 1));
        $this->assertSame(30, ReplicateI2VAdapter::lengthFor('happywan', 40));
        $this->assertTrue(ReplicateI2VAdapter::takesSound('happywan'));
        $this->assertTrue(ReplicateI2VAdapter::takesNoImage('happywan'));
        $this->assertTrue(ReplicateI2VAdapter::takesReferences('happywan'));
        $this->assertTrue(ReplicateI2VAdapter::takesEndFrame('happywan'));
    }

    public function test_a_clip_goes_to_openrouter_from_its_start_and_end_frames_at_the_chosen_resolution(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos' => Http::response(['id' => 'hw-1']),
            'openrouter.test/api/v1/videos/hw-1' => Http::response(['status' => 'completed', 'urls' => ['https://openrouter.test/signed/hw.mp4']]),
        ]);
        $created = null;
        $r = (new ReplicateI2VAdapter())->animate('https://cdn.test/start.png', 'she turns to the door', 'happywan', 6, [
            'resolution' => '480p', 'aspect_ratio' => '9:16', 'with_sound' => false, 'end_image_url' => 'https://cdn.test/end.png',
            'on_prediction_created' => function (string $id) use (&$created) { $created = $id; }]);

        $this->assertSame('or:hw-1', $created, 'kept for the reaper, who asks OpenRouter');
        $this->assertSame('https://openrouter.test/signed/hw.mp4', $r['video_url']);
        $this->assertSame('alibaba/happywan', $r['model_slug']);
        $this->assertSame(6, $r['duration_seconds']);
        Http::assertSent(function (Request $req) {
            if ($req->method() !== 'POST') return false;
            $b = $req->data();
            return $b['model'] === 'alibaba/happywan' && $b['resolution'] === '480p' && $b['duration'] === 6 && $b['aspect_ratio'] === '9:16'
                && $b['generate_audio'] === false && $b['prompt'] === 'she turns to the door'
                && $b['frame_images'][0]['frame_type'] === 'first_frame' && $b['frame_images'][0]['image_url']['url'] === 'https://cdn.test/start.png'
                && $b['frame_images'][1]['frame_type'] === 'last_frame' && ! isset($b['input_references']);
        });
        Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'replicate.com'));
    }

    public function test_1080p_and_sound_are_sent_when_chosen_and_references_go_without_a_frame(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos' => Http::response(['id' => 'hw-2']),
            'openrouter.test/api/v1/videos/hw-2' => Http::response(['status' => 'completed', 'urls' => ['https://openrouter.test/signed/hw2.mp4']]),
        ]);
        (new ReplicateI2VAdapter())->animate('', 'a market at dusk', 'happywan', 5, [
            'resolution' => '1080p', 'aspect_ratio' => '16:9', 'with_sound' => true, 'reference_image_urls' => ['https://cdn.test/ref.png']]);

        Http::assertSent(function (Request $req) {
            if ($req->method() !== 'POST') return false;
            $b = $req->data();
            return $b['resolution'] === '1080p' && $b['generate_audio'] === true && $b['aspect_ratio'] === '16:9'
                && ! isset($b['frame_images']) && $b['input_references'][0]['image_url']['url'] === 'https://cdn.test/ref.png';
        });
    }

    /** A spoken line's voice goes as an audio reference; refused with it, the clip starts once more without it. */
    public function test_a_spoken_lines_voice_goes_as_an_audio_reference_and_a_refusal_of_it_retries_without(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos' => Http::sequence()
                ->push(['error' => ['message' => 'audio references are not supported with frame images']], 400)
                ->push(['id' => 'hw-5']),
            'openrouter.test/api/v1/videos/hw-5' => Http::response(['status' => 'completed', 'urls' => ['https://openrouter.test/signed/hw5.mp4']]),
        ]);
        $r = (new ReplicateI2VAdapter())->animate('https://cdn.test/start.png', 'Edmond says: "Mercedes."', 'happywan', 5, [
            'resolution' => '480p', 'aspect_ratio' => '16:9', 'with_sound' => true, 'reference_audio_url' => 'https://cdn.test/line.mp3']);

        $this->assertSame('https://openrouter.test/signed/hw5.mp4', $r['video_url']);
        $posts = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $req) => $req->method() === 'POST')->values();
        $this->assertCount(2, $posts);
        $first = $posts[0]->data();
        $this->assertSame([['type' => 'audio_url', 'audio_url' => ['url' => 'https://cdn.test/line.mp3']]], $first['input_references']);
        $this->assertSame('first_frame', $first['frame_images'][0]['frame_type'], 'with the still as its first frame');
        $this->assertTrue($first['generate_audio']);
        $this->assertArrayNotHasKey('input_references', $posts[1]->data(), 'the retry goes without the voice');
        $this->assertSame('Edmond says: "Mercedes."', $posts[1]->data()['prompt'], 'and still says the line');
    }

    /** Several voice samples go in order, after the character sheets: audio 1, audio 2. */
    public function test_several_voice_samples_go_as_audio_references_in_order(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos' => Http::response(['id' => 'hw-7']),
            'openrouter.test/api/v1/videos/hw-7' => Http::response(['status' => 'completed', 'urls' => ['https://openrouter.test/signed/hw7.mp4']]),
        ]);
        (new ReplicateI2VAdapter())->animate('', 'Morrel and Edmond talk.', 'happywan', 8, [
            'resolution' => '480p', 'aspect_ratio' => '16:9', 'reference_image_urls' => ['https://cdn.test/morrel.png', 'https://cdn.test/edmond.png'],
            'reference_audio_url' => 'https://cdn.test/morrel.wav', 'reference_audio_urls' => ['https://cdn.test/morrel.wav', 'https://cdn.test/edmond.wav']]);

        Http::assertSent(function (Request $req) {
            if ($req->method() !== 'POST') return false;
            $refs = $req->data()['input_references'] ?? [];
            return array_column($refs, 'type') === ['image_url', 'image_url', 'audio_url', 'audio_url']
                && $refs[2]['audio_url']['url'] === 'https://cdn.test/morrel.wav' && $refs[3]['audio_url']['url'] === 'https://cdn.test/edmond.wav'
                && $req->data()['generate_audio'] === true;
        });
        $this->assertStringContainsString('Audio 1 is the voice of the first speaker', \App\Services\Generation\Video\NativeSpeech::samplePrompt('x', 2));
    }

    public function test_an_unknown_resolution_is_sent_as_720p_never_left_to_the_dear_default(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos' => Http::response(['id' => 'hw-3']),
            'openrouter.test/api/v1/videos/hw-3' => Http::response(['status' => 'completed', 'urls' => ['https://openrouter.test/signed/hw3.mp4']]),
        ]);
        (new ReplicateI2VAdapter())->animate('https://cdn.test/start.png', '', 'happywan', 5, ['resolution' => '4k']);

        Http::assertSent(fn (Request $req) => $req->method() === 'POST' && $req->data()['resolution'] === '720p' && $req->data()['prompt'] !== '');
    }

    public function test_a_resumed_clip_is_asked_of_openrouter_and_a_decline_names_happywan(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos' => Http::response(['id' => 'hw-4']),
            'openrouter.test/api/v1/videos/hw-4' => Http::sequence()
                ->push(['status' => 'in_progress'])
                ->push(['status' => 'failed', 'error' => ['message' => 'SensitiveContent detected']]),
        ]);
        app(\App\Services\Generation\Video\OpenRouterVideoAdapter::class)->start('happywan', 'p', 5, 'https://cdn.test/s.png', [], null, '480p', '9:16');
        $adapter = new ReplicateI2VAdapter();

        $this->assertNull($adapter->pollExisting('or:hw-4'), 'still running: asked again next sweep');
        try {
            $adapter->pollExisting('or:hw-4');
            $this->fail('a declined clip fails');
        } catch (ProviderFailed $e) {
            $this->assertStringContainsString("HappyWan's content filter declined", $e->getMessage());
            $this->assertStringContainsString('not charged', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'replicate.com'));
    }
}
