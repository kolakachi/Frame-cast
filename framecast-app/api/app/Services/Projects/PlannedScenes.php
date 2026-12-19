<?php

namespace App\Services\Projects;

use App\Services\AnimatedShotPlan;
use App\Services\CreditService;
use App\Services\Generation\TTS\RoutingTTSAdapter;
use App\Services\Generation\Video\NativeSpeech;

/**
 * A shot list made as given (owner, 2026-12-18: a drama showrunner writes every shot; the API and MCP take it as is).
 * Each scene keeps its line (said word for word, or silent), its picture, its character, its voice, its clip length and
 * its motion. The quote prices exactly these scenes, and the breakdown creates them instead of asking the AI to split a
 * script.
 *
 * A planned scene: ['line' => string, 'visual' => string, 'label'?, 'duration_seconds'?, 'motion'?, 'character_id'?,
 * 'character_ids'? (the whole cast, main character first, when more than one), 'character_has_photo'?, 'voice'? => ['voice_id' => ..., 'provider' => ...],
 * 'delivery'? => 'spoken' (the character on screen says the line: lip-synced (LipSyncSceneJob), or said in the clip by a
 * model that speaks (NativeSpeech)) | 'narration' (a voiceover), 'spoken_voice'? => 'ours' | 'model' (NativeSpeech)].
 */
final class PlannedScenes
{
    /** About how long a line takes to say (2.5 words a second, a breath after), or 4 s for a silent shot. */
    public static function seconds(string $line): int
    {
        $words = str_word_count($line);
        if ($words === 0) return 4;

        return max(2, min(30, (int) ceil($words / 2.5) + 1));
    }

    /** The clip length a scene asks for: its own, else the project's pacing. */
    public static function clipSeconds(array $scene, ?string $pacing): int
    {
        return isset($scene['duration_seconds']) ? (int) $scene['duration_seconds'] : AnimatedShotPlan::requestSeconds($pacing);
    }

