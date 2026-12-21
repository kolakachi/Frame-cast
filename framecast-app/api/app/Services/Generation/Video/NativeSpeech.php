<?php

namespace App\Services\Generation\Video;

use App\Models\Asset;
use App\Models\Scene;
use App\Services\Projects\PlannedScenes;

/**
 * A spoken line said by the video model itself, in the clip, instead of lip-syncing our voice onto a silent clip
 * afterwards (owner, 2026-12-19: "no need for lip sync, work with HappyWan's voice"). The line goes in the clip's prompt.
 * Its voice is ours by default (the character's line from our voice model, sent as an audio reference, so a character
 * sounds the same in every shot) or the model's own ("model": HappyWan picks a voice). The clip's own sound is then the
 * scene's sound: dialogue, ambience and effects together.
 */
final class NativeSpeech
{
    /** Video models that speak a line themselves and take an audio reference. */
    public const TIERS = ['happywan'];

    public const VOICES = ['ours', 'model'];

    public static function applies(?string $tier): bool
    {
        return in_array((string) $tier, self::TIERS, true);
    }

    /** A scene whose character says its line on screen, made with a model that speaks it. */
    public static function speaks(Scene $scene, ?string $tier): bool
    {
        return self::applies($tier)
            && data_get($scene->voice_settings_json, 'delivery') === 'spoken'
            && trim((string) $scene->script_text) !== '';
    }

    /** Whose voice says the line: ours (default) or the model's. */
    public static function voice(Scene $scene): string
    {
        $v = (string) data_get($scene->voice_settings_json, 'spoken_voice', 'ours');

        return in_array($v, self::VOICES, true) ? $v : 'ours';
    }

    /** A clip long enough to say its line in (the line's time, or the length asked for when longer). */
    public static function clipSeconds(int $asked, string $line): int
    {
        return min(30, max($asked, PlannedScenes::seconds($line)));
    }

    /** A clip that was made speaking its line (lip-syncing it again would only damage it). */
    public static function madeSpeaking(?Asset $clip): bool
    {
        $tags = (array) ($clip?->tags ?? []);

        return in_array('speaks_line', $tags, true) || (bool) array_intersect(self::TIERS, $tags);
    }

    /**
     * The prompt of a clip that says a whole voiceover (several people, each line in its own voice): the prompt names who
     * says what and when; the audio reference is what they say.
     */
    public static function trackPrompt(string $motion): string
    {
        return trim($motion."\n\nThe dialogue is the reference audio, word for word: each line is said on screen by the person the prompt gives it to, lips matching, while everyone else keeps their lips closed. No other speech, no narrator, no background music.");
    }

    /**
     * A voice sample, not dialogue (owner, 2026-12-21): HappyWan re-voices whatever it hears, so one fixed sample of a
     * character's voice, reused in every take, keeps that voice steady; the lines come from the prompt.
     */
    public static function samplePrompt(string $motion, int $speakers = 1): string
    {
        if ($speakers > 1) {
            return trim($motion."\n\nThe reference audios are only samples of the speakers' voices, not dialogue: never say their words. Audio 1 is the voice of the first speaker the prompt names, audio 2 the second, and so on. Each person says only the lines this prompt gives them, word for word, in their own voice from their sample (the same timbre, accent, age and manner), lips matching, while everyone else keeps their lips closed. No other speech, no narrator, no background music.");
        }
        return trim($motion."\n\nThe reference audio is only a sample of the speaker's voice, not dialogue: never say its words. Each person says only the lines this prompt gives them, word for word, in the voice of the reference audio (the same timbre, accent, age and manner), lips matching, while everyone else keeps their lips closed. No other speech, no narrator, no background music.");
    }

    /** The clip's prompt with who says what, word for word. */
    public static function prompt(Scene $scene, string $motion, bool $withOurVoice): string
    {
        $scene->loadMissing('character');
        $who = trim((string) ($scene->character?->name ?? '')) ?: 'The person on screen';
        $line = str_replace('"', "'", trim((string) $scene->script_text));
        $voice = $withOurVoice ? ' in the voice of the reference audio' : '';

        return trim($motion."\n\n".$who.' says this line on screen'.$voice.', lips matching the words, word for word: "'.$line.'". No other speech, no narrator, no background music.');
    }
}
