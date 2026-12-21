<?php

namespace Tests\Unit;

use App\Services\AnimatedShotPlan;
use App\Services\CreditService;
use App\Services\ScenePacing;
use App\Services\Generation\Video\ReplicateI2VAdapter;
use Tests\TestCase;

class AnimatedShotPlanTest extends TestCase
{
    public function test_both_paces_match_model_requests_and_credit_estimates_for_every_tier(): void
    {
        $method = new \ReflectionMethod(ReplicateI2VAdapter::class, 'buildRequestForTier');
        foreach (['quick', 'balanced', 'premium', 'seedance_lite', 'seedance_pro', 'seedance_25', 'veo_fast'] as $tier) {
            foreach (['short', 'long'] as $pacing) {
                $seconds = AnimatedShotPlan::requestSeconds($pacing);
                $clip = AnimatedShotPlan::clipSeconds($tier, $pacing);
                [, , $input] = $method->invoke(new ReplicateI2VAdapter(), $tier, 'https://example.test/image.png', 'Move', $seconds, []);
                $this->assertSame($clip, $input['duration'], "$tier/$pacing clip length");
                $quote = (new CreditService())->estimateProject('prompt', 'A demo', 'ai_video', durationSeconds: 60, animateTier: $tier, animationPacing: $pacing);
                $target = ScenePacing::targetScenes(60, 'ai_video', true, $clip);
                $this->assertSame(max(2, (int) round($target * 0.8)), $quote['scenes_min']);
                $this->assertSame(min(ScenePacing::PARSER_HARD_LIMIT, (int) round($target * 1.2)), $quote['scenes_max']);
                $imageCost = app(\App\Services\Generation\Image\ImageAdapterFactory::class)->costFor(null);
                $this->assertSame($imageCost + CreditService::animationCost($tier, CreditService::videoQuality($tier, null), $seconds), $quote['breakdown']['visual_per_scene']);
                $this->assertSame($clip, $quote['animation_clip_seconds']);
                $this->assertStringContainsString("about $clip seconds", ScenePacing::guidance(60, 'ai_video', true, $clip));
            }
        }
    }

    public function test_automatic_generation_dispatches_the_saved_pacing_without_charging_here(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $method = new \ReflectionMethod(\App\Jobs\GenerateProjectAIImagesJob::class, 'chainAnimationIfConfigured');
        foreach (['short' => 5, 'long' => 10] as $pacing => $expected) {
            $project = new \App\Models\Project(['visual_generation_mode' => 'ai_video',
                'visual_brief' => ['animate_tier' => 'veo_fast', 'animation_pacing' => $pacing]]);
            $project->id = 42;
            $scene = \Mockery::mock(\App\Models\Scene::class)->makePartial();
            $scene->id = $expected;
            $scene->visual_asset_id = 99;
            $scene->shouldReceive('fresh')->once()->andReturnSelf();
            $scene->shouldReceive('save')->once()->andReturn(true);
            $method->invoke(new \App\Jobs\GenerateProjectAIImagesJob(42), $project, $scene);
            \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class,
                fn ($job) => $job->sceneId === $expected && $job->durationSeconds === $expected
                    && $job->sourceAssetId === 99 && $job->tier === 'veo_fast');
        }
    }

    /** A shot list's scene (PlannedScenes) animates for its own length and motion, at the chosen resolution. */
    public function test_a_planned_scene_animates_for_its_own_length_and_motion(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $method = new \ReflectionMethod(\App\Jobs\GenerateProjectAIImagesJob::class, 'chainAnimationIfConfigured');
        $project = new \App\Models\Project(['visual_generation_mode' => 'ai_video',
            'visual_brief' => ['animate_tier' => 'happywan', 'animate_quality' => '480p', 'animation_pacing' => 'short']]);
        $project->id = 42;
        $scene = \Mockery::mock(\App\Models\Scene::class)->makePartial();
        $scene->id = 7;
        $scene->visual_asset_id = 99;
        $scene->image_generation_settings_json = ['planned_duration' => 4, 'planned_motion' => 'slow push in', 'source' => 'project_ai_broll'];
        $scene->shouldReceive('fresh')->once()->andReturnSelf();
        $scene->shouldReceive('save')->once()->andReturn(true);
        $method->invoke(new \App\Jobs\GenerateProjectAIImagesJob(42), $project, $scene);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class,
            fn ($job) => $job->durationSeconds === 4 && $job->motionPrompt === 'slow push in' && $job->tier === 'happywan' && $job->quality === '480p');
    }

    /** A four-shot prompt is never drawn as a still (it comes out a storyboard grid the clip opens on): made from words. */
    public function test_a_several_shot_scene_animates_from_words_without_a_still(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $method = new \ReflectionMethod(\App\Jobs\GenerateProjectAIImagesJob::class, 'animateWithoutStill');
        $four = "Vertical 9:16 night scene, four shots with hard cuts.\nShot 1 (0-2s): wide, the car upside down.\nShot 2 (2-4s): close-up, the woman.\nShot 3 (4-5s): boots.\nShot 4 (5-8s): he lifts her out.";
        $make = function (string $tier, string $visual) {
            $project = new \App\Models\Project(['visual_generation_mode' => 'ai_video', 'visual_brief' => ['animate_tier' => $tier, 'animate_quality' => '480p']]);
            $project->id = 42;
            $scene = \Mockery::mock(\App\Models\Scene::class)->makePartial();
            $scene->id = 7;
            $scene->visual_prompt = $visual;
            $scene->image_generation_settings_json = ['planned_duration' => 8, 'planned_motion' => 'Rain throughout.'];
            $scene->shouldReceive('save')->andReturn(true);

            return [$project, $scene];
        };
        [$project, $scene] = $make('happywan', $four);
        $this->assertTrue($method->invoke(new \App\Jobs\GenerateProjectAIImagesJob(42), $project, $scene));
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\AnimateSceneJob::class, fn ($job) => $job->sceneId === 7 && $job->imageMode === 'none'
            && $job->sourceAssetId === null && $job->durationSeconds === 8 && str_starts_with((string) $job->motionPrompt, 'Vertical 9:16') && str_ends_with((string) $job->motionPrompt, 'Rain throughout.'));
        $this->assertSame('multi_shot', $scene->image_generation_settings_json['still_skipped']);

        // One shot keeps its still; so does a model that needs a start frame.
        [$project, $scene] = $make('happywan', 'One single medium shot of a man lifting a woman from a wreck, rain.');
        $this->assertFalse($method->invoke(new \App\Jobs\GenerateProjectAIImagesJob(42), $project, $scene));
        [$project, $scene] = $make('quick', $four);
        $this->assertFalse($method->invoke(new \App\Jobs\GenerateProjectAIImagesJob(42), $project, $scene));
        $this->assertTrue(\App\Services\Generation\Video\MultiShot::is('0.0-4.5 s he asks; 4.5-8.0 s she answers'));
        $this->assertFalse(\App\Services\Generation\Video\MultiShot::is('A 3-4 second slow push in on her face.'));
    }

    public function test_unselected_or_legacy_pacing_keeps_short_animation_requests(): void
    {
        $this->assertSame(5, AnimatedShotPlan::requestSeconds(null));
        $this->assertSame(5, AnimatedShotPlan::requestSeconds('short'));
        $this->assertSame(10, AnimatedShotPlan::requestSeconds('long'));
    }
}
