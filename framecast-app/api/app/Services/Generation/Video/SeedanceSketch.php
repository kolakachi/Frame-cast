<?php

namespace App\Services\Generation\Video;

use App\Models\Asset;
use App\Models\Character;
use App\Models\Scene;
use App\Services\Generation\Image\CharacterImageAdapter;
use App\Services\Media\StorageService;
use App\Services\Ugc\CharacterSketch;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Classic's Seedance 2.5 clips of a character go as pencil drawings (owner, 2026-12-15). Seedance declines a still it
 * reads as a real person (project 360: six attempts on Ebuka's shots, all declined) but renders a drawing as one, as UGC
 * has done since 2026-10-18 (CharacterSketch). So a scene with a character starts from no frame: a pencil copy of its
 * still carries the framing and the faces, the character's own pencil sheet (when they have a photo) carries identity,
 * and the prompt asks for photorealistic live action. Through OpenRouter, the route the UGC sheets were proven on.
 * The drawings are our cost (about $0.04-0.17 a scene, $0.30 once per character photo), never the user's.
 */
class SeedanceSketch
{
    public const SCENE_PROMPT = 'A hand-drawn realistic graphite pencil sketch of this exact picture, grayscale only, fine cross-hatching and soft shading on white sketch paper, visible pencil strokes, clearly a drawing. Keep everything where it is: the same framing, camera angle and crop, the same people with the same faces, hair, build, poses and expressions, the same clothes, hands, props and setting. No colour, no text, no labels.';

    /** At most this many character sheets ride with the scene sketch (Seedance takes up to 9 references). */
    public const MAX_SHEETS = 3;

    public function __construct(private readonly StorageService $storage)
    {
    }

    /** A Seedance 2.5 clip of a scene with a character, started from its still, while the route is on. */
    public static function applies(Scene $scene, string $tier, string $mode): bool
    {
        return $tier === 'seedance_25' && $mode === 'start' && (bool) config('services.classic.seedance_sketch', true)
            && app(OpenRouterVideoAdapter::class)->configured() && self::characterIds($scene) !== [];
    }

    /** @return list<int> */
    public static function characterIds(Scene $scene): array
    {
        $ids = array_merge([(int) $scene->character_id], array_map('intval', (array) ($scene->character_ids ?? [])));

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * The references in order (character sheets, then the scene sketch), the names of the characters with a sheet,
     * and the scene sketch to remember on the scene. Null when the scene sketch cannot be made: the clip then goes the
     * usual way.
     *
     * @return array{refs: list<string>, names: list<string>, saved: array{from_asset_id: int, storage_url: string}}|null
     */
    public function references(Scene $scene, Asset $still, string $aspect): ?array
    {
        [$sketch, $saved] = $this->sceneSketch($scene, $still, $aspect);
        if ($sketch === null) return null;
        $sheets = []; $names = [];
        foreach (array_slice(self::characterIds($scene), 0, self::MAX_SHEETS) as $id) {
            $character = Character::query()->find($id);
            if (! $character?->reference_asset_id) continue;
            $uri = rescue(fn () => app(CharacterSketch::class)->uri($character), null, false);
            if ($uri === null) continue;
            $sheets[] = $uri;
            $names[] = (string) $character->name;
        }

        return ['refs' => [...$sheets, $sketch], 'names' => $names, 'saved' => $saved];
    }

    /** Which picture is which, that the drawings give identity and framing only, then the shot and its motion. */
    public static function prompt(array $names, string $motion, string $description): string
    {
        $cast = implode(' ', array_map(fn ($name, $k) => '[Image'.($k + 1).'] is a pencil character sheet of '.$name.'.', $names, array_keys($names)));
        $shot = '[Image'.(count($names) + 1).'] is a pencil sketch of this shot\'s opening frame: keep its framing, camera angle, people, poses, clothes, props and setting.';
        $render = 'Render it all as photorealistic live-action video in full natural colour, as if filmed on a real camera, every person a real person with the face, hair and build drawn '
            .($names !== [] ? 'in their sheet and the sketch' : 'in the sketch')
            .'. Take only identity and composition from the drawings, never the paper, the pencil lines or the grayscale. No drawings, sketches or paper anywhere in the video.';
        $description = trim(preg_replace('/\s+/', ' ', $description) ?? '');

        return trim(trim($cast.' '.$shot).' '.$render
            .($description !== '' ? "\n\nThe shot: ".mb_substr($description, 0, 1200) : '')
            .(trim($motion) !== '' ? "\n\nMotion: ".trim($motion) : ''));
    }

    /**
     * The still as a pencil drawing, made once per still: kept with the scene (internal, never an asset) and reused when
     * the same still is animated again.
     *
     * @return array{0: ?string, 1: array{from_asset_id: int, storage_url: string}|array{}}
     */
    private function sceneSketch(Scene $scene, Asset $still, string $aspect): array
    {
        $kept = (array) data_get($scene->image_generation_settings_json, 'seedance_sketch', []);
        if ((int) ($kept['from_asset_id'] ?? 0) === (int) $still->getKey() && ! empty($kept['storage_url'])) {
            $bytes = rescue(fn () => $this->storage->get((string) $kept['storage_url']), null, false);
            if (is_string($bytes) && $bytes !== '') return [self::uri($bytes), $kept];
        }
        try {
            $source = $this->storage->get((string) $still->storage_url);
            if (! is_string($source) || $source === '') return [null, []];
            $made = app(CharacterImageAdapter::class)->generate(self::SCENE_PROMPT, 'none', $aspect, [
                'reference_image_url' => 'data:'.($still->mime_type ?: CharacterSketch::mime($source)).';base64,'.base64_encode($source),
                'quality' => 'medium',
            ]);
            $png = ! empty($made['image_b64']) ? base64_decode((string) $made['image_b64'], true)
                : (! empty($made['image_url']) ? @file_get_contents((string) $made['image_url']) : false);
            if (! is_string($png) || $png === '') return [null, []];
            $url = $this->storage->put(sprintf('workspaces/%d/seedance-sketches/%d/%s.png', (int) $scene->project->workspace_id, $scene->getKey(), Str::uuid()), $png, ['ContentType' => 'image/png']);

            return [self::uri($png), ['from_asset_id' => (int) $still->getKey(), 'storage_url' => $url]];
        } catch (\Throwable $e) {
            Log::warning('seedance sketch: the scene sketch could not be made, the clip goes the usual way', ['scene_id' => $scene->getKey(), 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [null, []];
        }
    }

    private static function uri(string $bytes): string
    {
        return 'data:'.CharacterSketch::mime($bytes).';base64,'.base64_encode($bytes);
    }
}
