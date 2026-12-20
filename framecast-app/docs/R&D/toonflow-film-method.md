# Toonflow film method: what we borrow (read 2026-12-20)

Repo: github.com/HBAI-Ltd/Toonflow-app, v2.1.0 (2026-12-18), MIT. Read only, not installed (the 2026-10-11 caution stands: unsigned installer, no login).
Sources read: `packages/skills/workflow/references/methods/` (segmentationAndAssembly, shotDesign, actingAndMovement, assetDesign, formatRules/seedance, sound) and `packages/skills/v118workflow/references/knowledge/shotCraft.md`. All in Chinese. We take ideas and rules as text, with attribution; no code.

Why we read it: Monte Cristo ep. 1 scene 1 (video 366) came out with 30 cuts in 3 minutes, two different-looking Edmonds, and a cartoon-style Danglars beside realistic characters.

## The core idea: one generation holds several shots

- **A segment is one generation; a shot is what the viewer sees.** One segment (one prompt, one clip) can hold 2–4 shots, with hard cuts at exact seconds written into the prompt. Splitting a scene's three shots into three clips "costs three restarts, three relights, three face changes".
- **Count segments by the model's limit:** segments = ⌈scene length ÷ model max⌉. Fill each to the limit; the last takes the remainder. Cut only at the limit (70 s at 30 s max = 30 + 30 + 10, not 25 + 25 + 20).
- **Where a segment ends:** after an action lands, after a reply's reaction, at a reveal, or when the goal changes. Never mid-handover.
- **Dialogue:** one speaker per shot. A two-person exchange is shot / reverse shot, written as two camera setups in *one* segment's cut table. The listener is written as "lips closed, only breathing and blinking". Reactions start after the other person begins speaking and before they finish.
- **No first-frame still per segment.** Reference-to-video takes the character and location boards plus text. This is our biggest cost line: about 43 credits of still on every shot.

## Consistency comes from assets, not prompts

- **Character board:** one landscape sheet with a head close-up (neutral, plus a smile with the same teeth and jaw), front, right-side 90° and back full body. Grey seamless background, soft even light, **no rim light** (it leaks into every shot), **hands empty** (a prop born on the board never leaves the hand). Every shot uses the same board version.
- **Location board:** wide 3/4 view, one light source and one shadow direction, one anchor (pillar, lamp), no people. Location references "own the place, not the camera".
- **One source per face.** Long appearance text competes with the reference image and averages it out. The image is the truth; text adds only what this shot needs.
- **Variants only when they change recognition:** costume change, lasting injury, ageing. Record as "before → event → after → for which episodes". For us: sailor Edmond → prisoner → Abbé's pupil → the Count.
- **One-episode characters:** a board only if they appear in 2+ segments; otherwise describe them in text.
- **Two lookalikes:** separate them by build, clothes and position, and say so in both the assets and the prompt.

## Prompt rules worth copying

- Fixed block order: situation → references (each with what it controls and what it doesn't) → shot mode (shots, cut seconds, total) → space map → **opening state** → lens → camera move → **action timeline with seconds** → dialogue (who, time window, exact line) → light → physics → audio → positive locks (10–20 short checkable facts).
- **Opening state at second 0:** everyone already placed, facing and holding what they hold, ending with "all subjects are in place; no one enters after this". Otherwise the model spends the budget on an empty establishing shot and people arrive late.
- **Cuts at absolute seconds,** mid-action. Leave 0.5 s of handle at each end. No "then / next" wording and no dissolves.
- **Verbatim constants:** appearance, space map, lighting, and one voice block per character, pasted word-for-word into every segment. A reworded line means a resample.
- **Line capacity check:** each line's time window must fit how fast it can be spoken (their figure is ≤ 5 Chinese characters a second; for English, about 2.5–3 words a second).
- **Continuity between segments:** each segment is sealed, so never write "continues from the last one". Check the next segment's opening against the previous clip's *actual* last frame on 7 points: position, facing, what's held, action progress, state change, what's known, ongoing sound. Last-frame relay is a fallback for close-shot joins only.

## How it maps to our gaps

| Our gap (video 366) | Toonflow answer |
|---|---|
| 30 cuts, ping-pong dialogue | Segments of 10–30 s on HappyWan (2–30 s), with shot/reverse shot inside one generation |
| Two Edmonds, cartoon Danglars | Board spec + one face source; drop per-shot stills |
| Stills are most of the price | Reference-to-video from boards: no still per shot |
| No series layer | Asset table with variants and episode ranges |
| Prompts carry stale style text | Style comes from reference images; it's never written into video prompts |

## What we would build (needs the owner's OK; feature pause)

1. **A dialogue track from timed lines:** our TTS voices each line and places it at its planned second, giving one audio reference per segment. HappyWan lip-syncs to it, and the prompt's cut table matches the same seconds.
2. **A segment shot type in Classic:** HappyWan reference-to-video with character and location boards, a block-format prompt with a cut table, and 10–30 s length. HappyWan is already in REFERENCE_TIERS and takes audio.
3. **A board spec** for character sheets (as above), plus location boards.
4. Later: an automatic continuity check between segments, comparing the last frame with the next segment's opening state.
