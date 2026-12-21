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
        ' '.self::EXTRAS_WITH_CAST,
        ' '.self::EXTRAS_ONLY,
    ];

    /** For a shot with named characters: everyone else is someone else (2026-12-20: Monte Cristo's boatman came out as Morrel). */
    public const EXTRAS_WITH_CAST = 'Anyone else in the shot (a boatman, sailors, a crowd) is a different person with their own face, age, build and clothes, never a copy of a named character.';

    /** For a shot without named characters in a video that has them: the people here are extras, not the cast. */
    public const EXTRAS_ONLY = 'Every person in this shot is an unnamed extra with their own distinct face, age, build and clothes; none of them is a main character.';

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
            $reference, $card, self::card($scene),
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

    /**
     * The project's style card as a scene may use it. Once the video has named characters, their references say how
     * people look, so the card's "Lead character: ..." lock is dropped (it gave every extra the lead's face); a card
     * sentence naming a look the video's style is not (a 3D-era card in a realistic film) is dropped too.
     */
    public static function card(Scene $scene): string
    {
        $project = $scene->project;
        $brief = is_array($project?->visual_brief) ? $project->visual_brief : [];
        $card = trim((string) ($brief['consistency_card'] ?? ''));
        if ($card === '' || ! $project) return $card;
        if (self::projectHasCast($project)) {
            $card = (string) preg_replace('/\s*\bLead characters?:[^.]*\./iu', '', $card);
        }
        $style = (string) ($scene->visual_style ?: ($project->exists ? StyleLeak::styleOf($project) : $project->default_visual_style));
        $drawn = '/\b(3d|cgi|animated|animation|anime|cartoon|pixar|illustrat\w*|cel-shaded|comic|watercolou?r|painterly)\b/iu';
        $real = '/\b(photo\w*|live-action|realistic|film still|camera)\b/iu';
        $against = in_array($style, StyleLeak::REAL, true) ? $drawn : (in_array($style, StyleLeak::DRAWN, true) ? $real : null);
        if ($against !== null) {
            $sentences = preg_split('/(?<=\.)\s+/u', $card) ?: [$card];
            $card = implode(' ', array_filter($sentences, fn ($x) => ! preg_match($against, $x)));
        }

        return trim($card);
    }

    /** What the render adds about people who are not the scene's named characters. */
    public static function extras(Scene $scene): string
    {
        if (self::hasCast($scene)) return ' '.self::EXTRAS_WITH_CAST;

        return $scene->project && self::projectHasCast($scene->project) ? ' '.self::EXTRAS_ONLY : '';
    }

    public static function projectHasCast(\App\Models\Project $project): bool
    {
        if (! $project->exists) return false;

        return Scene::query()->where('project_id', $project->getKey())
            // No SQL comparison on character_ids: it is a json column, and Postgres has no = or <> for json
            // (2026-12-21: "operator does not exist: json <> unknown" failed project 367's first picture).
            ->where(fn ($q) => $q->whereNotNull('character_id')->orWhereNotNull('character_ids'))
            ->get(['character_id', 'character_ids'])->contains(fn (Scene $s) => self::hasCast($s));
    }

    /** A scene with people of its own: their sheets and descriptions say how they look, not the project's style card. */
    public static function hasCast(Scene $scene): bool
    {
        return (bool) $scene->character_id || (is_array($scene->character_ids) && array_filter($scene->character_ids) !== []);
    }
}
