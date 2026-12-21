<?php

namespace Tests\Feature;

use App\Jobs\AnimateSceneJob;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Services\CruiseControl\CruiseActionRunService;
use App\Services\Generation\Video\I2VAdapter;
use App\Services\Generation\Video\PredictionStillRunning;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{Broadcast, DB, Event, Http, Redis, Schema};
use RuntimeException;
use Tests\TestCase;

/**
 * A slow video model is not a failed one. A backed-up Seedance Pro took 71–96
 * minutes; giving up at six refunded the customer, started duplicate
 * predictions, and left the clips we were billed for uncollected. These pin
 * the replacement: keep the prediction and the charge while it runs, collect
 * it later, refund exactly once if it really fails or passes the ceiling, and
 * never let a progress broadcast fail paid work.
 */
class SlowAnimationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        config(['database.default' => 'slow_test', 'database.connections.slow_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('slow_test');
        Http::preventStrayRequests();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        foreach ([
            'workspaces' => ['name', 'plan_tier', 'status'],
            'projects'   => ['workspace_id', 'channel_id', 'created_by_user_id', 'aspect_ratio', 'title', 'status'],
            'scenes'     => ['project_id', 'scene_order', 'visual_asset_id', 'visual_style', 'image_generation_settings_json'],
            'assets'     => ['workspace_id', 'channel_id', 'asset_type', 'title', 'description', 'storage_url',
                             'thumbnail_url', 'duration_seconds', 'dimensions_json', 'mime_type', 'tags', 'usage_count', 'status', 'created_by_user_id', 'source'],
            'users'      => ['workspace_id', 'email'],
        ] as $table => $columns) {
            Schema::create($table, function (Blueprint $t) use ($columns) {
                $t->id();
                foreach ($columns as $c) { $t->text($c)->nullable(); }
                $t->timestamps();
            });
        }
        Schema::create('credit_ledger', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('workspace_id'); $t->string('operation');
            foreach (['spent_by_workspace_id', 'user_id', 'project_id', 'scene_id'] as $c) {
                $t->unsignedBigInteger($c)->nullable();
            }
            $t->decimal('upstream_cost_usd', 12, 6)->nullable();
            $t->integer('credits'); $t->integer('balance_after')->nullable();
            $t->json('metadata')->nullable(); $t->timestamps();
        });
        Schema::table('workspaces', fn (Blueprint $t) => $t->integer('credits_topup')->default(0));
        Schema::table('workspaces', fn (Blueprint $t) => $t->integer('credits_monthly')->default(0));
        $this->app->instance(CruiseActionRunService::class, \Mockery::mock(CruiseActionRunService::class)->shouldIgnoreMissing());
    }

    /** @return array{0:Scene,1:int} */
    private function scene(array $settings = []): array
    {
        $ws = DB::table('workspaces')->insertGetId(['name' => 'W', 'plan_tier' => 'starter', 'status' => 'active', 'credits_topup' => 1000]);
        $project = Project::query()->create(['workspace_id' => $ws, 'aspect_ratio' => '9:16', 'title' => 'Ad', 'status' => 'ready_for_review']);
        $still = Asset::query()->create(['workspace_id' => $ws, 'asset_type' => 'image', 'title' => 'still',
            'storage_url' => 'https://cdn.test/still.png', 'mime_type' => 'image/png']);
        $scene = Scene::query()->create(['project_id' => $project->id, 'scene_order' => 1, 'visual_asset_id' => $still->id,
            'image_generation_settings_json' => $settings]);

        return [$scene, $ws];
    }

    public function test_a_new_picture_clears_an_earlier_animation_error_but_not_a_running_one_or_a_new_one(): void
    {
        // 2026-10-10: "Animation needs a still image" stayed on a scene swapped back to an image and blocked export.
        [$scene, $ws] = $this->scene(['animation_last_error' => 'Animation needs a still image, but this scene has only a video.', 'animation_cancel_requested' => true]);
        $image = Asset::query()->create(['workspace_id' => $ws, 'asset_type' => 'image', 'title' => 'new', 'storage_url' => 'https://cdn.test/new.png', 'mime_type' => 'image/png']);
        $scene->forceFill(['visual_asset_id' => $image->id])->save();
        $s = $scene->fresh()->image_generation_settings_json;
        $this->assertNull($s['animation_last_error']);
        $this->assertFalse($s['animation_cancel_requested']);

        // A save that records a new error with the picture keeps it; a running animation keeps its state.
        $scene->forceFill(['visual_asset_id' => $image->id + 100, 'image_generation_settings_json' => ['animation_last_error' => 'New failure']])->save();
        $this->assertSame('New failure', $scene->fresh()->image_generation_settings_json['animation_last_error']);
        $scene->forceFill(['image_generation_settings_json' => ['animation_last_error' => 'Old', 'animation_in_progress' => true]])->save();
        $scene->forceFill(['visual_asset_id' => $image->id])->save();
        $this->assertSame('Old', $scene->fresh()->image_generation_settings_json['animation_last_error']);
    }

    public function test_a_clip_failed_before_it_started_frees_its_scene_but_a_rendering_one_stays(): void
    {
        // 2026-12-21: scene 1782's job was failed before it ran (its operation was fenced) and the scene sat "animating".
        [$scene] = $this->scene(['animation_in_progress' => true]);
        (new AnimateSceneJob($scene->id, $scene->project_id, 'happywan', 5, 'push in'))->failed(new \RuntimeException('API operation op_1 is needs_attention; this job is not retried.'));
        $s = $scene->fresh()->image_generation_settings_json;
        $this->assertFalse($s['animation_in_progress']);
        $this->assertStringContainsString('did not start', $s['animation_last_error']);

        [$rendering] = $this->scene(['animation_in_progress' => true, 'animation_prediction_id' => 'pred-live']);
        (new AnimateSceneJob($rendering->id, $rendering->project_id, 'happywan', 5, 'push in'))->failed(new \RuntimeException('worker killed'));
        $this->assertTrue($rendering->fresh()->image_generation_settings_json['animation_in_progress'], 'the reaper re-attaches a live prediction');
    }

    private function credits(int $ws): int
    {
        return (int) DB::table('workspaces')->where('id', $ws)->value('credits_topup');
    }

    private function adapter(?\Closure $animate = null, ?\Closure $poll = null): object
    {
        $a = new class($animate, $poll) implements I2VAdapter {
            public array $cancelled = [];
            public function __construct(private ?\Closure $animate, private ?\Closure $poll) {}
            public function animate(string $imageUrl, string $prompt, string $tier = 'quick', int $durationSeconds = 6, array $options = []): array
            {
                return ($this->animate)($options);
            }
            public function providerKey(): string { return 'fake'; }
            public function pollExisting(string $predictionId): ?string { return ($this->poll)($predictionId); }
            public function cancel(string $predictionId): void { $this->cancelled[] = $predictionId; }
        };
        $this->app->instance(I2VAdapter::class, $a);

        return $a;
    }

    public function test_a_slow_clip_keeps_its_prediction_and_charge_instead_of_failing(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        [$scene, $ws] = $this->scene();
        $this->adapter(function (array $o) {
            ($o['on_prediction_created'])('pred-slow');
            throw new PredictionStillRunning('pred-slow', 'bytedance/seedance-1-pro');
        });

        app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'seedance_lite', 5, 'push in'), 'handle']);

        $s = $scene->fresh()->image_generation_settings_json;
        $this->assertTrue($s['animation_in_progress'], 'still running, so still in progress');
        $this->assertTrue($s['animation_still_rendering']);
        $this->assertSame('pred-slow', $s['animation_prediction_id'], 'kept for the reaper to collect');
        $this->assertNull($s['animation_last_error']);
        $this->assertSame(1000 - 30, $this->credits($ws), 'charged once, not refunded');
    }

    public function test_a_resumed_clip_that_fails_is_refunded_exactly_once(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        [$scene, $ws] = $this->scene(['animation_in_progress' => true, 'animation_prediction_id' => 'pred-1', 'animation_cost' => 30,
            'animation_tier' => 'seedance_lite', 'animation_still_rendering' => true, 'animation_prediction_started_at' => now()->subMinutes(40)->toIso8601String()]);
        DB::table('workspaces')->where('id', $ws)->update(['credits_topup' => 970]);
        $this->adapter(null, fn () => throw new RuntimeException('Replicate i2v failed: Prediction interrupted'));

        foreach ([1, 2] as $attempt) {
            try {
                app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'seedance_lite', 5, null, 'pred-1'), 'handle']);
                $this->fail('a failed resume must surface');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('interrupted', $e->getMessage());
            }
        }

        $s = $scene->fresh()->image_generation_settings_json;
        $this->assertSame(1000, $this->credits($ws), 'the original charge comes back once, not twice');
        $this->assertFalse($s['animation_in_progress']);
        $this->assertNull($s['animation_prediction_id'], 'nothing left for the reaper to resume');
    }

    public function test_a_clip_past_the_ceiling_is_cancelled_and_refunded(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        [$scene, $ws] = $this->scene(['animation_in_progress' => true, 'animation_prediction_id' => 'pred-old', 'animation_cost' => 30,
            'animation_tier' => 'seedance_lite', 'animation_prediction_started_at' => now()->subHours(4)->toIso8601String()]);
        DB::table('workspaces')->where('id', $ws)->update(['credits_topup' => 970]);
        $fake = $this->adapter(null, fn () => $this->fail('past the ceiling it must not wait again'));

        try {
            app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'seedance_lite', 5, null, 'pred-old'), 'handle']);
        } catch (RuntimeException) {
        }

        $this->assertSame(['pred-old'], $fake->cancelled);
        $this->assertSame(1000, $this->credits($ws));
    }

    public function test_a_resumed_clip_that_lands_finishes_without_a_second_charge(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        [$scene, $ws] = $this->scene(['animation_in_progress' => true, 'animation_prediction_id' => 'pred-ok', 'animation_cost' => 30,
            'animation_tier' => 'seedance_lite', 'animation_prediction_started_at' => now()->subMinutes(80)->toIso8601String()]);
        $this->adapter(null, fn () => 'https://replicate.test/clip.mp4');
        Http::fake(['replicate.test/*' => Http::response('mp4-bytes')]);
        $storage = \Mockery::mock(\App\Services\Media\StorageService::class);
        $storage->shouldReceive('put')->andReturn('b2://clip.mp4');
        $storage->shouldReceive('extractPath')->andReturn(null);
        $this->app->instance(\App\Services\Media\StorageService::class, $storage);

        app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'seedance_lite', 5, null, 'pred-ok'), 'handle']);

        $s = $scene->fresh()->image_generation_settings_json;
        $this->assertFalse($s['animation_in_progress']);
        $this->assertNull($s['animation_prediction_id']);
        $this->assertSame(1000, $this->credits($ws), 'a resume never charges');
        $this->assertSame('video', Asset::query()->find($scene->fresh()->visual_asset_id)->asset_type);
    }

    /** A clip with sound that lands before its scene's voice keeps the line: the clip goes under it, never instead of it. */
    public function test_a_clip_with_sound_landing_before_the_voice_keeps_the_line(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\TranscribeAssetJob::class, \App\Jobs\LipSyncSceneJob::class]);
        Schema::table('scenes', function (Blueprint $t) { $t->text('script_text')->nullable(); $t->text('voice_settings_json')->nullable(); $t->float('duration_seconds')->nullable(); });
        $this->adapter(null, fn () => 'https://replicate.test/clip.mp4');
        Http::fake(['replicate.test/*' => Http::response('mp4-bytes')]);
        $storage = \Mockery::mock(\App\Services\Media\StorageService::class);
        $storage->shouldReceive('put')->andReturn('b2://clip.mp4');
        $storage->shouldReceive('extractPath')->andReturn(null);
        $this->app->instance(\App\Services\Media\StorageService::class, $storage);
        foreach (['Who gave you this number?' => 'under', '' => 'only'] as $line => $expected) {
            [$scene] = $this->scene(['animation_in_progress' => true, 'animation_prediction_id' => 'pred-ok', 'animation_cost' => 51,
                'animation_tier' => 'happywan', 'animation_with_sound' => true, 'animation_prediction_started_at' => now()->subMinute()->toIso8601String()]);
            $scene->forceFill(['script_text' => $line, 'voice_settings_json' => ['voice_id' => 'Kore'], 'duration_seconds' => 6])->save();

            app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'happywan', 5, null, 'pred-ok'), 'handle']);

            $this->assertSame($expected, $scene->fresh()->voice_settings_json['clip_sound'], $line === '' ? 'a silent shot plays its clip' : 'the line, not yet voiced, still plays');
        }
    }

    /**
     * A spoken line on HappyWan is said by the clip itself (owner, 2026-12-19): in our voice, sent as its audio reference;
     * in the model's own when the shot asks; voiced first when it has no voice yet. The clip's sound is the scene's sound
     * and it is never lip-synced.
     */
    public function test_a_spoken_line_on_happywan_is_said_by_the_clip_in_our_voice_without_lip_sync(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\TranscribeAssetJob::class, \App\Jobs\LipSyncSceneJob::class, \App\Jobs\GenerateTTSJob::class]);
        Schema::table('scenes', function (Blueprint $t) { $t->text('script_text')->nullable(); $t->text('voice_settings_json')->nullable(); $t->float('duration_seconds')->nullable(); });
        $calls = [];
        $this->app->instance(I2VAdapter::class, new class($calls) implements I2VAdapter {
            public function __construct(public array &$calls) {}
            public function animate(string $imageUrl, string $prompt, string $tier = 'quick', int $durationSeconds = 6, array $options = []): array
            {
                $this->calls[] = ['prompt' => $prompt, 'options' => $options];
                return ['provider_key' => 'openrouter:video', 'model_slug' => 'alibaba/happywan', 'video_url' => 'https://openrouter.test/clip.mp4', 'duration_seconds' => 6, 'width' => null, 'height' => null];
            }
            public function providerKey(): string { return 'fake'; }
            public function pollExisting(string $predictionId): ?string { return null; }
        });
        Http::fake(['openrouter.test/*' => Http::response('mp4-bytes')]);
        $storage = \Mockery::mock(\App\Services\Media\StorageService::class);
        $storage->shouldReceive('put')->andReturn('b2://clip.mp4');
        $storage->shouldReceive('extractPath')->andReturn(null);
        $this->app->instance(\App\Services\Media\StorageService::class, $storage);
        $line = 'Who gave you this number?';
        $make = function (array $voice) use ($line) {
            [$scene, $ws] = $this->scene();
            $scene->forceFill(['script_text' => $line, 'voice_settings_json' => $voice + ['voice_id' => 'Kore', 'delivery' => 'spoken'], 'duration_seconds' => 4])->save();
            app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'happywan', 6, 'she leans in', quality: '480p', prechecked: true), 'handle']);

            return [$scene->fresh(), $ws];
        };

        // Our voice: the line as voiced is the clip's audio reference.
        $voiceAsset = Asset::query()->create(['asset_type' => 'audio', 'title' => 'line', 'storage_url' => 'https://cdn.test/line.mp3', 'mime_type' => 'audio/mpeg', 'duration_seconds' => 2]);
        [$scene, $ws] = $make(['audio_asset_id' => $voiceAsset->id]);
        $sent = $calls[0];
        $this->assertSame('https://cdn.test/line.mp3', $sent['options']['reference_audio_url']);
        $this->assertTrue($sent['options']['with_sound'], 'a clip that speaks is made with sound');
        $this->assertStringContainsString('word for word: "'.$line.'"', $sent['prompt']);
        $this->assertStringContainsString('in the voice of the reference audio', $sent['prompt']);
        $this->assertStringStartsWith('she leans in', $sent['prompt']);
        $this->assertSame('only', $scene->voice_settings_json['clip_sound'], "the clip's sound is the scene's sound");
        $this->assertEqualsWithDelta(6.0, (float) $scene->duration_seconds, 0.01, 'the scene runs as long as the clip');
        $this->assertContains('speaks_line', Asset::query()->find($scene->visual_asset_id)->tags);
        $this->assertSame('ours', $scene->image_generation_settings_json['spoken_by_clip']);
        $this->assertNull(\App\Jobs\LipSyncSceneJob::pending($scene), 'never lip-synced');
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\LipSyncSceneJob::class);
        \Illuminate\Support\Facades\Bus::assertNotDispatchedSync(\App\Jobs\GenerateTTSJob::class);
        $this->assertSame(1000 - 27, $this->credits($ws), '6 s of HappyWan 480p at cost; no lip-sync charge');

        // The model's voice: the line in the prompt, no audio reference.
        [$scene] = $make(['spoken_voice' => 'model']);
        $this->assertArrayNotHasKey('reference_audio_url', $calls[1]['options']);
        $this->assertStringContainsString('word for word: "'.$line.'"', $calls[1]['prompt']);
        $this->assertStringNotContainsString('reference audio', $calls[1]['prompt']);
        $this->assertSame('model', $scene->image_generation_settings_json['spoken_by_clip']);

        // Not voiced yet: voiced first (here the voice fails to come, so the model's voice says it rather than no clip).
        [$scene] = $make([]);
        \Illuminate\Support\Facades\Bus::assertDispatchedSync(\App\Jobs\GenerateTTSJob::class, fn ($j) => $j->sceneIds === [$scene->id] && ! $j->shouldFinalizeProject);
        $this->assertArrayNotHasKey('reference_audio_url', $calls[2]['options']);
        $this->assertSame('only', $scene->voice_settings_json['clip_sound']);
    }

    public function test_a_happywan_segment_says_the_whole_voiceover_from_character_sheets(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\TranscribeAssetJob::class, \App\Jobs\LipSyncSceneJob::class, \App\Jobs\GenerateTTSJob::class]);
        Schema::table('scenes', function (Blueprint $t) { $t->text('script_text')->nullable(); $t->text('voice_settings_json')->nullable(); $t->float('duration_seconds')->nullable(); });
        $calls = [];
        $this->app->instance(I2VAdapter::class, new class($calls) implements I2VAdapter {
            public function __construct(public array &$calls) {}
            public function animate(string $imageUrl, string $prompt, string $tier = 'quick', int $durationSeconds = 6, array $options = []): array
            {
                $this->calls[] = ['image' => $imageUrl, 'prompt' => $prompt, 'seconds' => $durationSeconds, 'options' => $options];
                return ['provider_key' => 'openrouter:video', 'model_slug' => 'alibaba/happywan', 'video_url' => 'https://openrouter.test/clip.mp4', 'duration_seconds' => 15, 'width' => null, 'height' => null];
            }
            public function providerKey(): string { return 'fake'; }
            public function pollExisting(string $predictionId): ?string { return null; }
        });
        Http::fake(['openrouter.test/*' => Http::response('mp4-bytes')]);
        $storage = \Mockery::mock(\App\Services\Media\StorageService::class);
        $storage->shouldReceive('put')->andReturn('b2://clip.mp4');
        $storage->shouldReceive('extractPath')->andReturn(null);
        $this->app->instance(\App\Services\Media\StorageService::class, $storage);
        [$scene, $ws] = $this->scene();
        $track = Asset::query()->create(['asset_type' => 'audio', 'title' => 'dialogue', 'storage_url' => 'https://cdn.test/dialogue.mp3', 'mime_type' => 'audio/mpeg', 'duration_seconds' => 14]);
        $edmond = Asset::query()->create(['asset_type' => 'image', 'title' => 'Edmond sheet', 'storage_url' => 'https://cdn.test/edmond.png', 'mime_type' => 'image/png']);
        $morrel = Asset::query()->create(['asset_type' => 'image', 'title' => 'Morrel sheet', 'storage_url' => 'https://cdn.test/morrel.png', 'mime_type' => 'image/png']);
        $scene->forceFill(['script_text' => 'What has happened? A great misfortune.', 'voice_settings_json' => ['audio_asset_id' => $track->id, 'custom_audio' => true], 'duration_seconds' => 14])->save();

        app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'happywan', 15, 'Shot 1, 0.0-6.0 s: Morrel asks. Hard cut at 6.0 s. Shot 2: Edmond answers.', quality: '480p',
            prechecked: true, imageMode: 'reference', referenceAssetIds: [$edmond->id, $morrel->id], speakAudioAssetId: $track->id), 'handle']);

        $sent = $calls[0];
        $this->assertSame('', $sent['image'], 'no still: made from the sheets');
        $this->assertSame(['https://cdn.test/edmond.png', 'https://cdn.test/morrel.png'], $sent['options']['reference_image_urls']);
        $this->assertSame('https://cdn.test/dialogue.mp3', $sent['options']['reference_audio_url'], 'the whole track is the voice reference');
        $this->assertTrue($sent['options']['with_sound']);
        $this->assertStringStartsWith('Shot 1, 0.0-6.0 s', $sent['prompt'], 'the cuts and who says what stay as written');
        $this->assertStringContainsString('The dialogue is the reference audio', $sent['prompt']);
        $this->assertStringNotContainsString('says this line on screen', $sent['prompt'], 'not the one-line prompt');
        $scene = $scene->fresh();
        $this->assertSame('only', $scene->voice_settings_json['clip_sound'], 'the clip says it: our track stays silent under it, never twice');
        $this->assertEqualsWithDelta(15.0, (float) $scene->duration_seconds, 0.01);
        $this->assertContains('speaks_line', Asset::query()->find($scene->visual_asset_id)->tags, 'never lip-synced again');
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\LipSyncSceneJob::class);
    }

    public function test_an_unreachable_socket_server_cannot_fail_paid_work(): void
    {
        Broadcast::shouldReceive('queue')->andThrow(new RuntimeException('Pusher error: cURL error 7: Failed to connect to reverb'));

        \App\Events\GenerationProgressed::dispatch(1, 'animation', 'processing');

        $this->assertTrue(true, 'the broadcast failure did not escape');
    }

    public function test_a_provider_that_cannot_fetch_our_image_gets_it_through_its_own_file_store(): void
    {
        $prod = "Replicate i2v failed: HTTPSConnectionPool(host='s3.us-east-005.backblazeb2.com', port=443): Max retries exceeded with url: /frame-cast/workspaces/75/assets/ai-images/aa.png (Caused by NewConnectionError(...))";
        $this->assertTrue(AnimateSceneJob::inputFetchFailed($prod));
        $this->assertFalse(AnimateSceneJob::inputFetchFailed('Replicate i2v failed: Prediction failed: ModelError: The input or output was flagged as sensitive. (E005)'), 'a refusal is not a fetch failure');
        Event::fake([\App\Events\GenerationProgressed::class]);
        [$scene, $ws] = $this->scene();
        $urls = [];
        $this->adapter(function (array $o) use (&$urls) { throw new PredictionStillRunning('p', 'm'); });
        $fake = new class($urls) implements I2VAdapter {
            public function __construct(private array &$urls) {}
            public function animate(string $imageUrl, string $prompt, string $tier = 'quick', int $durationSeconds = 6, array $options = []): array {
                $this->urls[] = $imageUrl;
                if (count($this->urls) === 1) throw new RuntimeException("Replicate i2v failed: HTTPSConnectionPool(host='s3.us-east-005.backblazeb2.com', port=443): Max retries exceeded (Caused by NewConnectionError)");
                ($options['on_prediction_created'])('p2'); throw new PredictionStillRunning('p2', 'm');
            }
            public function providerKey(): string { return 'fake'; }
            public function pollExisting(string $predictionId): ?string { return null; }
        };
        $this->app->instance(I2VAdapter::class, $fake);
        $storage = \Mockery::mock(\App\Services\Media\StorageService::class);
        $storage->shouldReceive('extractPath')->andReturn(null);
        $storage->shouldReceive('get')->andReturn('png-bytes');
        $this->app->instance(\App\Services\Media\StorageService::class, $storage);
        Http::fake(['api.replicate.com/v1/files' => Http::response(['urls' => ['get' => 'https://api.replicate.com/v1/files/abc']])]);
        app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'seedance_lite', 5, 'push'), 'handle']);
        $this->assertSame(['https://cdn.test/still.png', 'https://api.replicate.com/v1/files/abc'], $urls, 'the second start uses the provider\'s own copy');
        $this->assertSame(1000 - 30, $this->credits($ws), 'still charged once');
    }
}
