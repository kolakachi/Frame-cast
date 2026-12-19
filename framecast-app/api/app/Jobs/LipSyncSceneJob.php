<?php

namespace App\Jobs;

use App\Models\Asset;
use App\Models\Scene;
use App\Services\CreditService;
use App\Services\Generation\Video\ReplicateLipsyncAdapter;
use App\Services\Media\StorageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * A spoken line (voice_settings_json.delivery = "spoken"): the character on screen says it, so the scene's clip gets
 * its mouth synced to the scene's own voice (Sync Lipsync-2-Pro, as UGC takes and Create's talking shots do). Narration
 * stays a voiceover. Owner, 2026-12-19: drama lines were laid over clips whose mouths did not move.
 *
 * The clip and the voice are made apart (stills chain their clips; voices come after all stills), so whichever lands
 * last queues this. The voice is padded with silence to the clip, so the whole clip plays and the lips rest after the
 * line; a line longer than its clip bounces the clip to cover it. The clip's own sound stays under the narration.
 * Charged per second at CreditService::VIDEO_LIPSYNC_PER_SECOND, refunded if the sync fails; the clip is kept unsynced.
 */
class LipSyncSceneJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $sceneId)
    {
        $this->onQueue('visual');
    }

    /** Queue the sync when this scene's clip and voice are both ready and its lips are not yet on this voice. */
    public static function maybeDispatch(Scene $scene): void
    {
        if (self::pending($scene->fresh()) !== null) {
            self::dispatch((int) $scene->getKey());
        }
    }

    /** Whether a scene is spoken and its clip needs syncing: the clip to sync from and the voice, else null. */
    public static function pending(?Scene $scene): ?array
    {
        if (! $scene) return null;
        $voice = (array) ($scene->voice_settings_json ?? []);
        if (($voice['delivery'] ?? 'narration') !== 'spoken' || ! empty($voice['is_outdated'])) return null;
        $audioId = (int) ($voice['audio_asset_id'] ?? 0);
        $visualId = (int) $scene->visual_asset_id;
        if (! $audioId || ! $visualId) return null;
        $img = (array) ($scene->image_generation_settings_json ?? []);
        if (! empty($img['animation_in_progress']) || ! empty($img['lipsync_in_progress'])) return null;
        // Already synced: the scene shows the synced clip and it was synced to this voice. A new voice re-syncs from
        // the clip as it was made; a new clip is synced itself.
        $outputId = (int) ($img['lipsync_output_asset_id'] ?? 0);
        if ($visualId === $outputId && (int) ($img['lipsync_audio_asset_id'] ?? 0) === $audioId) return null;
        $sourceId = $visualId === $outputId ? (int) ($img['lipsync_source_asset_id'] ?? 0) : $visualId;
        $source = $sourceId ? Asset::query()->find($sourceId) : null;
        if (! $source || ($source->asset_type !== 'video' && ! str_starts_with((string) $source->mime_type, 'video/'))) return null;
        // A clip from a model that speaks the line itself (HappyWan, NativeSpeech) is never lip-synced (owner, 2026-12-19).
        if (\App\Services\Generation\Video\NativeSpeech::madeSpeaking($source)) return null;
        // This clip and voice already failed once: left unsynced until one of them changes, never retried in a loop.
        if (($img['lipsync_failed_pair'] ?? null) === "{$sourceId}:{$audioId}") return null;

        return ['source' => $sourceId, 'audio' => $audioId, 'visual' => $visualId];
    }

    /** Credits a sync of this long costs. */
    public static function cost(float $seconds): int
    {
        return (int) ceil(max(1.0, $seconds)) * CreditService::VIDEO_LIPSYNC_PER_SECOND;
    }

    public function handle(CreditService $credits, StorageService $storage, ReplicateLipsyncAdapter $sync): void
    {
        $claim = DB::transaction(function (): ?array {
            $scene = Scene::query()->lockForUpdate()->find($this->sceneId);
            $pair = self::pending($scene);
            if ($pair === null) return null; // done, not ready, or another run has it
            $scene->forceFill(['image_generation_settings_json' => array_merge((array) $scene->image_generation_settings_json,
                ['lipsync_in_progress' => true, 'lipsync_last_error' => null])])->save();

            return ['scene' => $scene, 'pair' => $pair];
        });
        if ($claim === null) return;
        /** @var Scene $scene */
        ['scene' => $scene, 'pair' => $pair] = $claim;
        $workspaceId = (int) $scene->project->workspace_id;
        $dir = sys_get_temp_dir().'/lipsync-'.Str::uuid();
        @mkdir($dir, 0775, true);
        $charged = 0;

        try {
            $clipAsset = Asset::query()->findOrFail($pair['source']);
            $audioAsset = Asset::query()->findOrFail($pair['audio']);
            $clip = "{$dir}/clip.mp4";
            $voice = $dir.'/voice.'.(str_contains((string) $audioAsset->mime_type, 'wav') ? 'wav' : 'mp3');
            file_put_contents($clip, (string) $storage->get((string) $clipAsset->storage_url));
            file_put_contents($voice, (string) $storage->get((string) $audioAsset->storage_url));
            if (! filesize($clip) || ! filesize($voice)) throw new \RuntimeException('The clip or the voice could not be read.');

            $seconds = max($this->probe($clip), $this->probe($voice));
            $cost = self::cost($seconds);
            $ok = $credits->deduct($workspaceId, $cost, 'lipsync:scene', [
                'project_id' => (int) $scene->project_id, 'scene_id' => $this->sceneId, 'user_id' => $scene->project->created_by_user_id,
                'upstream_cost_usd' => round($seconds * 0.083, 4), 'metadata' => ['seconds' => $seconds, 'model' => ReplicateLipsyncAdapter::MODEL],
            ]);
            if (! $ok) throw new \RuntimeException('Not enough credits to lip-sync this scene.');
            $charged = $cost;

            // The voice runs the clip's whole length (silence after the line), so the sync returns the whole clip.
            $padded = "{$dir}/voice-padded.wav";
            Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $voice, '-af', 'apad', '-t', sprintf('%.2f', $seconds), '-c:a', 'pcm_s16le', $padded]);
            if (! is_file($padded) || ! filesize($padded)) throw new \RuntimeException('The voice could not be padded to the clip.');
            $synced = $sync->sync($clip, $padded, 600);

            // The narration plays from the scene's voice; the file carries the clip's own sound (or none) for under it.
            $clipHasSound = trim(Process::timeout(20)->run(['ffprobe', '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=index', '-of', 'csv=p=0', $clip])->output()) !== '';
            $out = "{$dir}/spoken.mp4";
            $mux = $clipHasSound
                ? ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $synced, '-i', $clip, '-map', '0:v:0', '-map', '1:a:0', '-c:v', 'copy', '-c:a', 'aac', '-b:a', '192k', '-af', 'apad', '-shortest', $out]
                : ['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $synced, '-map', '0:v:0', '-c:v', 'copy', '-an', $out];
            Process::timeout(120)->run($mux);
            @unlink($synced);
            if (! is_file($out) || ! filesize($out)) throw new \RuntimeException('The synced clip could not be saved.');

            $url = $storage->put(sprintf('workspaces/%s/assets/lipsync/%s.mp4', $workspaceId, Str::uuid()), (string) file_get_contents($out));
            $asset = Asset::query()->create([
                'workspace_id' => $workspaceId, 'channel_id' => $scene->project->channel_id, 'asset_type' => 'video',
                'title' => "Spoken — Scene {$scene->scene_order}", 'description' => Str::limit((string) $scene->script_text, 200),
                'storage_url' => $url, 'thumbnail_url' => $clipAsset->thumbnail_url, 'duration_seconds' => $this->probe($out) ?: $seconds,
                'mime_type' => 'video/mp4', 'tags' => array_values(array_filter(['ai_animated', 'lipsync', $clipHasSound ? 'with_sound' : null])),
                'source' => 'ai_generated', 'usage_count' => 1, 'status' => 'active', 'created_by_user_id' => $scene->project->created_by_user_id,
            ]);

            $kept = DB::transaction(function () use ($asset, $pair, $clipHasSound): bool {
                $scene = Scene::query()->lockForUpdate()->findOrFail($this->sceneId);
                $voice = (array) ($scene->voice_settings_json ?? []);
                // The scene moved on while this ran (a new clip or a new voice): keep what it has; the next run syncs that.
                if ((int) $scene->visual_asset_id !== $pair['visual'] || (int) ($voice['audio_asset_id'] ?? 0) !== $pair['audio']) return false;
                $voice['clip_sound'] = $clipHasSound ? 'under' : 'off';
                $scene->forceFill([
                    'visual_asset_id' => $asset->getKey(),
                    'voice_settings_json' => $voice,
                    'image_generation_settings_json' => array_merge((array) $scene->image_generation_settings_json, [
                        'lipsync_source_asset_id' => $pair['source'], 'lipsync_audio_asset_id' => $pair['audio'],
                        'lipsync_output_asset_id' => $asset->getKey(), 'lipsync_completed_at' => now()->toIso8601String(),
                    ]),
                ])->save();

                return true;
            });
            if (! $kept && $charged) {
                $credits->refund($workspaceId, $charged, 'lipsync:scene');
                $charged = 0;
            }
        } catch (\Throwable $e) {
            if ($charged) $credits->refund($workspaceId, $charged, 'lipsync:scene');
            Log::warning('LipSyncSceneJob: the clip stays unsynced', ['scene_id' => $this->sceneId, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $this->stamp(['lipsync_last_error' => mb_substr($e->getMessage(), 0, 500), 'lipsync_failed_pair' => "{$pair['source']}:{$pair['audio']}"]);
        } finally {
            $this->stamp(['lipsync_in_progress' => false]);
            foreach (glob("{$dir}/*") ?: [] as $f) @unlink($f);
            @rmdir($dir);
        }
        // A voice or clip that changed while this ran gets its own sync.
        rescue(fn () => ($s = Scene::query()->find($this->sceneId)) ? self::maybeDispatch($s) : null, report: false);
    }

    private function stamp(array $values): void
    {
        DB::transaction(function () use ($values): void {
            $scene = Scene::query()->lockForUpdate()->find($this->sceneId);
            $scene?->forceFill(['image_generation_settings_json' => array_merge((array) $scene->image_generation_settings_json, $values)])->save();
        });
    }

    private function probe(string $path): float
    {
        return (float) trim(Process::timeout(20)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $path])->output());
    }
}
