<?php

namespace App\Services\Developer;

/**
 * Checks a segment plan before anything is paid (owner, 2026-12-21): every line fits its time window, windows sit inside
 * one shot and inside the segment, shots run back to back, the prompt and pictures fit the model. Issues block making the
 * clips; warnings are said but do not.
 */
final class LineFit
{
    /**
     * @param  array<int, array<string, mixed>>  $segments  assembled segments (SegmentPlanner::assemble)
     * @param  array<int, string>  $castNames  lower-case names of the cast
     * @param  array<int, string>  $extraKeys
     * @return array{ok: bool, issues: array<int, array{segment: int, code: string, message: string}>, warnings: array<int, array{segment: int, code: string, message: string}>}
     */
    public static function check(array $segments, array $castNames, array $extraKeys = []): array
    {
        $issues = [];
        $warnings = [];
        $add = function (array &$list, int $seg, string $code, string $message) { $list[] = ['segment' => $seg, 'code' => $code, 'message' => "Segment {$seg}: {$message}"]; };

        foreach ($segments as $i => $s) {
            $n = (int) ($s['index'] ?? $i + 1);
            $len = (float) $s['duration'];
            if ($len < SegmentPlanner::MIN_SECONDS || $len > SegmentPlanner::MAX_SECONDS) {
                $add($issues, $n, 'length', "runs {$len} s; a clip is ".SegmentPlanner::MIN_SECONDS.' to '.SegmentPlanner::MAX_SECONDS.' s.');
            }
            if ((float) (int) $len !== $len) $add($issues, $n, 'whole_seconds', "runs {$len} s; give it a whole number of seconds.");

            $shots = (array) $s['shots'];
            if ($shots === []) $add($issues, $n, 'no_shots', 'has no shots.');
            $at = 0.0;
            foreach ($shots as $k => $shot) {
                $label = 'shot '.($k + 1);
                if (abs((float) $shot['start'] - $at) > 0.05) $add($issues, $n, 'shot_gap', "{$label} starts at {$shot['start']} s, not where the last one ended ({$at} s).");
                if ((float) $shot['end'] - (float) $shot['start'] < 1.0) $add($issues, $n, 'shot_short', "{$label} is shorter than 1 s.");
                if (trim((string) $shot['action']) === '') $add($issues, $n, 'shot_empty', "{$label} has no action.");
                $at = (float) $shot['end'];
            }
            if ($shots !== [] && abs($at - $len) > 0.05) $add($issues, $n, 'shot_total', "the shots end at {$at} s but the segment runs {$len} s.");
            if (count($shots) > 6) $add($warnings, $n, 'many_shots', count($shots).' shots in one clip; the model holds 2 to 5 best.');

            $speakers = [];
            $prevEnd = -1.0;
            foreach ((array) $s['dialogue'] as $d) {
                $who = (string) $d['speaker'];
                $start = (float) $d['start'];
                $end = (float) $d['end'];
                $window = $end - $start;
                $words = self::words((string) $d['text']);
                $quote = '"'.mb_strimwidth((string) $d['text'], 0, 40, '…').'"';
                if (! in_array(mb_strtolower($who), $castNames, true)) $add($issues, $n, 'unknown_speaker', "{$who} speaks but is not in the cast.");
                elseif (! in_array(mb_strtolower($who), array_map('mb_strtolower', (array) $s['present']), true)) $add($issues, $n, 'speaker_absent', "{$who} speaks but is not in the segment.");
                if ($words === 0) $add($issues, $n, 'empty_line', "{$who} has an empty line.");
                if ($window <= 0) {
                    $add($issues, $n, 'window', "{$who}'s line {$quote} has no time window.");
                    continue;
                }
                if ($start < 0 || $end > $len + 0.01) $add($issues, $n, 'outside', "{$who}'s line {$quote} ({$start}-{$end} s) runs outside the segment's 0-{$len} s.");
                $rate = $words / $window;
                if ($rate > SegmentPlanner::MAX_WORDS_PER_SECOND) {
                    $need = round($words / 2.5, 1);
                    $add($issues, $n, 'too_fast', "{$who}'s line {$quote} is {$words} words in ".round($window, 1).' s ('.round($rate, 1)." words/s); give it about {$need} s or fewer words.");
                }
                if ($start < $prevEnd - 0.01) $add($issues, $n, 'overlap', "{$who}'s line {$quote} starts before the line before it ends.");
                $prevEnd = max($prevEnd, $end);
                foreach (array_slice($shots, 1) as $shot) {
                    $cut = (float) $shot['start'];
                    if ($cut > $start + 0.05 && $cut < $end - 0.05) $add($issues, $n, 'cut_in_line', "a cut at {$cut} s falls inside {$who}'s line {$quote} ({$start}-{$end} s).");
                }
                if (! in_array(mb_strtolower($who), $speakers, true)) $speakers[] = mb_strtolower($who);
            }
            if (count($speakers) > 4) $add($issues, $n, 'speakers', count($speakers).' speakers; a clip holds up to 4 voices.');

            $narration = trim((string) ($s['narration'] ?? ''));
            if ($narration !== '') {
                $words = self::words($narration);
                $room = max(1.0, $len - 1.0);
                if ($words / $room > SegmentPlanner::MAX_NARRATION_WORDS_PER_SECOND) {
                    $add($issues, $n, 'narration_long', "the narration is {$words} words for {$len} s; keep it under ".(int) floor($room * SegmentPlanner::MAX_NARRATION_WORDS_PER_SECOND).' words or lengthen the segment.');
                }
                if ((array) $s['dialogue'] !== []) $add($warnings, $n, 'narration_and_dialogue', 'has narration and on-screen lines; the narration plays over the clip sound.');
            }

            foreach ((array) $s['present'] as $name) {
                if (! in_array(mb_strtolower($name), $castNames, true)) $add($warnings, $n, 'not_in_cast', "{$name} is not in the cast; the model will invent their look.");
            }
            foreach ((array) $s['extras'] as $key) {
                if (! in_array($key, $extraKeys, true)) $add($warnings, $n, 'unknown_extra', "picture \"{$key}\" was not given; it is left out.");
            }
            if ((array) $s['dialogue'] !== [] && (array) ($s['voice_sample_asset_ids'] ?? []) === []) {
                $add($warnings, $n, 'no_voice_sample', 'not every speaker has a voice sample, so HappyWan picks the voices; they may change from segment to segment.');
            }
            if (mb_strlen((string) $s['motion_prompt']) > SegmentPlanner::MAX_PROMPT) {
                $add($issues, $n, 'prompt_long', 'the prompt is '.mb_strlen((string) $s['motion_prompt']).' characters; the model takes '.SegmentPlanner::MAX_PROMPT.'. Shorten the action or split the segment.');
            }
        }

        return ['ok' => $issues === [], 'issues' => $issues, 'warnings' => $warnings];
    }

    public static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim(preg_replace('/[^\p{L}\p{N}\'’\s-]+/u', ' ', $text)), -1, PREG_SPLIT_NO_EMPTY));
    }
}
