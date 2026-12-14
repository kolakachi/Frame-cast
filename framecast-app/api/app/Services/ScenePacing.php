<?php

namespace App\Services;

/**
 * How many scenes a video of a given length should be cut into.
 *
 * Scene count and total duration are INDEPENDENT. A segment's length is driven
 * by its voiceover (RendersExportScenes reads audio duration first), so the
 * finished video is as long as the narration takes to speak — the script's
 * length sets the runtime, not the number of scenes. Splitting the same script
 * into fewer scenes therefore produces the same video with longer scenes, not
 * a shorter one.
 *
 * Plan animated shots around the short generated clip, rather than relying on
 * replay to cover narration. Actual speech may still run longer; the renderer
 * holds the final frame instead of repeating the action.
 */
class ScenePacing
{
    /**
     * Seconds of screen time per scene, by how the visuals are produced.
     *
     * Stills are cheap, so they can cut fast — which also looks better, since
     * a static image outstays its welcome quickly. Animated scenes should fit their short generated clips.
     */
    public const SECONDS_PER_SCENE = [
        'animated'     => 5.0,  // i2v b-roll — 50-125 cr per scene
        'ai_images'    => 5.0,   // generated stills — ~16 cr per scene
        'stock'        => 5.0,   // stock clips — included
        'stock_images' => 5.0,
        'waveform'     => 20.0,  // audiogram: one waveform, no reason to cut
    ];

    public const DEFAULT_SECONDS_PER_SCENE = 5.0;

    /**
     * Upper bound on scenes in one project.
     *
     * Was a flat 20 in the breakdown prompt, which 3-minute videos hit
     * immediately — and at 180s that forced ~9s stills, or worse, the model
     * quietly under-produced (one real 180s project came back with 7 scenes at
     * ~26s each, which does not read as short-form at all).
     */
    public const MAX_SCENES = 30;

    public const MIN_SCENES = 2;

    /**
     * Runaway guard for the breakdown parser — NOT a content limit.
     *
     * Deliberately far above MAX_SCENES. The parser used to slice at a flat 20,
     * which silently DROPPED every scene past the twentieth along with its
     * narration, so a long video lost its ending and nothing said so. A cap
     * here can only ever discard the user's own script, so it sits high enough
     * that real content never reaches it and only a malformed response does.
     */
    public const PARSER_HARD_LIMIT = 60;

    /**
     * Above this, a video needs internal structure rather than one arc.
     *
     * A 3-minute video is not a 60-second video three times over: attention
     * has to be re-won part way through, and 30 scenes of identical length
     * read as a list rather than a story. Below the threshold a single
     * hook-body-CTA arc is the right shape and sectioning would fragment it,
     * so 30/60/90s deliberately get no structural instruction at all.
     */
    public const LONG_FORM_SECONDS = 120;

    /**
     * Structural guidance for long videos; empty for short ones.
     *
     * Pacing variation is already expressible — the breakdown returns a
     * duration_seconds per scene — but nothing asked for it, so long videos
     * came back uniformly paced.
     */
    public static function structureGuidance(int $durationSeconds): string
    {
        if ($durationSeconds < self::LONG_FORM_SECONDS) {
            return '';
        }

        return 'This is a long video, so give it internal structure rather than one flat arc: '
            .'group the scenes into 3-5 distinct sections, and open each section with a spoken '
            .'re-hook — a real sentence of narration, not an empty divider or title card — so a '
            .'viewer arriving mid-way is pulled back in. '
            .'Vary the pace deliberately — set a shorter duration_seconds (3-4s) on hooks, '
            .'turns and recaps, and a longer one (7-9s) where something is being explained. '
            .'Scenes of identical length read as a list rather than a story. '
            .'Close on a single clear takeaway rather than trailing off.';
    }

    /**
     * Spoken words per second, for turning a duration into a word count.
     *
     * ~150 wpm is the usual short-form narration pace and matches what the TTS
     * engines actually produce.
     */
    public const WORDS_PER_SECOND = 2.5;

    /**
     * How many words of narration a video of this length needs.
     *
     * The script prompt only ever said "about N seconds — write only as much
     * narration as fits", and the model did not calibrate: measured on the real
     * pipeline, a 60s target produced 107 words (~43s) and a 180s target
     * produced 142 (~57s). Tripling the runtime added 35 words. Since a
     * segment's length comes from its voiceover, that made a 3-minute project
     * render as a one-minute video however the scenes were cut — no breakdown
     * change could fix it, because there was not enough script to cut up.
     */
    /**
     * The word range a script may land in (owner, 2026-10-28: "we do not need to be precise but we can fall within a
     * timeframe to avoid cutting off what is not meant to be cut off"): a fifth under to a quarter over the target, so
     * a list or a story is finished rather than trimmed or padded to an exact length.
     *
     * @return array{0:int,1:int}
     */
    public static function wordRange(int $durationSeconds): array
    {
        $target = self::targetWords($durationSeconds);

        return [(int) floor($target * 0.8), (int) ceil($target * 1.25)];
    }

