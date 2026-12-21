<?php

namespace App\Services\Developer;

use App\Models\Asset;
use App\Models\Character;
use App\Models\Project;
use App\Services\CreditService;
use App\Services\Generation\TTS\GeminiVoices;
use App\Services\Generation\TTS\RoutingTTSAdapter;
use App\Services\Ugc\UgcPlan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A scene's script turned into HappyWan segments, the way the Toonflow film method writes them (owner, 2026-12-21:
 * "build the segment planner and line-fit check"). The model decides the cuts, the action and who says what when; the
 * rest is fixed: every line is checked to fit its time window before anything is paid (LINE-FIT), and each segment's
 * prompt is assembled here in one block order with the same cast, place, look, light and sound text, word for word, in
 * every segment, so the clips match. Plans are kept a day; add_segments makes their scenes and clips.
 */
class SegmentPlanner
{
    public const TIER = 'happywan';

    /** HappyWan's longest clip. */
    public const MAX_SECONDS = 30;

    public const MIN_SECONDS = 4;

    /** Spoken words per second a line may need at most; natural speech runs about 2.5. */
    public const MAX_WORDS_PER_SECOND = 3.0;

    /** Narration runs a little slower, and leaves a breath at each end. */
    public const MAX_NARRATION_WORDS_PER_SECOND = 2.7;

    public const MAX_PROMPT = 4000;

    public const TTL_HOURS = 24;

    /** A plan still planning after this long has died with its worker. */
    public const STALE_MINUTES = 12;

    public const REFS = ' The images give only faces, bodies and clothes; camera and action come from this prompt. Each face matches its reference exactly, in every shot and at every distance.';

    public const LIPS = 'Only the person speaking moves their lips; everyone else keeps their lips closed, only breathing and blinking.';

    public const SILENT = 'No one speaks on screen: lips closed in every shot.';

    public const OPENING_LOCK = 'All subjects are in place; no one enters after this.';

    /**
     * Start planning a scene: the plan is made on the generation queue (two model calls can outlast a web request) and
     * kept under the returned id, "planning" until it is ready.
     */
    public static function start(Project $project, array $input): string
    {
        $planId = 'sp_'.Str::lower(Str::random(20));
        Cache::put(self::key((int) $project->workspace_id, $planId), ['plan_id' => $planId, 'project_id' => (int) $project->getKey(), 'status' => 'planning', 'started_at' => now()->toIso8601String()], now()->addHours(self::TTL_HOURS));
        \App\Jobs\PlanSegmentsJob::dispatch((int) $project->getKey(), $planId, $input)->onQueue('generation');

        return $planId;
    }

    /**
     * Plan a scene. $input: script, cast [{character_id, voice_sample_asset_id?}], extras [{key, asset_id, text, kind}],
     * place, look, light?, sound?, quality?, narrator_voice_id?, notes?, revise_plan_id? (an earlier plan to revise).
     *
     * @return array<string, mixed>
     */
    public function plan(Project $project, array $input, ?string $planId = null): array
    {
        $cast = $this->cast($project, (array) ($input['cast'] ?? []));
        $extras = $this->extras($project, (array) ($input['extras'] ?? []));
        if (! empty($input['revise_plan_id']) && ($old = self::find((int) $project->workspace_id, (string) $input['revise_plan_id'])) && ! empty($old['segments'])) {
            $input['previous'] = array_map(fn ($s) => array_intersect_key($s, array_flip(['title', 'situation', 'present', 'extras', 'space', 'opening_state', 'duration', 'shots', 'dialogue', 'narration', 'locks'])), $old['segments']);
        }
        $context = [
            'look' => trim((string) ($input['look'] ?? '')),
            'place' => trim((string) ($input['place'] ?? '')),
            'light' => trim((string) ($input['light'] ?? '')),
            'sound' => trim((string) ($input['sound'] ?? '')),
        ];
        $raw = $this->ask($this->brief($input, $cast, $extras, $context));
        $plan = $this->assemble($project, $input, $cast, $extras, $context, $raw, $planId);
        // One repair pass: the model gets the check's findings and fixes its own plan.
        if (! $plan['line_fit']['ok']) {
            $raw = $this->ask($this->brief($input, $cast, $extras, $context)."\n\nYour previous plan:\n".json_encode($raw, JSON_UNESCAPED_UNICODE)
                ."\n\nIt failed these checks. Fix every one and return the whole corrected plan:\n- ".implode("\n- ", array_column($plan['line_fit']['issues'], 'message')));
            $plan = $this->assemble($project, $input, $cast, $extras, $context, $raw, $planId);
        }
        Cache::put(self::key((int) $project->workspace_id, $plan['plan_id']), $plan, now()->addHours(self::TTL_HOURS));

        return $plan;
    }

