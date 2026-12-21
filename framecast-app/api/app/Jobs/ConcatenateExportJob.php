<?php

namespace App\Jobs;

use App\Models\Asset;
use App\Models\ExportJob;
use App\Models\Project;
use App\Models\Scene;
use App\Models\Variant;
use App\Services\ApiUsageService;
use App\Services\CreditService;
use App\Services\Media\StorageService;
use App\Traits\RendersExportScenes;
use App\Traits\TracksJobFailure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Downloads all per-scene segment files from MinIO, concatenates them,
 * applies the music mix, uploads the final MP4, and marks the export complete.
 * Dispatched by ProcessExportJob's batch `.then()` callback once every
 * RenderSceneSegmentJob has succeeded.
 */
class ConcatenateExportJob implements ShouldQueue
{
    use Queueable;
    use TracksJobFailure;
    use RendersExportScenes;

    public int $timeout = 2400;

    private ?string $tempDir = null;

    public function __construct(
        public readonly int $exportJobId,
        public readonly int $sceneCount,
    ) {
        // Final step of the chain — stays on the export's own queue so a
        // priority job isn't overtaken at the last hurdle.
        $this->onQueue(ProcessExportJob::queueForExport($exportJobId));
    }

    public function handle(): void
    {
        $exportJob = ExportJob::query()->find($this->exportJobId);
        if ($exportJob?->project?->isComposition()) return;

        if (! $exportJob || $exportJob->status === 'failed') {
            return;
        }

        $project = \App\Services\Export\ExportSnapshot::project($exportJob);

        if (! $project) {
            throw new \RuntimeException('Project not found for export concatenation.');
        }

        $scenes = \App\Services\Export\ExportSnapshot::scenes($exportJob);

        $exportJob->forceFill(['progress_percent' => 88])->save();
        $this->dispatchProgress($exportJob, 'processing', 88, 'Assembling final video…');

        $this->tempDir = sys_get_temp_dir().'/framecast-concat-'.Str::uuid();
        if (! @mkdir($this->tempDir, 0777, true) && ! is_dir($this->tempDir)) {
            throw new \RuntimeException('Unable to allocate concat temp directory.');
        }

        $outputFile = $this->tempDir.'/output.mp4';

        try {
            $segmentPaths = $this->downloadSegments();

            // The cut after each scene (none unless chosen in the editor).
            $transitions = $scenes->values()->map(fn ($scene) => \App\Services\Export\SceneTransitions::parse($scene->transition_rule ?? null))->all();
            $this->concatSegments($segmentPaths, $outputFile, $this->tempDir, count($transitions) === count($segmentPaths) ? $transitions : []);

            // Clean up local segment copies immediately after concat.
            foreach ($segmentPaths as $path) {
                if (is_file($path)) { @unlink($path); }
            }

            if ($project->music_asset_id) {
                $musicAsset = \App\Services\Export\ExportSnapshot::asset($exportJob, (int) $project->music_asset_id);
                if ($musicAsset) {
                    $musicedFile = $this->tempDir.'/output_music.mp4';
                    $this->applyMusicMix($project, $musicAsset, $outputFile, $musicedFile, $this->tempDir);
                    @unlink($outputFile);
                    rename($musicedFile, $outputFile);
                }
            }

            // Checks on the finished file (sound, blank frames, every word spoken, length): notes for the user, never
            // a reason to fail the export (2026-10-28).
            $finalChecks = rescue(fn () => \App\Services\Export\ComposerFinalChecks::run($outputFile, $project, collect($scenes)), [], false);

            // Deterministic path so retries overwrite rather than leak a second file.
            $storagePath = 'exports/export-'.$exportJob->getKey().'.mp4';
            $stream = fopen($outputFile, 'rb');

            if (! is_resource($stream)) {
                throw new \RuntimeException('Unable to open rendered export output.');
            }

            $exportStorageUrl = app(StorageService::class)->put($storagePath, $stream, ['ContentType' => 'video/mp4']);
            fclose($stream);

            if (! $this->storageUrlExists($exportStorageUrl)) {
                throw new \RuntimeException('Export output could not be verified in storage.');
            }

            // Real video thumbnail — a frame from 1s in, uploaded next to the
            // export. Share pages and unfurls need og:image to actually look
            // like the video; the first b-roll still often doesn't.
            $thumbnailUrl = null;
            rescue(function () use ($outputFile, $exportJob, &$thumbnailUrl): void {
                $thumbPath = $this->tempDir.'/thumb.jpg';
                $proc = new \Symfony\Component\Process\Process([
                    'ffmpeg', '-y', '-ss', '1', '-i', $outputFile,
                    '-frames:v', '1', '-q:v', '3', $thumbPath,
                ]);
                $proc->setTimeout(60);
                $proc->run();
                if ($proc->isSuccessful() && is_file($thumbPath) && filesize($thumbPath) > 0) {
                    $stream = fopen($thumbPath, 'rb');
                    if (is_resource($stream)) {
                        $thumbnailUrl = app(StorageService::class)->put(
                            'exports/export-'.$exportJob->getKey().'-thumb.jpg',
                            $stream,
                            ['ContentType' => 'image/jpeg'],
                        );
                        fclose($stream);
                    }
                    @unlink($thumbPath);
                }
            }, report: false);

            $fileSize = filesize($outputFile) ?: null;
            // The file's own length (2026-11-17): the scenes' stored lengths can be estimates (OpenAI narration was).
            $measuredSeconds = $this->probeMediaDuration($outputFile);
            @unlink($outputFile);

            $totalDurationSeconds = $measuredSeconds && $measuredSeconds > 0
                ? round($measuredSeconds, 2)
                : (float) $scenes->sum(fn (Scene $s): float => (float) ($s->duration_seconds ?: 0));
            $dimensions = $this->dimensionsForAspectRatio((string) $exportJob->aspect_ratio);

            $assetCreated = false;

            DB::transaction(function () use ($exportJob, $exportStorageUrl, $fileSize, $totalDurationSeconds, $dimensions, $thumbnailUrl, $finalChecks, &$assetCreated): void {
                $fresh = ExportJob::query()->lockForUpdate()->find($exportJob->getKey());

                // Another attempt already completed — skip.
                if ($fresh && $fresh->output_asset_id) {
                    return;
                }

                $asset = Asset::query()->create([
                    'workspace_id'    => $exportJob->workspace_id,
                    'channel_id'      => null,
                    'asset_type'      => 'video',
                    'title'           => $exportJob->file_name,
                    'description'     => 'Rendered export output',
                    'storage_url'     => $exportStorageUrl,
                    'thumbnail_url'   => $thumbnailUrl,
                    'duration_seconds'=> $totalDurationSeconds,
                    'dimensions_json' => $dimensions,
                    'file_size_bytes' => $fileSize,
                    'mime_type'       => 'video/mp4',
                    'tags'            => ['export', $exportJob->aspect_ratio, $exportJob->language],
                    'usage_count'     => 1,
                    'status'          => 'active',
                    'created_by_user_id' => null,
                    'metadata_json'   => $finalChecks !== [] ? ['checks' => $finalChecks] : null,
                ]);

                $exportJob->forceFill([
                    'status'           => 'completed',
                    'progress_percent' => 100,
                    'completed_at'     => now(),
                    'output_asset_id'  => $asset->getKey(),
                ])->save();

                app(CreditService::class)->deductQuietly(
                    (int) $exportJob->workspace_id,
                    CreditService::EXPORT,
                    'export',
                    [
                        'project_id' => $exportJob->project_id,
                        'user_id'    => $exportJob->created_by_user_id,
                        'metadata'   => ['export_job_id' => $exportJob->getKey()],
                    ],
                );
                $this->purgePreviousExports($exportJob, $asset->getKey());
                $assetCreated = true;
            });

            if ($assetCreated) {
                // Carbon 3 returns a SIGNED diff, so the earlier instant has to
                // be the receiver — `now()->diffInSeconds($started)` yields a
                // negative duration and drags the estimated cost below zero.
                $renderSeconds = $exportJob->started_at
                    ? max(0, (int) $exportJob->started_at->diffInSeconds(now()))
                    : 0;
                $fileSizeMb = ($fileSize ?? 0) / 1_048_576;
                $estimatedCostUsd = round($renderSeconds * 0.0001 + $fileSizeMb * 0.00001, 6);

                rescue(fn () => app(ApiUsageService::class)->record([
                    'workspace_id'       => $exportJob->workspace_id,
                    'project_id'         => $exportJob->project_id,
                    'provider'           => 'system',
                    'service'            => 'export',
                    'operation'          => 'render',
                    'status'             => 'succeeded',
                    'units'              => $renderSeconds,
                    'estimated_cost_usd' => $estimatedCostUsd,
                    'metadata_json'      => [
                        'export_job_id'           => $exportJob->getKey(),
                        'aspect_ratio'            => $exportJob->aspect_ratio,
                        'language'                => $exportJob->language,
                        'file_size_bytes'         => $fileSize,
                        'render_seconds'          => $renderSeconds,
                        'output_duration_seconds' => $totalDurationSeconds,
                        'scene_count'             => $this->sceneCount,
                    ],
                ]), false);
            }

            if ($exportJob->variant_id) {
                Variant::query()->whereKey((int) $exportJob->variant_id)->update(['status' => 'rendered']);
            }

            $this->syncBatchJob($exportJob->fresh());
            $this->dispatchProgress($exportJob, 'completed', 100, 'Export complete.');
            // The rendered segments go once the file is made. A failed attempt keeps them for its retry, and failed()
            // removes them after the last one (2026-12-21: the retry found "Segment 0 missing from storage").
            $this->deleteTempSegments($this->exportJobId, $this->sceneCount);
        } finally {
            if ($this->tempDir !== null) {
                $this->cleanupTempDir($this->tempDir);
                $this->tempDir = null;
            }
        }
    }

