<?php

namespace Tests\Unit;

use App\Models\Project;
use App\Models\Scene;
use App\Services\Generation\Image\ScenePrompt;
use Tests\TestCase;

/**
 * What a render adds around a scene's prompt is not saved as the scene's prompt (2026-12-20, Monte Cristo: a 3D-era
 * "Lead character ... blue eyes" card and old cast descriptions came back in every regenerated still after the
 * characters had changed, and a two-shot's sheet block grew on each render).
 */
class ScenePromptTest extends TestCase
{
    private function scene(array $brief = [], array $attrs = []): Scene
    {
        $scene = new Scene($attrs);
        $scene->setRelation('project', new Project(['visual_brief' => $brief]));

        return $scene;
    }

    public function test_the_style_card_and_frame_a_render_added_are_not_the_scenes(): void
    {
        $card = '3D animated style. Lead character: young man, approximately 19 years old, with expressive blue eyes.';
        $scene = $this->scene(['consistency_card' => $card, 'palette' => 'deep blues']);
        $saved = "Medium close-up, Edmond at the ship's rail, cap pressed to his chest. {$card} Palette: deep blues. Widescreen 16:9 composition, no text overlays.";

        $this->assertSame("Medium close-up, Edmond at the ship's rail, cap pressed to his chest.", ScenePrompt::own($scene, $saved));
    }

    public function test_a_cast_sheet_block_is_dropped_however_often_it_was_appended(): void
    {
        $block = ' This scene features multiple named characters; each must look EXACTLY as described, no variation in face, outfit or hair: Edmond: old description.';
        $saved = 'Two-shot at the bow, Morrel frame-left, Edmond frame-right.'.$block.$block;

        $this->assertSame('Two-shot at the bow, Morrel frame-left, Edmond frame-right.', ScenePrompt::own($this->scene(), $saved));
    }

    public function test_a_prompt_with_nothing_added_is_kept_as_written(): void
    {
        $mine = 'Low angle: the Pharaon enters Marseille harbour at dusk, gulls over the forts.';

        $this->assertSame($mine, ScenePrompt::own($this->scene(['consistency_card' => 'Cinematic still.']), $mine));
    }

    public function test_a_scene_with_its_own_cast_does_not_take_the_style_cards_people(): void
    {
        $this->assertTrue(ScenePrompt::hasCast($this->scene([], ['character_ids' => [3, 4]])));
        $this->assertFalse(ScenePrompt::hasCast($this->scene()));
    }

    public function test_a_card_from_another_look_loses_that_sentence_and_extras_are_their_own_people(): void
    {
        $card = '3D animated style. Lead character: young man with expressive blue eyes. Soft front light, muted blues and greys.';
        $scene = $this->scene(['consistency_card' => $card], ['visual_style' => 'cinematic']);
        $this->assertSame('Lead character: young man with expressive blue eyes. Soft front light, muted blues and greys.', ScenePrompt::card($scene), 'a 3D sentence has no place in a realistic film');
        $this->assertSame($card, ScenePrompt::card($this->scene(['consistency_card' => $card], ['visual_style' => '3d_animated'])));

        // The boatman in Morrel's shot is someone else, and the added sentence is never saved as the scene's own.
        $cast = $this->scene([], ['character_ids' => [169, 168]]);
        $this->assertSame(' '.ScenePrompt::EXTRAS_WITH_CAST, ScenePrompt::extras($cast));
        $this->assertSame('Morrel waves to a boatman in a skiff.', ScenePrompt::own($cast, 'Morrel waves to a boatman in a skiff. '.ScenePrompt::EXTRAS_WITH_CAST));
        $this->assertSame('', ScenePrompt::extras($this->scene()), 'a video without named characters adds nothing');
    }
}