    /** Refuses cast, voice samples and pictures that are not this workspace's, before planning starts. */
    public function validate(Project $project, array $input): void
    {
        $this->cast($project, (array) ($input['cast'] ?? []));
        $this->extras($project, (array) ($input['extras'] ?? []));
    }

    /** @return array<string, mixed>|null */
    public static function find(int $workspaceId, string $planId): ?array
    {
        $plan = Cache::get(self::key($workspaceId, $planId));

        return is_array($plan) ? $plan : null;
    }

    public static function key(int $workspaceId, string $planId): string
    {
        return "segment_plan:{$workspaceId}:{$planId}";
    }

    /** What making the plan's clips (and narration) costs now. */
    public static function priceOf(array $plan): int
    {
        return array_sum(array_map(fn ($s) => self::segmentPrice($s, (string) ($plan['quality'] ?? '480p'), $plan['narrator_voice_id'] ?? null), (array) ($plan['segments'] ?? [])));
    }

    public static function segmentPrice(array $segment, string $quality, ?string $narratorVoice): int
    {
        $clip = CreditService::animationCost(self::TIER, CreditService::videoQuality(self::TIER, $quality), (int) $segment['duration'], true);
        $voice = trim((string) ($segment['narration'] ?? '')) !== ''
            ? CreditService::ttsCostForEngine(RoutingTTSAdapter::engineFor($narratorVoice ?: GeminiVoices::DEFAULT_VOICE, [])) : 0;

        return $clip + $voice;
    }

    /** @return array<int, array{id: int, name: string, text: string, board: ?int, voice: ?int}> */
    private function cast(Project $project, array $members): array
    {
        $out = [];
        foreach ($members as $m) {
            $c = Character::query()->whereKey((int) ($m['character_id'] ?? 0))->where('workspace_id', $project->workspace_id)->first();
            if (! $c) throw new \InvalidArgumentException('Character '.(int) ($m['character_id'] ?? 0).' is not in this workspace.');
            $voice = ! empty($m['voice_sample_asset_id']) ? (int) $m['voice_sample_asset_id'] : null;
            if ($voice && ! Asset::query()->whereKey($voice)->where('workspace_id', $project->workspace_id)->whereIn('asset_type', ['audio', 'music', 'sound'])->exists()) {
                throw new \InvalidArgumentException("Voice sample {$voice} is not an audio file in this workspace.");
            }
            $out[] = ['id' => (int) $c->id, 'name' => trim((string) $c->name), 'text' => self::describe($c),
                'board' => $c->reference_asset_id ? (int) $c->reference_asset_id : (((array) $c->reference_asset_ids)[0] ?? null), 'voice' => $voice];
        }

        return $out;
    }

