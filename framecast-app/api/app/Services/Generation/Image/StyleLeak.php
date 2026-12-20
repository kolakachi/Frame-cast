<?php

namespace App\Services\Generation\Image;

use App\Models\Asset;
use App\Models\Character;
use App\Models\Project;
use App\Models\Scene;
use App\Services\Generation\ClipPrecheck;
use App\Services\Media\StorageService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A character's reference picture pulls every picture and clip of them toward its own look: a 3D-render reference in a
 * realistic film gives 3D people (2026-12-20, Monte Cristo: Danglars and Morrel came out cartoon in a photoreal video).
 * The look of each reference is read once by the check model and kept on the asset; a video whose style disagrees
 * with a cast member's reference gets a warning naming who and what to do.
 */
class StyleLeak
{
    /** Styles meant to look like a camera filmed them. */
    public const REAL = ['photorealistic', 'realistic', 'cinematic', 'documentary', 'dark', 'film_noir', 'vintage', 'neon', 'cyberpunk_80s'];

    /** Styles meant to look drawn, painted or rendered. */
    public const DRAWN = ['anime', 'anime_80s', 'anime_90s', 'comic', 'line_drawing', 'watercolor', 'paper_cutout', 'cartoon', '3d_animated', 'dark_fantasy', 'fantasy_retro'];

    /** Looks the check model may answer; photo is the only real one. */
    public const LOOKS = ['photo', '3d_render', 'cartoon', 'anime', 'painting', 'drawing'];

    /** At most this many references are read per call, so a read never waits on a whole cast at once. */
    private const READS_PER_CALL = 4;

    /**
     * @return list<array{code:string, character_id:int, character:string, reference_asset_id:int, reference_look:string, video_style:string, message:string}>
     */
    public static function warnings(Project $project): array
    {
        $style = self::styleOf($project);
        $real = in_array($style, self::REAL, true);
        if (! $real && ! in_array($style, self::DRAWN, true)) return [];

        $ids = Scene::query()->where('project_id', $project->getKey())->get(['character_id', 'character_ids'])
            ->flatMap(fn (Scene $s) => array_merge($s->character_id ? [$s->character_id] : [], (array) ($s->character_ids ?? [])))
            ->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) return [];

        $out = [];
        $reads = 0;
        foreach (Character::query()->whereIn('id', $ids)->where('workspace_id', $project->workspace_id)->get() as $character) {
            $asset = $character->reference_asset_id ? Asset::query()->find($character->reference_asset_id) : null;
            if (! $asset) continue;
            $look = data_get($asset->metadata_json, 'look');
            if (! is_string($look) && $reads < self::READS_PER_CALL) {
                $reads++;
                $look = self::lookOf($asset);
            }
            if (! is_string($look) || ! in_array($look, self::LOOKS, true)) continue;
            $photo = $look === 'photo';
            if ($photo === $real) continue;
            $name = (string) $character->name;
            $lookWords = str_replace('_', ' ', $look);
            $out[] = [
                'code' => 'reference_style_mismatch',
                'character_id' => (int) $character->getKey(),
                'character' => $name,
                'reference_asset_id' => (int) $asset->getKey(),
                'reference_look' => $look,
                'video_style' => $style,
                'message' => $real
                    ? "{$name}'s reference picture is a {$lookWords}, but this video's style is {$style}: new pictures and clips of {$name} will drift toward a {$lookWords}. Give {$name} a photo-real reference first (create_character_image with a realistic style, then update_character)."
                    : "{$name}'s reference picture is a photo, but this video's style is {$style}: new pictures and clips of {$name} may look like a real person pasted in. Give {$name} a reference in the video's style first (create_character_image, then update_character).",
            ];
        }

        return $out;
    }

    /** The video's style: what most scenes were drawn in, else the project's default. */
    public static function styleOf(Project $project): string
    {
        $counts = Scene::query()->where('project_id', $project->getKey())->whereNotNull('visual_style')
            ->pluck('visual_style')->map(fn ($s) => (string) $s)->filter()->countBy()->sortDesc();

        return (string) ($counts->keys()->first() ?? $project->default_visual_style ?? '');
    }

    /** The reference's look, read once and kept on the asset; null when it could not be read. */
    public static function lookOf(Asset $asset): ?string
    {
        $cached = data_get($asset->metadata_json, 'look');
        if (is_string($cached)) return $cached;
        $key = (string) config('services.anthropic.key');
        if ($key === '' || $asset->asset_type !== 'image') return null;

        $storage = app(StorageService::class);
        $url = (string) $asset->storage_url;
        $bytes = $storage->extractPath($url) !== null ? $storage->get($url) : ClipPrecheck::bytesOf($url);
        $jpeg = $bytes ? ClipPrecheck::jpeg($bytes) : null;
        if (! $jpeg) return null;

        try {
            $r = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->acceptJson()->timeout(45)
                ->post('https://api.anthropic.com/v1/messages', ['model' => (string) config('create.check_model', 'claude-haiku-4-5-20251001'), 'max_tokens' => 60,
                    'messages' => [['role' => 'user', 'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode($jpeg)]],
                        ['type' => 'text', 'text' => 'How was this picture made? Answer JSON only: {"look": one of "photo" (a photograph or a photoreal film still), "3d_render" (CGI, game or animated-film 3D), "cartoon", "anime", "painting", "drawing"}.'],
                    ]]]]);
            if (! $r->successful()) {
                Log::warning('style leak: the look check failed', ['asset_id' => $asset->getKey(), 'status' => $r->status()]);

                return null;
            }
            $look = self::parse(collect($r->json('content', []))->where('type', 'text')->pluck('text')->implode(''));
        } catch (\Throwable $e) {
            Log::warning('style leak: the look check could not run', ['asset_id' => $asset->getKey(), 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if ($look !== null) {
            $asset->forceFill(['metadata_json' => array_merge((array) $asset->metadata_json, ['look' => $look])])->save();
        }

        return $look;
    }

    public static function parse(string $text): ?string
    {
        $a = strpos($text, '{');
        $b = strrpos($text, '}');
        $json = $a !== false && $b !== false ? json_decode(substr($text, $a, $b - $a + 1), true) : null;
        $look = is_array($json) ? ($json['look'] ?? null) : null;

        return is_string($look) && in_array($look, self::LOOKS, true) ? $look : null;
    }
}