    public function failed(\Throwable $exception): void
    {
        if ($this->tempDir !== null) {
            $this->cleanupTempDir($this->tempDir);
            $this->tempDir = null;
        }

        $this->deleteTempSegments($this->exportJobId, $this->sceneCount);

        $this->recordFailureTrace($exception, 'export', $this->exportJobId);

        $exportJob = ExportJob::query()->find($this->exportJobId);
        if ($exportJob?->project?->isComposition()) return;
        if (! $exportJob) { return; }

        $userSafeFailure = $this->summarizeFailureForUser($exception);
        $exportJob->forceFill(['status' => 'failed', 'failure_reason' => $userSafeFailure])->save();

        if ($exportJob->variant_id) {
            Variant::query()->whereKey((int) $exportJob->variant_id)->update(['status' => 'failed']);
        }

        $this->syncBatchJob($exportJob->fresh());
        $this->dispatchProgress($exportJob, 'failed', (int) $exportJob->progress_percent, $userSafeFailure);
    }

    /** @return list<string> Local paths of downloaded segment files, in order. */
    private function downloadSegments(): array
    {
        $storage = app(StorageService::class);
        $paths   = [];

        for ($i = 0; $i < $this->sceneCount; $i++) {
            $storagePath = $this->tempSegmentStoragePath($this->exportJobId, $i);
            $localPath   = sprintf('%s/segment-%03d.mp4', $this->tempDir, $i + 1);

            $stream = $storage->readStream($storagePath);

            if (! is_resource($stream)) {
                throw new \RuntimeException("Segment {$i} missing from storage (export #{$this->exportJobId}).");
            }

            $target = fopen($localPath, 'wb');
            if (! is_resource($target)) {
                fclose($stream);
                throw new \RuntimeException("Could not write local segment {$i} for concat.");
            }

            stream_copy_to_stream($stream, $target);
            fclose($stream);
            fclose($target);

            $paths[] = $localPath;
        }

        return $paths;
    }
}