    /** A cast member as every segment names them: "Name (what they look like and wear)". */
    public static function describe(Character $c): string
    {
        $text = trim((string) $c->description);
        if ($text === '' && is_array($c->appearance_json)) {
            $text = implode(', ', array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : null, $c->appearance_json)));
        }
        $text = Str::limit(rtrim($text, '. '), 300, '');

        return trim($c->name).($text !== '' ? " ({$text})" : '');
    }

    /** @return array<string, array{asset_id: int, text: string, kind: string}> */
    private function extras(Project $project, array $extras): array
    {
        $out = [];
        foreach ($extras as $e) {
            $id = (int) ($e['asset_id'] ?? 0);
            if (! Asset::query()->whereKey($id)->where('workspace_id', $project->workspace_id)->where('asset_type', 'image')->exists()) {
                throw new \InvalidArgumentException("Picture {$id} is not an image in this workspace.");
            }
            $out[Str::slug((string) $e['key'])] = ['asset_id' => $id, 'text' => rtrim(trim((string) $e['text']), '.'), 'kind' => ($e['kind'] ?? 'group') === 'place' ? 'place' : 'group'];
        }

        return $out;
    }

    private function brief(array $input, array $cast, array $extras, array $context): string
    {
        $names = implode(', ', array_map(fn ($c) => $c['name'], $cast)) ?: '(none)';
        $extraKeys = $extras === [] ? '(none)' : implode('; ', array_map(fn ($k, $e) => "{$k}: {$e['text']}", array_keys($extras), $extras));
        $previous = ! empty($input['previous']) ? "\n\nRevise this earlier plan rather than starting over:\n".json_encode($input['previous'], JSON_UNESCAPED_UNICODE) : '';
        $notes = trim((string) ($input['notes'] ?? '')) !== '' ? "\n\nThe user's notes for this plan:\n".trim((string) $input['notes']) : '';

        return <<<TXT
        Split this film scene into video segments for an AI video model that makes one clip of up to 30 seconds with several shots, hard cuts, and the characters speaking their lines on screen.

        Rules:
        - As few segments as possible: each segment 4 to 30 seconds. Cut between segments only where an action lands or a reply finishes, never inside an exchange that flows.
        - Inside a segment, 1 to 5 shots with hard cuts at exact seconds. Shots run back to back from 0 to the segment's length; no shot shorter than 1.0 s. A cut never falls inside a spoken line.
        - Dialogue: keep the script's words. Each line gets a time window inside one shot; a line needs at most 3 words per second (aim for 2.5), so make the window long enough. Lines never overlap. Leave 0.3 s before a segment's first line.
        - Narration (a voice over the picture, nobody speaking on screen) goes in "narration", never in dialogue; it needs at most 2.7 words per second of the segment.
        - Only these named characters can speak or appear by name: {$names}. Speakers must be in "present". At most 4 speakers in a segment.
        - Extra pictures you may use by key (list them in "extras" when the segment shows them): {$extraKeys}.
        - "opening_state": where everyone is at 0.0 s, so nobody has to enter later.
        - Each shot's "camera" is framing, angle and lens (for example "medium shot, eye level, 50mm"); "action" is what we see, with screen left and right kept consistent, and who speaks when ("0.5 s he says his line").
        - "locks": 2 to 4 short things that must hold in every shot (positions, costume, props).
        - Do not describe what characters look like or wear, the place, the overall look, the light or the ambient sound: those are added word for word from the bible below.

        Bible (added to every segment for you; do not repeat it):
        Look: {$context['look']}
        Place: {$context['place']}
        TXT
            .($context['light'] === '' ? "\nLight: (none given: write one \"light\" line for the whole scene, direction and quality, the same in every shot)" : "\nLight: {$context['light']}")
            .($context['sound'] === '' ? "\nSound: (none given: write one \"sound\" line for the whole scene: ambience and effects under the dialogue, and whether there is music)" : "\nSound: {$context['sound']}")
            .<<<TXT


        Return only JSON:
        {"light": "...", "sound": "...", "segments": [{"title": "short name", "situation": "one or two sentences: where, when, what happens", "present": ["Name"], "extras": ["key"], "space": "where people stand in this segment", "opening_state": "...", "duration": 13, "shots": [{"start": 0, "end": 4.0, "camera": "...", "action": "..."}], "dialogue": [{"speaker": "Name", "start": 0.5, "end": 3.7, "text": "..."}], "narration": null, "locks": ["..."]}]}

        The scene:
        {$input['script']}
        TXT.$previous.$notes;
    }

    /** @return array<string, mixed> */
    private function ask(string $prompt): array
    {
        $response = Http::withHeaders(['x-api-key' => (string) config('services.anthropic.key'), 'anthropic-version' => '2023-06-01'])
            ->timeout(240)->connectTimeout(20)
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => (string) config('services.ai.direct_model', 'claude-sonnet-5-5'),
                'max_tokens' => 16000,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);
        if (! $response->successful()) throw new \RuntimeException('The planner could not answer just now. Try again in a minute.');
        $text = collect((array) $response->json('content'))->where('type', 'text')->pluck('text')->implode('');
        $plan = UgcPlan::decodeModelJson($text);
        if (! is_array($plan['segments'] ?? null) || $plan['segments'] === []) throw new \RuntimeException('The planner returned no segments. Try again.');

        return $plan;
    }

    /** @return array<string, mixed> */
    public function assemble(Project $project, array $input, array $cast, array $extras, array $context, array $raw, ?string $planId = null): array
    {
        $light = $context['light'] !== '' ? $context['light'] : trim((string) ($raw['light'] ?? ''));
        $sound = $context['sound'] !== '' ? $context['sound'] : trim((string) ($raw['sound'] ?? ''));
        $light = $light === '' ? '' : (str_starts_with(strtolower($light), 'light:') ? $light : "Light: {$light}");
        $sound = $sound === '' ? '' : (str_starts_with(strtolower($sound), 'sound:') ? $sound : "Sound: {$sound}");
        $light = $light === '' ? '' : rtrim($light, '. ').'.';
        $sound = $sound === '' ? '' : rtrim($sound, '. ').'.';
        $byName = [];
        foreach ($cast as $c) $byName[mb_strtolower($c['name'])] = $c;
        $quality = (string) (($input['quality'] ?? null) ?: (CreditService::VIDEO_PRICING[self::TIER]['default'] ?? '720p'));
        $narrator = ! empty($input['narrator_voice_id']) ? (string) $input['narrator_voice_id'] : null;

        $segments = [];
        foreach (array_values((array) $raw['segments']) as $i => $s) {
            $seg = self::normalise((array) $s);
            [$prompt, $refs, $voices, $speakers] = $this->prompt($seg, $byName, $extras, $context, $light, $sound);
            $seg += ['index' => $i + 1, 'motion_prompt' => $prompt, 'reference_asset_ids' => $refs, 'voice_sample_asset_ids' => $voices, 'speakers' => $speakers,
                'character_ids' => array_values(array_filter(array_map(fn ($n) => $byName[mb_strtolower($n)]['id'] ?? null, $seg['present'])))];
            $seg['credits'] = self::segmentPrice($seg, $quality, $narrator);
            $segments[] = $seg;
        }
        $fit = LineFit::check($segments, array_keys($byName), array_keys($extras));

        return [
            'plan_id' => $planId ?? 'sp_'.Str::lower(Str::random(20)),
            'project_id' => (int) $project->getKey(),
            'status' => 'ready',
            'quality' => $quality,
            'narrator_voice_id' => $narrator,
            'bible' => ['look' => $context['look'], 'place' => $context['place'], 'light' => $light, 'sound' => $sound,
                'cast' => array_map(fn ($c) => ['character_id' => $c['id'], 'text' => $c['text'], 'board_asset_id' => $c['board'], 'voice_sample_asset_id' => $c['voice']], $cast)],
            'segments' => $segments,
            'total_seconds' => round(array_sum(array_column($segments, 'duration')), 1),
            'credits' => array_sum(array_column($segments, 'credits')),
            'line_fit' => $fit,
            'expires_at' => now()->addHours(self::TTL_HOURS)->toIso8601String(),
        ];
    }

    /** The model's segment, with numbers as numbers and lists as lists. */
    public static function normalise(array $s): array
    {
        $num = fn ($v) => round((float) $v, 2);
        $shots = array_values(array_map(fn ($x) => ['start' => $num($x['start'] ?? 0), 'end' => $num($x['end'] ?? 0), 'camera' => trim((string) ($x['camera'] ?? '')), 'action' => trim((string) ($x['action'] ?? ''))], array_filter((array) ($s['shots'] ?? []), 'is_array')));
        $dialogue = array_values(array_map(fn ($x) => ['speaker' => trim((string) ($x['speaker'] ?? '')), 'start' => $num($x['start'] ?? 0), 'end' => $num($x['end'] ?? 0), 'text' => trim(str_replace('"', "'", (string) ($x['text'] ?? '')))], array_filter((array) ($s['dialogue'] ?? []), 'is_array')));
        usort($dialogue, fn ($a, $b) => $a['start'] <=> $b['start']);
        $duration = $num($s['duration'] ?? ($shots ? end($shots)['end'] : 0));

        return [
            'title' => Str::limit(trim((string) ($s['title'] ?? '')), 120, ''),
            'situation' => trim((string) ($s['situation'] ?? '')),
            'present' => array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), (array) ($s['present'] ?? []))))),
            'extras' => array_values(array_unique(array_filter(array_map(fn ($v) => Str::slug((string) $v), (array) ($s['extras'] ?? []))))),
            'space' => trim((string) ($s['space'] ?? '')),
            'opening_state' => trim((string) ($s['opening_state'] ?? '')),
            'duration' => $duration,
            'shots' => $shots,
            'dialogue' => $dialogue,
            'narration' => trim((string) ($s['narration'] ?? '')) ?: null,
            'locks' => array_values(array_filter(array_map(fn ($v) => trim((string) $v, " .\t\n"), (array) ($s['locks'] ?? [])))),
        ];
    }

    /**
     * The segment's prompt in Toonflow's block order: situation and look, references (what each picture controls),
     * voices, shot mode, space, opening state, shots at exact seconds, dialogue with time windows, light, sound, locks.
     *
     * @return array{0: string, 1: array<int, int>, 2: array<int, int>, 3: array<int, string>}
     */
    private function prompt(array $s, array $byName, array $extras, array $context, string $light, string $sound): array
    {
        $fmt = fn (float $v) => number_format($v, 1, '.', '');
        $blocks = [trim('Situation: '.rtrim($s['situation'], '.').'. '.$context['look'])];

        $refs = [];
        $lines = [];
        foreach ($s['present'] as $name) {
            $c = $byName[mb_strtolower($name)] ?? null;
            if (! $c || ! $c['board'] || count($refs) >= 9) continue;
            $refs[] = $c['board'];
            $lines[] = 'image '.count($refs).' is '.$c['text'].'.';
        }
        foreach ($s['extras'] as $key) {
            $e = $extras[$key] ?? null;
            if (! $e || count($refs) >= 9) continue;
            $refs[] = $e['asset_id'];
            $lines[] = 'image '.count($refs).' is '.$e['text'].($e['kind'] === 'group'
                ? ': anyone of this kind seen is one of these people, each with their own face, build and clothes exactly as pictured, never like a named character.'
                : ': the place itself, its layout and features.');
        }
        if ($refs !== []) $blocks[] = 'References: '.implode(' ', $lines).self::REFS;

        // Speakers in the order they first speak: audio 1 is the first, as the voice samples go.
        $speakers = [];
        foreach ($s['dialogue'] as $d) {
            $c = $byName[mb_strtolower($d['speaker'])] ?? null;
            if ($c && ! in_array($c['name'], $speakers, true)) $speakers[] = $c['name'];
        }
        $voices = [];
        $voiced = [];
        if ($refs !== []) {
            foreach ($speakers as $n) {
                $v = $byName[mb_strtolower($n)]['voice'] ?? null;
                if ($v) { $voices[] = $v; $voiced[] = $n; }
            }
            // Samples go only when every speaker has one: a sample per voice, in speaking order, or none at all.
            if (count($voiced) !== count($speakers) || count($voices) > 4) { $voices = []; $voiced = []; }
        }
        if (count($voiced) === 1) $blocks[] = "Voice: audio 1 is {$voiced[0]}'s voice.";
        if (count($voiced) > 1) {
            $ord = ['first', 'second', 'third', 'fourth'];
            $blocks[] = 'Voices: '.implode(', ', array_map(fn ($n, $i) => 'audio '.($i + 1)." is {$n}'s voice", $voiced, array_keys($voiced)))
                .'. Speakers in order: '.implode(', ', array_map(fn ($n, $i) => $ord[$i].' '.$n, $voiced, array_keys($voiced))).'.';
        }

        $n = count($s['shots']);
        $cuts = array_map(fn ($x) => $fmt($x['start']).' s', array_slice($s['shots'], 1));
        $blocks[] = "Shot mode: {$n} shot".($n === 1 ? '' : 's').($cuts ? ', hard cut'.(count($cuts) > 1 ? 's' : '').' at '.self::join($cuts) : '').', total '.$fmt($s['duration']).' s.';
        $space = trim(rtrim($context['place'], '.').($context['place'] !== '' && $s['space'] !== '' ? '. ' : '').$s['space']);
        if ($space !== '') $blocks[] = 'Space: '.rtrim($space, '.').'.';
        if ($s['opening_state'] !== '') $blocks[] = 'Opening state at 0.0 s: '.rtrim($s['opening_state'], '.').'. '.self::OPENING_LOCK;
        $shotLines = [];
        foreach ($s['shots'] as $i => $x) {
            $shotLines[] = 'Shot '.($i + 1).' ('.$fmt($x['start']).'-'.$fmt($x['end']).' s): '.rtrim($x['camera'], '.').'. '.rtrim($x['action'], '.').'.'.($i < $n - 1 ? ' Hard cut at '.$fmt($x['end']).' s.' : '');
        }
        $blocks[] = implode("\n", $shotLines);
        $blocks[] = $s['dialogue'] !== []
            ? "Dialogue:\n".implode("\n", array_map(fn ($d) => $fmt($d['start']).'-'.$fmt($d['end'])." s {$d['speaker']}: \"{$d['text']}\"", $s['dialogue']))."\n".self::LIPS
            : self::SILENT;
        if ($light !== '') $blocks[] = $light;
        if ($sound !== '') $blocks[] = $sound;
        if ($s['locks'] !== []) $blocks[] = 'Locks: '.implode(' · ', $s['locks']).'.';

        return [implode("\n\n", $blocks), $refs, $voices, $speakers];
    }

    private static function join(array $items): string
    {
        return count($items) <= 1 ? (string) ($items[0] ?? '') : implode(', ', array_slice($items, 0, -1)).' and '.end($items);
    }
}