    public static function targetWords(int $durationSeconds): int
    {
        return (int) round(max(1, $durationSeconds) * self::WORDS_PER_SECOND);
    }

    /** Scenes to aim for at this length and visual mode. */
    public static function targetScenes(int $durationSeconds, ?string $visualMode, bool $animated = false, ?float $animatedShotSeconds = null, ?float $nicheSeconds = null): int
    {
        $perScene = self::secondsPerScene($visualMode, $animated, $animatedShotSeconds, $nicheSeconds);
        $target   = (int) round(max(1, $durationSeconds) / $perScene);

        return max(self::MIN_SCENES, min(self::MAX_SCENES, $target));
    }

    /**
     * A niche can set its own pace for still scenes (Niche::DEFAULTS seconds: facts cut every 3 s, stories every 5),
     * 2026-10-28. Animated shots follow their clip, and an audiogram keeps its one long waveform.
     */
    public static function secondsPerScene(?string $visualMode, bool $animated = false, ?float $animatedShotSeconds = null, ?float $nicheSeconds = null): float
    {
        if ($animated) {
            return $animatedShotSeconds ?? self::SECONDS_PER_SCENE['animated'];
        }
        if ($nicheSeconds && $visualMode !== 'waveform') {
            return $nicheSeconds;
        }

        return self::SECONDS_PER_SCENE[$visualMode ?? ''] ?? self::DEFAULT_SECONDS_PER_SCENE;
    }

    /**
     * Instruction for the breakdown prompt.
     *
     * Explicit numbers, because "1-20 scenes, fit the duration" left the model
     * to guess: 30s videos averaged 8 scenes and 60s averaged 10.5, so
     * doubling the runtime added only 2.5 scenes and silently stretched each
     * one instead. A stated target with a tolerance removes the guess.
     */
    public static function guidance(int $durationSeconds, ?string $visualMode, bool $animated = false, ?float $animatedShotSeconds = null, ?float $nicheSeconds = null): string
    {
        $target   = self::targetScenes($durationSeconds, $visualMode, $animated, $animatedShotSeconds, $nicheSeconds);
        $perScene = self::secondsPerScene($visualMode, $animated, $animatedShotSeconds, $nicheSeconds);
        $low      = max(self::MIN_SCENES, (int) round($target * 0.8));
        $high     = min(self::MAX_SCENES, (int) round($target * 1.2));

        $note = $animated
            ? ' Each animated shot has about '.$perScene.' seconds of footage. Keep narration concise per shot; split longer explanations across distinct shots without dropping any script. Never assume the animation can loop.'
            : '';

        return sprintf(
            'Aim for about %d scenes (%d-%d is fine), averaging roughly %s seconds of narration each.%s',
            $target,
            $low,
            $high,
            rtrim(rtrim(number_format($perScene, 1), '0'), '.'),
            $note,
        );
    }

    /**
     * For a script used word for word (2026-12-14). Short videos aim at few scenes, and a 15 s script of four lines
     * was squeezed into three: the planner moved a line to the front as a hook and dropped another, and the checker
     * rightly refused the plan three times. A user's own lines keep their order; when there are only a few, each gets
     * its own scene even above the count.
     */
    public static function ownScriptGuidance(string $script, int $durationSeconds, ?string $visualMode, bool $animated = false, ?float $animatedShotSeconds = null, ?float $nicheSeconds = null): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R+/', $script) ?: []), fn ($l) => $l !== ''));
        // Against the target, not the upper bound: told "about 3 (2-4 is fine)", the planner aimed at 3 for four lines.
        $target = self::targetScenes($durationSeconds, $visualMode, $animated, $animatedShotSeconds, $nicheSeconds);
        $note = "This is the user's own script, used word for word: keep its lines in their original order. Never move a line to the front as a hook, never merge lines out of order, and never leave one out.";
        $n = count($lines);
        if ($n >= 2 && $n <= self::MAX_SCENES && $n > $target) {
            $note .= " It has {$n} lines, so give each line its own scene, in order ({$n} scenes), even though that is more than the count above; shorten each scene's duration so the total stays near the target length.";
        }

        return $note;
    }
}
