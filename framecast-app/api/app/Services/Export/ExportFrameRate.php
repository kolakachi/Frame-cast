<?php

namespace App\Services\Export;

use App\Models\ExportJob;
use App\Services\Media\StorageService;
use Illuminate\Support\Collection;
use Symfony\Component\Process\Process;

/**
 * The frame rate an export renders at: the one most of its video clips were made at (by screen time), else 30.
 *
 * Every export used to render at 30 fps. AI clips are mostly 24 fps, so every fourth frame was shown twice and
 * motion stuttered (2026-12-21: a customer's HappyWan episode looked choppy; 27% of its frames were repeats).
 */
class ExportFrameRate
{
    public const DEFAULT = 30;

    public static function for(ExportJob $exportJob, Collection $scenes): int
    {
        $votes = [];
        foreach ($scenes->take(80) as $scene) {
            if (! $scene->visual_asset_id) continue;
            $asset = ExportSnapshot::asset($exportJob, (int) $scene->visual_asset_id);
            if (! $asset || ! ($asset->asset_type === 'video' || str_starts_with((string) $asset->mime_type, 'video/'))) continue;
            $fps = self::probe((string) $asset->storage_url);
            if ($fps === null) continue;
            $votes[] = [$fps, max(1.0, (float) ($scene->duration_seconds ?: 3.0))];
        }

        return self::choose($votes);
    }

    /** @param list<array{0:float,1:float}> $votes [clip fps, seconds on screen] */
    public static function choose(array $votes): int
    {
        $weights = [];
        foreach ($votes as [$fps, $seconds]) {
            // 23.976 and 24 render at 24, 25 at 25, anything faster at 30 (60 fps footage is halved cleanly).
            $rate = $fps < 24.5 ? 24 : ($fps < 26 ? 25 : self::DEFAULT);
            $weights[$rate] = ($weights[$rate] ?? 0) + $seconds;
        }
        if ($weights === []) return self::DEFAULT;
        arsort($weights);

        return (int) array_key_first($weights);
    }

    private static function probe(string $storageUrl): ?float
    {
        if ($storageUrl === '') return null;
        try {
            $url = app(StorageService::class)->url($storageUrl);
            $p = new Process(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=avg_frame_rate', '-of', 'csv=p=0', $url]);
            $p->setTimeout(20);
            $p->run();
            if (! $p->isSuccessful()) return null;
            [$num, $den] = array_pad(explode('/', trim($p->getOutput())), 2, '1');
            $fps = (float) $den > 0 ? (float) $num / (float) $den : 0.0;

            return $fps > 1 ? $fps : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