    /**
     * What these scenes cost, as the jobs charge them: the same shape as CreditService::estimateProject. The minimum is
     * the scenes' own price; the maximum held is a tenth more, so a small difference in what a job charges (the first
     * test lost a scene's planned length and its clip cost 10 credits more, 2026-12-18) never strands the last scene.
     */
    public static function estimate(array $scenes, string $visualMode, ?string $tier, ?string $quality, ?string $pacing, ?string $defaultVoiceId, bool $projectCharacter): array
    {
        $images = app(\App\Services\Generation\Image\ImageAdapterFactory::class);
        $tier = $tier ?: 'quick';
        $visualTotal = $voiceTotal = 0;
        $perScene = [];
        foreach ($scenes as $scene) {
            $reference = isset($scene['character_id']) ? ! empty($scene['character_has_photo']) : $projectCharacter;
            // Charged as the image job charges a character still: gpt-image-2 /edits (AI_CHARACTER).
            $still = $reference ? $images->referenceGenerationCost('gpt-image-2') : $images->costFor(null);
            $visual = match ($visualMode) {
                'ai_images', 'ai_broll' => $still,
                'ai_video' => $still + CreditService::animationCost($tier, CreditService::videoQuality($tier, $quality), self::clipSeconds($scene, $pacing)),
                default => CreditService::STOCK,
            };
            $voiceId = (string) ($scene['voice']['voice_id'] ?? $defaultVoiceId ?? '');
            $voice = trim((string) ($scene['line'] ?? '')) === '' ? 0
                : CreditService::ttsCostForEngine(RoutingTTSAdapter::engineFor($voiceId, array_filter(['provider' => $scene['voice']['provider'] ?? null])));
            // A spoken line is lip-synced onto its clip for the clip's length, or the line's when that runs longer. A model
            // that speaks the line itself (HappyWan) says it in the clip, with no lip-sync (NativeSpeech).
            $spoken = $visualMode === 'ai_video' && ($scene['delivery'] ?? 'narration') === 'spoken' && trim((string) ($scene['line'] ?? '')) !== '';
            $lipsync = $spoken && ! NativeSpeech::applies($tier)
                ? \App\Jobs\LipSyncSceneJob::cost(max(self::clipSeconds($scene, $pacing), self::seconds((string) $scene['line'])))
                : 0;
            $visualTotal += $visual + $lipsync;
            $voiceTotal += $voice;
            $perScene[] = ['visual' => $visual, 'voice' => $voice, 'lipsync' => $lipsync] + ($spoken ? ['spoken' => true] : []);
        }
        $fixed = CreditService::SCRIPT + CreditService::BREAKDOWN + CreditService::EXPORT;
        $total = $fixed + $visualTotal + $voiceTotal;
        $n = count($scenes);

        return [
            'animation_clip_seconds' => $visualMode === 'ai_video' ? AnimatedShotPlan::requestSeconds($pacing) : null,
            'scenes_min' => $n,
            'scenes_max' => $n,
            'credits_min' => $total,
            'credits_max' => (int) ceil($total * 1.1),
            'credits_mid' => $total,
            'breakdown' => [
                'script_and_breakdown' => CreditService::SCRIPT + CreditService::BREAKDOWN,
                'visual_per_scene' => $n ? (int) max(array_column($perScene, 'visual')) : 0,
                'character_reference' => $projectCharacter || collect($scenes)->contains(fn ($s) => ! empty($s['character_has_photo'])),
                'voice_per_scene' => $n ? (int) max(array_column($perScene, 'voice')) : 0,
                'export' => CreditService::EXPORT,
                // Lip-sync is its own line, so the total adds up from what is shown (2026-12-19: an agent summed the
                // pictures and voices, found the total 888 credits higher, and nothing said why).
                'lip_sync' => (int) array_sum(array_column($perScene, 'lipsync')),
                'spoken_scenes' => count(array_filter($perScene, fn ($s) => ! empty($s['spoken']))),
                'notes' => array_values(array_filter([
                    array_sum(array_column($perScene, 'lipsync')) > 0
                        ? 'lip_sync: '.count(array_filter($perScene, fn ($s) => $s['lipsync'] > 0)).' spoken lines are lip-synced onto their clips at '.CreditService::VIDEO_LIPSYNC_PER_SECOND.' credits a second. A line with a character is spoken unless the shot says delivery: "narration" (a voiceover, no lip-sync).'
                        : null,
                    NativeSpeech::applies($tier) && collect($perScene)->contains(fn ($s) => ! empty($s['spoken']))
                        ? 'spoken: '.count(array_filter($perScene, fn ($s) => ! empty($s['spoken']))).' lines are said by the character inside the clip itself (no lip-sync, nothing extra). spoken_voice "ours" (default) sends the character\'s voice as the clip\'s audio reference so they sound the same in every shot; "model" lets the video model pick a voice. The clip\'s own sound is the scene\'s sound.'
                        : null,
                    'credits_min = script_and_breakdown + export + every scene\'s visual + voice + lipsync; credits_max holds a tenth more.',
                ])),
                'per_scene' => $perScene,
            ],
        ];
    }

    /**
     * The scene rows the breakdown creates: [scene_type, label, script_text, duration_seconds] like its own, plus the
     * picture, character, voice and the clip's planned length and motion.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(array $scenes): array
    {
        $rows = [];
        foreach (array_values($scenes) as $i => $scene) {
            $line = trim((string) ($scene['line'] ?? ''));
            $rows[] = [
                'scene_type' => 'narration',
                'label' => mb_substr((string) ($scene['label'] ?? '') ?: 'Scene '.($i + 1), 0, 120),
                'script_text' => $line,
                'duration_seconds' => (float) ($scene['duration_seconds'] ?? self::seconds($line)),
                'visual_prompt' => mb_substr((string) ($scene['visual'] ?? ''), 0, 2000),
                'character_id' => isset($scene['character_id']) ? (int) $scene['character_id'] : null,
                'character_ids' => count((array) ($scene['character_ids'] ?? [])) > 1 ? array_map('intval', $scene['character_ids']) : null,
                'voice' => array_filter((is_array($scene['voice'] ?? null) ? $scene['voice'] : []) + ['delivery' => $scene['delivery'] ?? null, 'spoken_voice' => $scene['spoken_voice'] ?? null]) ?: null,
                'planned' => array_filter([
                    'planned_duration' => isset($scene['duration_seconds']) ? (int) $scene['duration_seconds'] : null,
                    'planned_motion' => $scene['motion'] ?? null,
                ], static fn ($v) => $v !== null),
            ];
        }

        return $rows;
    }
}
