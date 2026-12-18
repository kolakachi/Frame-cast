<?php

namespace Tests\Feature;

use App\Jobs\AnimateSceneJob;
use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Services\CruiseControl\CruiseActionRunService;
use App\Services\Generation\ProviderFailed;
use App\Services\Generation\Video\I2VAdapter;
use App\Services\Generation\Video\PredictionStillRunning;
use App\Services\Generation\Video\ReplicateI2VAdapter;
use App\Services\Generation\Video\SeedanceSketch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{DB, Event, Http, Redis, Schema};
use Tests\TestCase;

/**
 * Classic's Seedance 2.5 clips of a character go as pencil drawings through OpenRouter (owner, 2026-12-15): project
 * 360's three shots of Ebuka were declined six times from his photoreal stills. These pin when the route is taken,
 * what Seedance is sent, and that its clips are collected and resumed at OpenRouter, never asked of Replicate.
 */
class SeedanceSketchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'services.openrouter.api_key' => 'or-test', 'services.openrouter.url' => 'https://openrouter.test/api/v1', 'services.classic.seedance_sketch' => true]);
        config(['database.default' => 'sketch_test', 'database.connections.sketch_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('sketch_test');
        Http::preventStrayRequests();
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        foreach ([
            'workspaces' => ['name', 'plan_tier', 'status'],
            'projects'   => ['workspace_id', 'channel_id', 'created_by_user_id', 'aspect_ratio', 'title', 'status'],
            'scenes'     => ['project_id', 'scene_order', 'visual_asset_id', 'visual_style', 'visual_prompt', 'character_id', 'character_ids', 'image_generation_settings_json'],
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

    private function scene(?int $characterId): Scene
    {
        $ws = DB::table('workspaces')->insertGetId(['name' => 'W', 'plan_tier' => 'starter', 'status' => 'active', 'credits_topup' => 1000]);
        $project = Project::query()->create(['workspace_id' => $ws, 'aspect_ratio' => '9:16', 'title' => 'Drama', 'status' => 'ready_for_review']);
        $still = Asset::query()->create(['workspace_id' => $ws, 'asset_type' => 'image', 'title' => 'still', 'storage_url' => 'https://cdn.test/still.png', 'mime_type' => 'image/png']);

        return Scene::query()->create(['project_id' => $project->id, 'scene_order' => 1, 'visual_asset_id' => $still->id, 'character_id' => $characterId,
            'visual_prompt' => 'Ebuka, dark brown skin, close-cropped hair, tilts a car mirror at dusk', 'image_generation_settings_json' => []]);
    }

    /** @return object{calls: array} */
    private function adapter(): object
    {
        $a = new class implements I2VAdapter {
            public array $calls = [];
            public function animate(string $imageUrl, string $prompt, string $tier = 'quick', int $durationSeconds = 6, array $options = []): array
            {
                $this->calls[] = compact('imageUrl', 'prompt', 'options');
                ($options['on_prediction_created'])('or:job-1');
                throw new PredictionStillRunning('or:job-1', 'openrouter:seedance25');
            }
            public function providerKey(): string { return 'fake'; }
            public function pollExisting(string $predictionId): ?string { return null; }
            public function cancel(string $predictionId): void {}
        };
        $this->app->instance(I2VAdapter::class, $a);

        return $a;
    }

    public function test_only_a_seedance_25_clip_of_a_character_from_its_still_takes_the_sketch_route(): void
    {
        $with = new Scene(['character_id' => 164]);
        $this->assertTrue(SeedanceSketch::applies($with, 'seedance_25', 'start'));
        $this->assertTrue(SeedanceSketch::applies(new Scene(['character_ids' => [7]]), 'seedance_25', 'start'));
        $this->assertFalse(SeedanceSketch::applies(new Scene([]), 'seedance_25', 'start'), 'no character: the still goes as it is');
        $this->assertFalse(SeedanceSketch::applies($with, 'veo_fast', 'start'), 'other models take the still');
        $this->assertFalse(SeedanceSketch::applies($with, 'seedance_25', 'reference'), "the user's own reference mode is kept");
        config(['services.classic.seedance_sketch' => false]);
        $this->assertFalse(SeedanceSketch::applies($with, 'seedance_25', 'start'), 'the switch turns it off');
    }

    public function test_the_prompt_names_each_drawing_and_asks_for_live_action(): void
    {
        $p = SeedanceSketch::prompt(['Layla'], 'slow push in', 'A woman at a café table');
        $this->assertStringContainsString('[Image1] is a pencil character sheet of Layla.', $p);
        $this->assertStringContainsString("[Image2] is a pencil sketch of this shot's opening frame", $p);
        $this->assertStringContainsString('photorealistic live-action', $p);
        $this->assertStringContainsString('No drawings, sketches or paper anywhere', $p);
        $this->assertStringContainsString('The shot: A woman at a café table', $p);
        $this->assertStringContainsString('Motion: slow push in', $p);
        $this->assertStringStartsWith('[Image1] is a pencil sketch', SeedanceSketch::prompt([], 'pan', ''), 'a character without a photo: the scene sketch alone');
    }

    public function test_a_character_clip_goes_from_the_drawings_with_no_start_frame(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        $scene = $this->scene(164);
        $sketch = \Mockery::mock(SeedanceSketch::class);
        $sketch->shouldReceive('references')->once()->andReturn(['refs' => ['data:image/png;base64,U0tFVENI'], 'names' => [], 'saved' => ['from_asset_id' => $scene->visual_asset_id, 'storage_url' => 'b2://sketch.png']]);
        $this->app->instance(SeedanceSketch::class, $sketch);
        $fake = $this->adapter();

        app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'seedance_25', 5, 'he tilts the mirror'), 'handle']);

        $call = $fake->calls[0];
        $this->assertSame('', $call['imageUrl'], 'no photoreal start frame');
        $this->assertSame(['data:image/png;base64,U0tFVENI'], $call['options']['sketch_references']);
        $this->assertStringContainsString('[Image1] is a pencil sketch', $call['prompt']);
        $this->assertStringContainsString('tilts a car mirror', $call['prompt'], "the scene's description carries the colour the drawing lacks");
        $s = $scene->fresh()->image_generation_settings_json;
        $this->assertSame('seedance_sketch', $s['animation_route']);
        $this->assertSame('b2://sketch.png', $s['seedance_sketch']['storage_url'], 'kept, so a re-animation draws nothing new');
        $this->assertSame('or:job-1', $s['animation_prediction_id'], 'kept for the reaper, who asks OpenRouter');
    }

    public function test_without_a_drawing_the_clip_goes_the_usual_way(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        $scene = $this->scene(164);
        $sketch = \Mockery::mock(SeedanceSketch::class);
        $sketch->shouldReceive('references')->once()->andReturn(null);
        $this->app->instance(SeedanceSketch::class, $sketch);
        $fake = $this->adapter();

        app()->call([new AnimateSceneJob($scene->id, $scene->project_id, 'seedance_25', 5, 'he tilts the mirror'), 'handle']);

        $this->assertNotSame('', $fake->calls[0]['imageUrl']);
        $this->assertArrayNotHasKey('sketch_references', $fake->calls[0]['options']);
    }

    public function test_the_scene_sketch_is_drawn_once_per_still_and_reused(): void
    {
        $scene = $this->scene(null);
        $still = Asset::query()->find($scene->visual_asset_id);
        $storage = \Mockery::mock(\App\Services\Media\StorageService::class);
        $storage->shouldReceive('get')->with('https://cdn.test/still.png')->once()->andReturn("\x89PNGstill");
        $storage->shouldReceive('put')->once()->andReturn('b2://sketch.png');
        $storage->shouldReceive('get')->with('b2://sketch.png')->andReturn("\x89PNGsketch");
        $this->app->instance(\App\Services\Media\StorageService::class, $storage);
        $images = \Mockery::mock(\App\Services\Generation\Image\CharacterImageAdapter::class);
        $images->shouldReceive('generate')->once()->withArgs(fn ($prompt, $style, $aspect, $o) => $prompt === SeedanceSketch::SCENE_PROMPT && $aspect === '9:16' && str_starts_with($o['reference_image_url'], 'data:image/png;base64,'))
            ->andReturn(['image_b64' => base64_encode("\x89PNGsketch")]);
        $this->app->instance(\App\Services\Generation\Image\CharacterImageAdapter::class, $images);

        $first = app(SeedanceSketch::class)->references($scene, $still, '9:16');
        $this->assertSame(['data:image/png;base64,'.base64_encode("\x89PNGsketch")], $first['refs']);
        $this->assertSame([], $first['names'], 'a character without a photo has no sheet');

        $scene->forceFill(['image_generation_settings_json' => ['seedance_sketch' => $first['saved']]])->save();
        $again = app(SeedanceSketch::class)->references($scene->fresh(), $still, '9:16');
        $this->assertSame($first['refs'], $again['refs'], 'the same still is not drawn twice');
    }

    /** HappyWan's first test (2026-12-18): a clip the video's approved credits did not cover left its scene "animating". */
    public function test_a_refused_charge_frees_the_scene_with_the_reason(): void
    {
        Event::fake([\App\Events\GenerationProgressed::class]);
        $scene = $this->scene(null);
        $scene->forceFill(['image_generation_settings_json' => ['animation_in_progress' => true, 'animation_tier' => 'happywan']])->save();

        (new AnimateSceneJob($scene->id, $scene->project_id, 'happywan', 5))->failed(new \App\Services\Developer\OperationBudgetExceeded());

        $s = $scene->fresh()->image_generation_settings_json;
        $this->assertFalse($s['animation_in_progress']);
        $this->assertStringContainsString("approved credits don't cover this clip", $s['animation_last_error']);
        $this->assertStringContainsString('not charged', $s['animation_last_error']);
    }

    public function test_the_adapter_sends_the_drawings_to_openrouter_and_collects_the_clip_there(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos' => Http::response(['id' => 'job-9']),
            'openrouter.test/api/v1/videos/job-9' => Http::response(['status' => 'completed', 'urls' => ['https://openrouter.test/signed/clip.mp4']]),
        ]);
        $created = null;
        $r = (new ReplicateI2VAdapter())->animate('', 'prompt', 'seedance_25', 5, ['sketch_references' => ['data:image/png;base64,QQ=='], 'aspect_ratio' => '9:16',
            'resolution' => '480p', 'on_prediction_created' => function (string $id) use (&$created) { $created = $id; }]);

        $this->assertSame('or:job-9', $created);
        $this->assertSame('https://openrouter.test/signed/clip.mp4', $r['video_url']);
        Http::assertSent(function (Request $req) {
            if ($req->method() !== 'POST') return false;
            $b = $req->data();
            return $b['model'] === 'bytedance/seedance-2.5' && ! isset($b['frame_images']) && count($b['input_references']) === 1 && $b['aspect_ratio'] === '9:16';
        });
        Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'replicate.com'));
    }

    public function test_a_resumed_sketch_clip_is_asked_of_openrouter_and_a_decline_says_so(): void
    {
        Http::fake([
            'openrouter.test/api/v1/videos/done' => Http::response(['status' => 'completed', 'urls' => ['https://openrouter.test/signed/a.mp4']]),
            'openrouter.test/api/v1/videos/busy' => Http::response(['status' => 'in_progress']),
            'openrouter.test/api/v1/videos/no' => Http::response(['status' => 'failed', 'error' => 'InputImageSensitiveContentDetected.PrivacyInformation']),
        ]);
        $a = new ReplicateI2VAdapter();
        $this->assertSame('https://openrouter.test/signed/a.mp4', $a->pollExisting('or:done'));
        $this->assertNull($a->pollExisting('or:busy'));
        $this->expectException(ProviderFailed::class);
        $this->expectExceptionMessage('even from a drawing');
        $a->pollExisting('or:no');
    }
}
