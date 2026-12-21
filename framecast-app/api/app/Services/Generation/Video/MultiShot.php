<?php

namespace App\Services\Generation\Video;

/**
 * A prompt that describes several shots with cuts ("Shot 2 (2-4s)", "hard cuts", two or more time ranges). A still made
 * from it comes out as a storyboard grid, all the shots in one picture, and a clip started from that grid opens on it
 * frozen (owner, 2026-12-21: Desmond's four-shot bridge prompt). Such a clip is made from words (and character sheets)
 * on a model that can, never from a still.
 */
final class MultiShot
{
    public const SINGLE_FRAME = ' One single full-frame picture of the first shot only: never a collage, grid, split screen, panels or storyboard.';

    public static function is(string $prompt): bool
    {
        if (preg_match('/\bshot\s*(?:#\s*)?[2-9]\b/i', $prompt)) return true;
        if (preg_match('/\b(?:hard|smash|jump)\s+cuts?\b|\bcuts?\s+to\b/i', $prompt)) return true;

        return preg_match_all('/\b\d+(?:\.\d+)?\s*(?:s|sec|seconds)?\s*[-–]\s*\d+(?:\.\d+)?\s*(?:s|sec|seconds)\b/i', $prompt) >= 2;
    }
}
