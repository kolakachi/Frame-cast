<?php

namespace App\Services\Generation\Image;

use App\Models\Scene;

/**
 * A scene's own picture prompt: what it shows, without the parts every render adds around it (the project's style card,
 * palette and setting, the frame, a character's description, the cast's sheets). Those are added fresh on each render from
 * what is current; saving them into the scene froze them (2026-12-20: a 3D-era "Lead character ... blue eyes" card and old
 * character descriptions rode along in every regenerated still after the characters changed, and a two-shot's sheet block
 * was appended again on every render).
 */
final class ScenePrompt
{
    /** The start of each block a render appends after the scene's prompt; everything from it on is added, never the scene's. */
    public const ADDED_TAILS = [
        ' This scene features multiple named characters; each must look',
        ' If a person appears in this scene, they must look EXACTLY like this',
    ];

    public const FRAMES = ['Widescreen 16:9 composition', 'Square composition', 'Vertical-video friendly'];

    public static function own(Scene $scene, string $prompt): string
    {
        $p = ' '.trim($prompt);
        foreach (self::ADDED_TAILS as $tail) {
            $at = mb_strpos($p, $tail);
            if ($at !== false) $p = mb_substr($p, 0, $at);
        }
        $brief = is_array($scene->project?->visual_brief) ? $scene->project->visual_brief : [];
        $card = trim((string) ($brief['consistency_card'] ?? ''));
        $reference = trim((string) ($brief['reference_style'] ?? ''));
        $palette = trim((string) ($brief['palette'] ?? ''));
        $setting = trim((string) ($brief['setting'] ?? ''));
        $bits = array_filter([
            $reference !== '' ? "Visual style: {$reference}." : '', $palette !== '' ? "Palette: {$palette}." : '', $setting !== '' ? "Typical setting: {$setting}." : '',
            $reference, $card,
        ]);
        foreach ($bits as $bit) $p = str_replace($bit, '', $p);
        foreach (array_filter([$scene->character_id]) as $id) {
            $c = \App\Models\Character::query()->find($id);
            if (! $c) continue;
            $desc = trim((string) $c->description);
            $p = str_replace('Character: '.$c->name.($desc !== '' ? " — {$desc}" : '').'. ', '', $p);
        }
        foreach (self::FRAMES as $f) {
            $p = str_replace([" {$f}, visually specific, different composition from other scenes in this video, no text overlays.", " {$f}, no text overlays."], '', $p);
        }

        return trim(preg_replace(['/\s{2,}/u', '/\s+([.,;])/u', '/([.,;])\1+/u'], [' ', '$1', '$1'], $p) ?? $p);
    }

    /** A scene with people of its own: their sheets and descriptions say how they look, not the project's style card. */
    public static function hasCast(Scene $scene): bool
    {
        return (bool) $scene->character_id || (is_array($scene->character_ids) && array_filter($scene->character_ids) !== []);
    }
}
