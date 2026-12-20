<?php

namespace App\Services\Generation\Video;

use App\Models\Asset;
use App\Models\Project;
use App\Models\Scene;
use App\Services\Media\StorageService;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One voiceover made of several people's lines, in speaking order: a dialogue track for a clip that holds a whole exchange
 * (owner, 2026-12-20, after Toonflow's "one generation, several shots"). Each line is a scene's own voice, trimmed of its
 * silences and laid down with a pause between lines, so every voice stays the voice its character has everywhere else. The
 * track becomes a scene's voiceover; HappyWan says it on screen (speak_voiceover), and each line's start and end second
 * are what the clip's cut times are written against. Free: the voices are already made.
 */
final class DialogueTrack
{
    /** Quiet before the first line and after the last: room for the cut in and the cut out. */
    public const EDGE = 0.5;

    public const RATE = 24000;

    /**
     * @param  int[]  $sceneIds  the scenes whose lines are said, in order
     * @return array{asset_id: int, duration_seconds: float, lines: list<array{scene_id: int, speaker: ?string, text: string, start: float, end: float}>}
     */
    public function build(Project $project, array $sceneIds, float $gap = 0.5): array
    {
        $scenes = Scene::query()->where('project_id', $project->getKey())->whereIn('id', $sceneIds)->with('character')->get()->keyBy('id');
        $storage = app(StorageService::class);
        $dir = sys_get_temp_dir().'/dialogue-'.Str::uuid();
        @mkdir($dir, 0700, true);
        try {
            $parts = [];
            $lines = [];
            $at = self::EDGE;
            foreach (array_values($sceneIds) as $i => $id) {
                $scene = $scenes->get((int) $id);
                if (! $scene) throw ValidationException::withMessages(['line_scene_ids' => "Scene {$id} is not in this video."]);
                $audioId = (int) data_get($scene->voice_settings_json, 'audio_asset_id');
                $audio = $audioId ? Asset::query()->find($audioId) : null;
                if (! $audio || ! $audio->storage_url || data_get($scene->voice_settings_json, 'is_outdated') || data_get($scene->voice_settings_json, 'regenerating')) {
                    throw ValidationException::withMessages(['line_scene_ids' => "Scene {$id} has no current voice: make its voice first."]);
                }
                $in = "{$dir}/in{$i}";
                file_put_contents($in, (string) $storage->get((string) $audio->storage_url));
                $part = "{$dir}/part{$i}.wav";
                // Trim the quiet at both ends, so the pauses are ours and the line's times are exact.
                $trim = 'silenceremove=start_periods=1:start_threshold=-45dB:start_silence=0.05';
                $this->ffmpeg(['-i', $in, '-af', "{$trim},areverse,{$trim},areverse", '-ar', (string) self::RATE, '-ac', '1', '-c:a', 'pcm_s16le', $part]);
                $seconds = $this->seconds($part);
                if ($seconds <= 0.05) throw ValidationException::withMessages(['line_scene_ids' => "Scene {$id}'s voice is silent."]);
                $lines[] = ['scene_id' => (int) $id, 'speaker' => $scene->character?->name, 'text' => trim((string) $scene->script_text),
                    'start' => round($at, 2), 'end' => round($at + $seconds, 2)];
                $parts[] = $part;
                $at += $seconds + $gap;
            }
            $total = round($at - $gap + self::EDGE, 2);

            // Quiet, lines and pauses, end to end.
            $silence = fn (float $s, string $name) => tap("{$dir}/{$name}.wav", fn ($f) => $this->ffmpeg(['-f', 'lavfi', '-i', 'anullsrc=r='.self::RATE.':cl=mono', '-t', (string) $s, '-c:a', 'pcm_s16le', $f]));
            $edge = $silence(self::EDGE, 'edge');
            $pause = $gap > 0 ? $silence($gap, 'pause') : null;
            $list = [$edge];
            foreach ($parts as $i => $part) {
                if ($i > 0 && $pause) $list[] = $pause;
                $list[] = $part;
            }
            $list[] = $edge;
            file_put_contents("{$dir}/list.txt", implode("\n", array_map(fn ($f) => "file '{$f}'", $list)));
            $out = "{$dir}/dialogue.wav";
            $this->ffmpeg(['-f', 'concat', '-safe', '0', '-i', "{$dir}/list.txt", '-c:a', 'pcm_s16le', $out]);

            $url = $storage->put(sprintf('workspaces/%s/assets/audio/dialogue-%s.wav', $project->workspace_id, Str::uuid()), (string) file_get_contents($out));
            $asset = Asset::query()->create([
                'workspace_id' => $project->workspace_id,
                'channel_id' => $project->channel_id,
                'asset_type' => 'audio',
                'title' => 'Dialogue: '.implode(' / ', array_map(fn ($l) => ($l['speaker'] ?: 'Line').': '.Str::limit($l['text'], 30), $lines)),
                'description' => mb_substr(implode(' ', array_column($lines, 'text')), 0, 180),
                'storage_url' => $url,
                'duration_seconds' => $total,
                'mime_type' => 'audio/wav',
                'tags' => ['dialogue'],
                'metadata_json' => ['dialogue_lines' => $lines],
                'usage_count' => 1,
            ]);

            return ['asset_id' => (int) $asset->getKey(), 'duration_seconds' => $total, 'lines' => $lines];
        } finally {
            foreach ((array) glob("{$dir}/*") as $f) @unlink((string) $f);
            @rmdir($dir);
        }
    }

    private function ffmpeg(array $args): void
    {
        $r = Process::timeout(120)->run(array_merge(['ffmpeg', '-y', '-v', 'error'], $args));
        if (! $r->successful()) throw new \RuntimeException('Could not make the dialogue track: '.mb_substr(trim($r->errorOutput()), 0, 300));
    }

    private function seconds(string $file): float
    {
        $r = Process::timeout(30)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $file]);

        return (float) trim($r->output());
    }
}
