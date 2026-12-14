<?php
namespace App\Services\Create;

use App\Models\{Asset, BrandKit, VoiceProfile};
use App\Services\Generation\Image\ImageAdapterFactory;
use App\Services\Generation\TTS\TTSAdapter;
use App\Services\Generation\Video\I2VAdapter;
use App\Services\Generation\Visual\VisualProviderAdapter;
use App\Services\Media\StorageService;
use Illuminate\Support\Facades\{Http, Process, Storage};
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Makes one plan item with the app's existing adapters and returns a local
 * file. Pricing and charging are PlanMediaService's job; this only produces.
 */
class PlanMediaExecutor
{
    /** Kinds this executor can make; the catalogue must not offer anything outside it. */
    public const KINDS = ['stock_video', 'stock_image', 'ai_image', 'animate_image', 'voiceover', 'cloned_voiceover', 'music', 'sfx', 'character_poses', 'character_variants', 'talking_shot', 'talking_take', 'brand_kit', 'cutout', 'cutout_video', 'reference_sheet', 'storyboard', 'generated_shot', 'ugc_take'];

    /** @return array{path:string,mime:string,title:string,provider_id:string,note?:string,brand?:array} */
    public function produce(string $kind, string $description, array $ctx, string $dir): array
    {
        if (in_array($kind, ['ai_image', 'animate_image', 'music', 'sfx', 'character_poses', 'character_variants'], true)) $description .= RequirementContract::prompt($ctx['task_requirements'] ?? []);
        $portrait = in_array($ctx['aspect_ratio'] ?? '9:16', ['9:16', '4:5'], true);
        return match ($kind) {
            'stock_video', 'stock_image' => $this->stock($kind, $description, $portrait, $dir),
            'ai_image' => $this->aiImage(self::sharedLook($description, $ctx), $ctx, $dir),
            'animate_image' => $this->animate($description, $ctx, $dir),
            'voiceover', 'cloned_voiceover' => $this->voice($kind, $ctx, $dir),
            'library_music' => $this->music($description, $ctx, $dir),
            'music' => $this->generatedMusic($description, $ctx, $dir),
            'sfx' => $this->soundSheet($description, $dir),
            'character_poses' => $this->characterMaster($description, $ctx, $dir),
            'character_variants' => $this->characterVariants($description, $ctx, $dir),
            'talking_shot' => $this->talkingShot($ctx, $dir),
            'talking_take' => $this->talkingShot($ctx, $dir, true),
            'brand_kit' => $this->brand($ctx, $dir),
            'cutout' => $this->cutout($description, $ctx, $dir),
            'cutout_video' => $this->cutoutVideo($description, $ctx, $dir),
            'reference_sheet' => $this->referenceSheet($description, $ctx, $dir),
            'storyboard' => $this->storyboard($description, $ctx, $dir),
            // Generated shots and takes run as provider jobs started and collected separately (startJob, pollJob, finishGenerated).
            default => throw new RuntimeException('This plan item cannot be made here.'),
        };
    }

    /** An image this run has (an upload, an edited file or one bought this run), cut out of its background. */
    private function cutout(string $description, array $ctx, string $dir): array
    {
        $name = rtrim((string) (preg_split('/\s+/', trim($description))[0] ?? ''), ':,.;');
        // A named file of the run, else the image bought just before it in this plan (a stock or generated image).
        $file = self::namedFile($description, (array) ($ctx['cutout_files'] ?? [])) ?? ($ctx['cutout_latest'] ?? null);
        if (! $file || ! is_file($file['path'])) throw new \InvalidArgumentException('Name the image to cut out by its file name (one this run has), or buy the image earlier in the plan: '.mb_substr($name, 0, 80));
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['path']);
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) throw new \InvalidArgumentException('Only a PNG, JPEG or WebP image can be cut out.');
        $cut = $this->replicate('851-labs/background-remover', ['image' => $this->replicateUpload((string) file_get_contents($file['path']), $mime), 'format' => 'png', 'background_type' => 'rgba']);
        $path = $this->fetch($cut, $dir.'/cutout.png');
        // A cut-out that removed nothing is not a cut-out: it fails, so it is not charged (fair credits 1.4).
        if (TemplateCutout::removedNothing((string) file_get_contents($path))) throw new RuntimeException('Nothing could be cut out of '.mb_substr(basename((string) ($file['title'] ?? '') ?: $name), 0, 80).': the picture came back whole, so it was not used or charged.');
        return ['path' => $path, 'mime' => 'image/png', 'title' => 'Cut out · '.mb_substr((string) (($file['title'] ?? '') ?: $name), 0, 60), 'provider_id' => 'cutout-'.Str::uuid(), 'extra' => []];
    }

    /**
     * The run's file a cut-out description names: by its stored name or its title, anywhere in the description, the
     * longest match first; null when it names none (the cut-out then takes the image bought just before it). Fair
     * credits 1.6 (2026-10-20): only the first word was compared, so "Beats Solo 4 - Wireless….jpg" matched nothing
     * and storyboard panel 1 was cut out instead of the headphones.
     */
    public static function namedFile(string $description, array $files): ?array
    {
        $text = mb_strtolower($description); $first = mb_strtolower(rtrim((string) (preg_split('/\s+/', trim($description))[0] ?? ''), ':,.;'));
        $best = null; $len = 0;
        foreach ($files as $f) foreach ([(string) ($f['name'] ?? ''), (string) ($f['title'] ?? '')] as $label) {
            $l = mb_strtolower(trim($label)); $stem = (string) preg_replace('/\.[a-z0-9]{2,4}$/', '', $l);
            foreach (array_unique([$l, $stem]) as $want) if (mb_strlen($want) >= 3 && ($want === $first || str_contains($text, $want)) && mb_strlen($want) > $len) { $best = $f; $len = mb_strlen($want); }
        }
        return $best;
    }

    /** A photo's background removed, as PNG bytes (TemplateCutout: a product photo for a template's cut-out slot). */
    public function cutoutBytes(string $bytes, string $mime): string
    {
        $dir = sys_get_temp_dir().'/cutout-'.Str::uuid();
        @mkdir($dir, 0700, true);
        try {
            $cut = $this->replicate('851-labs/background-remover', ['image' => $this->replicateUpload($bytes, $mime), 'format' => 'png', 'background_type' => 'rgba']);
            return (string) file_get_contents($this->fetch($cut, $dir.'/cutout.png'));
        } finally {
            @unlink($dir.'/cutout.png'); @rmdir($dir);
        }
    }

    /**
     * A person cut out of a video (2026-10-09): Robust Video Matting returns the person's mask frame by frame; it is
     * merged with the original as the alpha of a VP9 WebM, which the render keeps see-through (tested: the background
     * shows through). The sound travels with it, so a talking take stays one clip.
     */
    private function cutoutVideo(string $description, array $ctx, string $dir): array
    {
        $name = rtrim((string) (preg_split('/\s+/', trim($description))[0] ?? ''), ':,.;');
        $file = self::namedFile($description, (array) ($ctx['cutout_files'] ?? [])) ?? ($ctx['cutout_latest_video'] ?? null);
        if (! $file || ! is_file($file['path'])) throw new \InvalidArgumentException('Name the video to cut out by its file name (one this run has), or buy the take or clip earlier in the plan: '.mb_substr($name, 0, 80));
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['path']);
        if (! in_array($mime, ['video/mp4', 'video/quicktime', 'video/webm'], true)) throw new \InvalidArgumentException('Only an MP4, MOV or WebM video can be cut out.');
        $seconds = (float) trim((string) \Illuminate\Support\Facades\Process::timeout(30)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $file['path']])->output());
        if ($seconds <= 0 || $seconds > 60) throw new \InvalidArgumentException('A video cutout takes a clip of up to 60 seconds.');
        $mask = $this->replicate('arielreplicate/robust_video_matting', ['input_video' => $this->replicateUpload((string) file_get_contents($file['path']), $mime), 'output_type' => 'alpha-mask'], 600);
        $maskPath = $this->fetch($mask, $dir.'/mask.mp4');
        $out = $dir.'/cutout.webm';
        // At most 720 px tall: the renderer hands each see-through frame to the page as a full PNG, and about 400 MB of
        // them stalls the capture (a 720x1280 cutout froze at frame ~550 of 720, 2026-10-09); a presenter never needs more.
        $r = \Illuminate\Support\Facades\Process::timeout(600)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $file['path'], '-i', $maskPath,
            '-filter_complex', "[1:v][0:v]scale2ref[m][v];[m]format=gray[g];[v][g]alphamerge,scale=-2:'min(720,ih)',format=yuva420p[o]", '-map', '[o]', '-map', '0:a?',
            '-c:v', 'libvpx-vp9', '-pix_fmt', 'yuva420p', '-b:v', '0', '-crf', '30', '-auto-alt-ref', '0', '-row-mt', '1', '-c:a', 'libopus', '-b:a', '128k', '-shortest', $out]);
        if (! $r->successful() || ! is_file($out) || filesize($out) < 1000) throw new RuntimeException('The cut-out video could not be made: '.mb_substr($r->errorOutput(), 0, 160));
        return ['path' => $out, 'mime' => 'video/webm', 'title' => 'Cut out · '.mb_substr($name, 0, 60), 'provider_id' => 'cutout-video-'.Str::uuid(), 'extra' => []];
    }

    private function stock(string $kind, string $q, bool $portrait, string $dir): array
    {
        $m = app(VisualProviderAdapter::class)->match(self::searchTerms($q), $portrait ? 'portrait' : 'landscape', $kind === 'stock_video' ? 'stock_clip' : 'image_montage');
        if (($m['provider_key'] ?? '') === 'placeholder' || empty($m['asset_url'])) throw new RuntimeException('No stock match was found for this item.');
        $video = $kind === 'stock_video';
        $path = $this->fetch((string) $m['asset_url'], $dir.'/stock.'.($video ? 'mp4' : 'jpg'));
        return ['path' => $path, 'mime' => $video ? 'video/mp4' : 'image/jpeg', 'title' => 'Stock · '.Str::limit($q, 60, '…'),
            'provider_id' => substr(($m['provider_key'] ?? 'stock').'-'.($m['provider_asset_id'] ?? Str::uuid()), 0, 150)];
    }

    /** Stock search works on a few subject words, not a shot description. */
    public static function searchTerms(string $q): string
    {
        $skip = ['vertical', 'horizontal', 'portrait', 'landscape', 'slow', 'motion', 'slowmotion', 'fast', 'shot', 'footage', 'clip', 'video', 'photo', 'image', 'stock', 'licensed',
            'background', 'close', 'closeup', 'up', 'macro', 'dark', 'bright', 'moody', 'cinematic', 'aerial', 'wide', 'tight', 'the', 'a', 'an', 'of', 'with', 'over', 'on', 'in', 'and', 'for', 'at', 'to', 'into', 'from', 'being', 'its', 'their', 'our'];
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q)), fn ($w) => $w !== '' && ! in_array($w, $skip, true)));
        return implode(' ', array_slice($words, 0, 4)) ?: Str::limit($q, 60, '');
    }

    /** Every generated picture in a video carries the plan's one style line, so they read as one campaign (RD-19). */
    public static function sharedLook(string $description, array $ctx): string
    {
        $style = trim((string) ($ctx['image_style'] ?? ''));
        return $style === '' ? $description : rtrim($description).' Shared look of every picture in this video: '.rtrim($style, '. ').'.';
    }

    private function aiImage(string $prompt, array $ctx, string $dir): array
    {
        $r = app(ImageAdapterFactory::class)->resolve(null)->generate($prompt, 'cinematic', $ctx['aspect_ratio'] ?? '9:16');
        $path = $dir.'/image.png';
        if (! empty($r['image_b64'])) file_put_contents($path, base64_decode($r['image_b64']));
        elseif (! empty($r['image_url'])) $this->fetch((string) $r['image_url'], $path);
        else throw new RuntimeException('The image model returned nothing.');
        return ['path' => $path, 'mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($path), 'title' => 'AI image · '.Str::limit($prompt, 60, '…'), 'provider_id' => 'img-'.Str::uuid()];
    }

    public static function animationSource(array $ctx): ?string
    {
        if (($ctx['animation_subject'] ?? '') !== 'approved_character') return collect($ctx['source_images'] ?? [])->first();
        $files = $ctx['approved_character_files'] ?? [];
        if (count($files) !== 1) throw new RuntimeException('Character animation requires exactly one approved master.');
        app(InputSnapshotService::class)->verify($files);
        return app(\App\Services\Create\CreateStorage::class)->path($files[0]['storage_path']);
    }

    /** Character motion uses the verified approved master; generic motion uses a source photo. */
    private function animate(string $prompt, array $ctx, string $dir): array
    {
        $photo = self::animationSource($ctx);
        if (! $photo) throw new RuntimeException('Animation needs a photo you supplied. Attach one and plan again.');
        // Replicate accepts small inline images; keep the still under 1 MB.
        $small = $dir.'/still.jpg';
        $p = Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $photo, '-vf', 'scale=min(1024\,iw):-2', '-q:v', '5', $small]);
        if (! $p->successful() || filesize($small) > 1_000_000) throw new RuntimeException('The photo could not be prepared for animation.');
        $r = app(I2VAdapter::class)->animate('data:image/jpeg;base64,'.base64_encode(file_get_contents($small)), $prompt, 'quick', 5, ['resolution' => '480p']);
        if (empty($r['video_url'])) throw new RuntimeException('The animation model returned nothing.');
        return ['path' => $this->fetch((string) $r['video_url'], $dir.'/motion.mp4'), 'mime' => 'video/mp4', 'title' => 'Animation · '.Str::limit($prompt, 60, '…'), 'provider_id' => 'i2v-'.Str::uuid()];
    }

    /** Narrates the approved on-screen lines; the plan never invents spoken claims. */
    private function voice(string $kind, array $ctx, string $dir): array
    {
        // The approved script, or the approved on-screen lines when there is no script.
        $lines = ! empty($ctx['narration']) ? $ctx['narration'] : ($ctx['approved_copy'] ?? []);
        $text = trim(implode(' ', array_map(fn ($l) => preg_match('/[.!?…]$/u', trim((string) $l)) ? trim((string) $l) : trim((string) $l).'.', $lines)));
        if ($text === '') throw new RuntimeException('Narration needs approved lines. Add the exact words to say and plan again.');
        $text = self::pronounce($text, (int) $ctx['workspace_id']);
        $opts = ['provider' => 'gemini'];
        $voice = \App\Services\Generation\TTS\GeminiVoices::resolve($ctx['voice'] ?? null);
        if ($kind === 'cloned_voiceover' || ($ctx['voice'] ?? null) === 'clone') {
            $profile = VoiceProfile::where('workspace_id', $ctx['workspace_id'])->where('is_cloned', true)->latest('id')->first();
            $sample = $profile?->source_asset_id ? Asset::find($profile->source_asset_id) : null;
            if (! $profile || ! $sample?->storage_url) throw new RuntimeException('No cloned voice is ready in this workspace.');
            $opts = ['provider' => 'clone', 'clone_audio_url' => app(StorageService::class)->url((string) $sample->storage_url)];
            $voice = (string) $profile->provider_voice_key;
        }
        $r = app(TTSAdapter::class)->synthesize(Str::limit($text, 600, ''), $ctx['language'] ?? 'en', $voice, 1.0, $opts);
        if (empty($r['audio_url'])) throw new RuntimeException('The voice model returned nothing.');
        $path = $this->fetch((string) $r['audio_url'], $dir.'/voice.audio');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! in_array($mime, ['audio/mpeg', 'audio/wav', 'audio/x-wav'], true)) {
            $wav = $dir.'/voice.wav';
            if (! Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $path, $wav])->successful()) throw new RuntimeException('The narration could not be converted.');
            [$path, $mime] = [$wav, 'audio/x-wav'];
        }
        return ['path' => $path, 'mime' => $mime, 'title' => 'Narration · '.Str::limit($text, 60, '…'), 'provider_id' => 'tts-'.Str::uuid()];
    }

    /** An original instrumental bed from ElevenLabs Music, one second longer than the video. */
    private function generatedMusic(string $description, array $ctx, string $dir): array
    {
        $seconds = max(5, (int) ($ctx['duration_seconds'] ?? 15)) + 1;
        $url = $this->replicate('elevenlabs/music', ['prompt' => Str::limit('Instrumental background music for a short video: '.$description.'. No vocals, steady energy, clean ending.', 900, ''),
            'music_length_ms' => $seconds * 1000, 'force_instrumental' => true, 'output_format' => 'mp3_high_quality']);
        $path = self::fillMusic($this->fetch($url, $dir.'/music.mp3'), $seconds, $dir);
        return ['path' => $path, 'mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($path), 'title' => 'Music · '.Str::limit($description, 60, '…'), 'provider_id' => 'music-'.Str::uuid()];
    }

    public static function characterTreatment(string $style): string
    {
        return trim($style) !== ''
            ? 'Keep the reference character recognisable: identity, distinctive features and outfit. Redraw the character itself in this requested treatment: '.$style.'. This changes the rendering and texture, not the identity. Do not return the original photo with a dotted overlay or place the treatment only on the background.'
            : 'Same character exactly: same body shape, colours, face, details and texture.';
    }

    public const DEFAULT_POSES = ['talking, mid-sentence, friendly', 'waving hello', 'pointing to one side', 'surprised', 'thumbs up'];

    public static function requestedPoses(string $description): array
    {
        [, $list] = array_pad(explode(':', $description, 2), 2, '');
        return array_values(array_slice(array_filter(array_map('trim', preg_split('/[,;\n]+/', $list))), 0, 5)) ?: self::DEFAULT_POSES;
    }

    /** One style decision, one image. The storyboard reuses it until the user approves. */
    private function characterMaster(string $description, array $ctx, string $dir): array
    {
        [$who] = explode(':', $description, 2);
        $bust = (bool) preg_match('/\b(bust|shoulders up|head and shoulders|chest up|presenter)\b/i', $description);
        $framing = $bust ? 'Bust shot from the chest up, front view, head and shoulders filling the frame' : 'Full body, front view';
        $refs = []; $name = 'Character';
        $saved = \App\Models\Character::where('workspace_id', $ctx['workspace_id'])->where('status', '!=', 'archived')->get()
            ->first(fn ($c) => $c->name && str_contains(mb_strtolower($description), mb_strtolower($c->name)));
        $refAsset = $saved ? Asset::where('workspace_id', $ctx['workspace_id'])->where('status', '!=', 'archived')->find($saved->reference_asset_id ?: $saved->preview_asset_id) : null;
        if ($refAsset?->storage_url) {
            $refs[] = $this->replicateUpload((string) app(StorageService::class)->get((string) $refAsset->storage_url), $refAsset->mime_type ?: 'image/png');
            $name = $saved->name;
        } elseif ($photo = collect($ctx['source_images'] ?? [])->first()) {
            $refs[] = $this->replicateUpload((string) file_get_contents($photo), (new \finfo(FILEINFO_MIME_TYPE))->file($photo));
            $name = 'Your character';
        }
        $hasIdentity = count($refs) > 0;
        foreach (array_slice($ctx['character_style_images'] ?? [], 0, 3) as $image) {
            $refs[] = $this->replicateUpload((string) file_get_contents($image), (new \finfo(FILEINFO_MIME_TYPE))->file($image));
        }
        $style = trim((string) ($ctx['character_style'] ?? ''));
        $roles = $hasIdentity
            ? 'Image 1 supplies identity only: preserve its recognisable face, hair and outfit. Any later images are STYLE REFERENCES ONLY: match their character proportions, surface treatment, dot scale, shading and edge language, not their person, mascot, text or branding. '
            : 'Create the original character described below. All supplied images are STYLE REFERENCES ONLY: borrow their rendering treatment, not their character identity, text or branding. ';
        $treatment = $hasIdentity ? self::characterTreatment($style) : 'Use this rendering treatment for the original character: '.($style ?: 'the visual treatment in the style references').'.';
        $prompt = $roles.'Character: '.trim($who).'. '.$treatment.' '.$framing.'. Neutral friendly expression, one character only, plain flat cream background, no contact sheet. Establish ONE consistent master design; do not blend photographic, cartoon and comic treatments.';
        $r = app(\App\Services\Generation\Image\NanoBananaProImageAdapter::class)->generate($prompt, $style ?: '3d', '1:1', ['reference_image_urls' => $refs]);
        $src = $r['image_url'] ?? $this->replicateUpload(base64_decode((string) ($r['image_b64'] ?? '')), 'image/png');
        $cut = $this->replicate('851-labs/background-remover', ['image' => $src, 'format' => 'png', 'background_type' => 'rgba']);
        return ['path' => $this->fetch($cut, $dir.'/master.png'), 'mime' => 'image/png', 'title' => $name.' · character preview',
            'provider_id' => 'master-'.Str::uuid(), 'extra' => [], 'poses' => ['approved design preview'], 'character_contract' => CharacterApproval::CONTRACT];
    }

    /** Every pose starts from the exact approved stylized master, never the original photograph or a preceding pose. */
    private function characterVariants(string $description, array $ctx, string $dir): array
    {
        $master = $ctx['approved_character_files'][0] ?? null;
        if (! $master) throw new RuntimeException('Approve the character preview before generating poses.');
        app(InputSnapshotService::class)->verify([$master]);
        $refUrl = $this->replicateUpload(app(\App\Services\Create\CreateStorage::class)->get($master['storage_path']), $master['mime_type']);
        $files = []; $poses = self::requestedPoses($description);
        foreach ($poses as $i => $pose) {
            $prompt = 'Edit the approved character in image 1 into this pose/expression: '.$pose.'. Keep the EXACT same character design: face, eye/head proportions, hair, outfit, body proportions, crop, palette, lighting, shading, halftone/dither dot scale and edge treatment. Change only pose/expression. Do not restyle or return a photographic alternative. One character, plain flat cream background.';
            $r = app(\App\Services\Generation\Image\NanoBananaProImageAdapter::class)->generate($prompt, 'approved character design', '1:1', ['reference_image_url' => $refUrl]);
            $src = $r['image_url'] ?? $this->replicateUpload(base64_decode((string) ($r['image_b64'] ?? '')), 'image/png');
            $cut = $this->replicate('851-labs/background-remover', ['image' => $src, 'format' => 'png', 'background_type' => 'rgba']);
            $files[] = ['path' => $this->fetch($cut, $dir.'/pose-'.$i.'.png'), 'title' => 'Character · '.Str::limit($pose, 40, '…'), 'pose' => $pose];
        }
        return ['path' => $files[0]['path'], 'mime' => 'image/png', 'title' => $files[0]['title'], 'provider_id' => 'poses-'.Str::uuid(),
            'extra' => array_slice($files, 1), 'poses' => $poses, 'character_contract' => CharacterApproval::CONTRACT, 'master_sha256' => $master['sha256']];
    }

    /**
     * The character lip-syncing the first narration line, for the hook: its talking
     * pose plus that line cut from the bought narration (so the clip and the voice
     * share one timeline), through the workspace's lipsync engine (VEED Fabric).
     */
    private function talkingShot(array $ctx, string $dir, bool $whole = false): array
    {
        // The take speaks the whole narration (at most 15 s, the catalogue price); the shot speaks the first line.
        $line = $whole ? trim(implode(' ', array_map('strval', (array) ($ctx['narration'] ?? [])))) : trim((string) (($ctx['narration'] ?? [])[0] ?? ''));
        if ($line === '' || empty($ctx['plan_id'])) throw new RuntimeException('A talking shot needs a narration script.');
        $item = fn (array $kinds) => \Illuminate\Support\Facades\DB::table('create_plan_media')->where('plan_id', $ctx['plan_id'])->whereIn('kind', $kinds)->where('status', 'succeeded')->first();
        $route = $ctx['talking_route'] ?? TalkingPresenter::route($whole ? 'talking_take' : 'talking_shot', $ctx['voice'] ?? null, (int) ($ctx['duration_seconds'] ?? 15));
        $native = ($route['speech_mode'] ?? null) === 'native';
        $poses = ! empty($ctx['approved_character_media_id']) ? \Illuminate\Support\Facades\DB::table('create_plan_media')->where('plan_id', $ctx['plan_id'])->where('id', $ctx['approved_character_media_id'])->where('status', 'succeeded')->first() : null; $voice = $native ? null : $item(($ctx['voice'] ?? null) === 'clone' ? ['cloned_voiceover'] : ['voiceover', 'cloned_voiceover']);
        if (! $poses || (! $native && ! $voice)) throw new RuntimeException('A talking shot needs the character poses and the narration first.');
        $p = json_decode((string) $poses->record_json, true) ?: []; $v = json_decode((string) $voice?->record_json, true) ?: [];
        $files = array_values(array_filter([$p['file'] ?? null, ...(array) ($p['more_files'] ?? [])]));
        if (! $files || (! $native && empty($v['file']))) throw new RuntimeException('The character poses or the narration are missing.');
        $i = 0; foreach ((array) ($p['poses'] ?? []) as $k => $name) if (preg_match('/talk|speak|say/i', (string) $name) && isset($files[$k])) { $i = $k; break; }
        $storage = app(StorageService::class);
        $read = function (array $f) use ($storage): array {
            $a = Asset::find((int) ($f['asset_id'] ?? 0));
            $bytes = $a?->storage_url ? $storage->get((string) $a->storage_url) : null;
            if (! is_string($bytes) || $bytes === '') throw new RuntimeException('A bought file could not be read.');
            return [$bytes, (string) ($a->mime_type ?: 'application/octet-stream')];
        };
        if (! empty($ctx['approved_character_files'])) {
            $frozen = collect($ctx['approved_character_files'])->firstWhere('asset_id', $files[$i]['asset_id']);
            if (! $frozen) throw new RuntimeException('The talking pose is not one of the approved images.');
            app(InputSnapshotService::class)->verify([$frozen]);
            $image = app(\App\Services\Create\CreateStorage::class)->get($frozen['storage_path']); $imageMime = $frozen['mime_type'];
        } else [$image, $imageMime] = $read($files[$i]);
        if ($native) return $this->nativeTalking($line, $image, $imageMime, $ctx, $route, $dir, $whole);
        [$audio, $audioMime] = $read($v['file']);
        $narration = $dir.'/narration.'.(str_contains($audioMime, 'mpeg') || str_contains($audioMime, 'mp3') ? 'mp3' : 'wav');
        file_put_contents($narration, $audio);
        $end = $whole ? min((float) ($route['seconds'] ?? 15), max(1.5, round((float) trim(Process::timeout(20)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $narration])->output()), 2))) : $this->firstLineEnd($narration, $audioMime, $line);
        Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $narration, '-t', (string) $end, '-c:a', 'pcm_s16le', $dir.'/line.wav']);
        if (! is_file($dir.'/line.wav')) throw new RuntimeException('The first line could not be cut from the narration.');
        if (($route['speech_mode'] ?? null) === 'cloned_motion') return $this->clonedMotion($line, $image, $imageMime, $dir.'/line.wav', $end, $ctx, $route, $dir, $whole);
        $adapter = app(\App\Services\Generation\Video\ReplicateFabricAdapter::class);
        $id = $adapter->start($this->replicateUpload($image, $imageMime), $this->replicateUpload((string) file_get_contents($dir.'/line.wav'), 'audio/wav'), null);
        // Measured: a 3 s shot returns in about a minute; a 15 s take in five to ten.
        $url = $adapter->pollUntilDone($id, $whole ? 840 : 330);
        if (! $url) throw new RuntimeException(($whole ? 'The talking take' : 'The talking shot').' took too long to make.');
        $path = $this->fetch($url, $dir.'/talking.mp4');
        return ['path' => $path, 'mime' => 'video/mp4', 'title' => ($whole ? 'Talking take · ' : 'Talking shot · ').Str::limit($line, 40, '…'), 'provider_id' => 'talk-'.preg_replace('/[^a-zA-Z0-9_-]/', '', $id), 'line' => $line, 'seconds' => $end];
    }

    /**
     * The approved character speaking the user's cloned voice while acting the planned moves (a wave, a lean):
     * Seedance 2.5 lip-syncs [Image1] to [Audio1], then the exact voice file replaces the model's sound, so the
     * words are the user's own (TalkingPresenter::route, owner 2026-11-21).
     */
    private function clonedMotion(string $line, string $image, string $mime, string $voicePath, float $voiceSeconds, array $ctx, array $route, string $dir, bool $whole): array
    {
        $seconds = max(4, min((int) ($route['seconds'] ?? 15), (int) ceil($voiceSeconds + 0.3)));
        $prompt = 'Animate the character in [Image1] as a presenter speaking to camera. Preserve its identity, styling, texture and clothing exactly. '
            .'One continuous performance with the body moves and expressions asked for below, natural and clearly visible. '
            .'No other people, no subtitles, logos, music or on-screen text.'.RequirementContract::prompt($ctx['task_requirements'] ?? []);
        $adapter = app(\App\Services\Generation\Video\ReplicateI2VAdapter::class);
        $options = ['reference_image_urls' => [$this->replicateUpload($image, $mime)], 'reference_audio_url' => $this->replicateUpload((string) file_get_contents($voicePath), 'audio/wav'),
            'aspect_ratio' => $ctx['aspect_ratio'] ?? '9:16', 'resolution' => '720p', 'with_sound' => true];
        try {
            $url = (string) $adapter->animate('', $prompt, 'seedance_25', $seconds, $options)['video_url'];
        } catch (\App\Services\Generation\Video\PredictionStillRunning $e) {
            $url = null; $until = time() + 600;
            while (! $url && time() < $until) $url = $adapter->pollExisting($e->predictionId);
            if (! $url) throw new RuntimeException('The talking take took too long to make.');
        }
        $raw = $this->fetch($url, $dir.'/motion.mp4');
        // Seedance speaks the words at its own pace, so its lips do not follow the voice file (owner, 2026-11-21: "not in
        // sync"). The exact voice, padded with silence to the clip, is lip-synced onto its mouth (Sync Lipsync-2-Pro, as
        // the UGC takes do); the moves and the rest of the picture stay as made.
        $clipSeconds = (float) trim(Process::timeout(20)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $raw])->output()) ?: (float) $seconds;
        $padded = $dir.'/voice-padded.wav';
        Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $voicePath, '-af', 'apad', '-t', sprintf('%.2f', $clipSeconds), '-c:a', 'pcm_s16le', $padded]);
        $video = $raw;
        try {
            if (! is_file($padded)) throw new RuntimeException('The voice could not be padded to the clip.');
            $video = app(\App\Services\Generation\Video\ReplicateLipsyncAdapter::class)->sync($raw, $padded, 600);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('create: cloned-motion lip-sync failed; the voice is laid on unsynced', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }
        // The user's own voice, not the model's re-voicing.
        $out = $dir.'/talking.mp4';
        $mux = Process::timeout(120)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $video, '-i', is_file($padded) ? $padded : $voicePath, '-map', '0:v:0', '-map', '1:a:0', '-c:v', 'copy', '-c:a', 'aac', '-b:a', '192k', '-af', 'apad', '-shortest', $out]);
        if (! $mux->successful() || ! is_file($out)) throw new RuntimeException('The cloned voice could not be laid on the talking take.');
        $length = (float) trim(Process::timeout(20)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $out])->output());
        return ['path' => $out, 'mime' => 'video/mp4', 'title' => ($whole ? 'Talking take · ' : 'Talking shot · ').Str::limit($line, 40, '…'),
            'provider_id' => 'motion-'.Str::uuid(), 'line' => $line, 'seconds' => $length ?: (float) $seconds, 'speech_mode' => 'cloned_motion', 'engine' => 'seedance25'];
    }

    private function nativeTalking(string $line, string $image, string $mime, array $ctx, array $route, string $dir, bool $whole): array
    {
        $adapter = app(\App\Services\Generation\Video\ReplicateVeoAdapter::class);
        $spoken = self::pronounce($line, (int) $ctx['workspace_id']);
        $prompt = 'Animate the supplied character as a talking presenter. Preserve its identity, styling, texture and clothing, including halftone or illustration treatment if present. '
            .'One continuous performance, natural gestures, clear synchronized native speech. Speak only this approved script in '.($ctx['language'] ?? 'en').': '
            .json_encode($spoken, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            .'. Complete every word. No additional dialogue, music, subtitles, logos or on-screen text. Keep the character clearly framed.';
        $prompt .= RequirementContract::prompt($ctx['task_requirements'] ?? []);
        $id = $adapter->start($prompt, $route['seconds'], $this->replicateUpload($image, $mime), $route['engine'], [], null, '720p', [], $ctx['aspect_ratio'] ?? '9:16');
        $url = $adapter->pollUntilDone($id, 840);
        if (! $url) throw new RuntimeException('The native talking video did not finish.');
        $path = $this->fetch($url, $dir.'/talking.mp4');
        $probe = Process::timeout(30)->run(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type:format=duration', '-of', 'json', $path]);
        $meta = json_decode($probe->output(), true) ?: [];
        if (! $probe->successful() || ! collect($meta['streams'] ?? [])->contains('codec_type', 'audio')
            || ! collect($meta['streams'] ?? [])->contains('codec_type', 'video')) throw new RuntimeException('The native talking result is missing its video or audio track.');
        return ['path' => $path, 'mime' => 'video/mp4', 'title' => ($whole ? 'Talking take · ' : 'Talking shot · ').Str::limit($line, 40, '…'),
            'provider_id' => $id, 'line' => $line, 'seconds' => (float) ($meta['format']['duration'] ?? 0), 'speech_mode' => 'native', 'engine' => $route['engine']];
    }

    /** Where the first script line ends in the narration, from word timings; a sensible length when unsure. */
    public function firstLineEnd(string $path, string $mime, string $line): float
    {
        $norm = fn ($t) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $t));
        $tokens = array_values(array_filter(array_map($norm, preg_split('/\s+/', $line))));
        $end = null;
        try {
            $r = app(\App\Services\Media\MediaTranscriptionService::class)->transcribeLocalMediaWithTimestamps($path, $mime);
            $words = ($r['provider_key'] ?? '') === 'local_fallback' ? [] : (array) ($r['words'] ?? []);
            $j = 0; $matched = 0;
            foreach ($words as $w) {
                if ($j < count($tokens) && $norm($w['text'] ?? '') === $tokens[$j]) { $j++; $matched++; $end = (float) ($w['end'] ?? 0); if ($j === count($tokens)) break; }
            }
            if ($matched < max(1, (int) ceil(count($tokens) * 0.6))) $end = null;
        } catch (\Throwable) { $end = null; }
        return round(max(1.5, min(4.5, ($end ?? 2.8) + 0.2)), 2);
    }

    /**
     * The cast and world sheet: one still per subject in the video's look, used as reference images by every
     * generated shot so the same character, place and product carry across them. A subject marked avatar is the
     * user's own photo restyled into the look (identity from the photo, treatment from the references).
     */
    private function referenceSheet(string $description, array $ctx, string $dir): array
    {
        $subjects = $ctx['shot']['subjects'] ?? [];
        if (! $subjects) throw new RuntimeException('The sheet lists no subjects. Plan again.');
        if (! empty($ctx['shot']['board_panels'])) return $this->combinedSheet($description, $ctx, $dir);
        $style = array_map(fn ($image) => $this->replicateUpload((string) file_get_contents($image), (new \finfo(FILEINFO_MIME_TYPE))->file($image)), array_slice($ctx['character_style_images'] ?? [], 0, 3));
        $avatar = collect($ctx['source_images'] ?? [])->first();
        $files = []; $jobs = []; $keys = [];
        foreach ($subjects as $k => $subject) {
            $refs = $style; $roles = 'Any supplied images are STYLE REFERENCES ONLY: match their rendering, palette, line and lighting, not their characters, text or branding. ';
            if (! empty($subject['avatar']) && $avatar) {
                array_unshift($refs, $this->replicateUpload((string) file_get_contents($avatar), (new \finfo(FILEINFO_MIME_TYPE))->file($avatar)));
                $roles = 'Image 1 supplies identity only: keep this person\'s recognisable face, hair and build. Any later images are STYLE REFERENCES ONLY. ';
            }
            // A reference fixes identity, never a shot's pose or gaze: those come from each shot's direction.
            $how = match ($subject['kind'] ?? 'character') {
                'place' => 'An empty establishing view of this place: no people, no characters, nothing happening; its architecture, light and recurring objects clearly visible.',
                'product' => 'The product alone in a three-quarter view on a plain surface, its shape, materials, colours and any real label clearly visible.',
                default => (($subject['framing'] ?? 'full') === 'portrait' ? 'A head-and-shoulders portrait' : 'A full-figure character reference').', standing in a relaxed neutral pose in a three-quarter view, neutral expression, arms at the sides, on a plain neutral backdrop in the video\'s look; not doing anything, not posed for any scene.',
            };
            $prompt = $roles.'Look of the whole video: '.trim($description).($ctx['character_style'] ? ' Treatment: '.$ctx['character_style'].'.' : '')
                .' Reference image of '.$subject['name'].': '.$subject['looks'].'. '.$how.' Evenly lit, one subject only, no text, no captions, no logos, no contact sheet.';
            $jobs[$k] = [$prompt, $ctx['character_style'] ?: 'cinematic', $ctx['aspect_ratio'] ?? '9:16', $refs];
            // The request's identity for the kept-image store: its words and the exact images it is drawn from.
            $inputs = array_map(fn ($f) => hash_file('sha256', $f), array_values(array_filter([! empty($subject['avatar']) ? $avatar : null, ...array_slice($ctx['character_style_images'] ?? [], 0, 3)], fn ($f) => $f && is_file($f))));
            $keys[$k] = hash('sha256', json_encode([$prompt, $jobs[$k][1], $jobs[$k][2], $inputs]));
        }
        // Every subject is independent: drawn at the same time (F2); each finished image is kept, so a failed batch
        // never pays twice for the ones that finished. One drawn the same way before in this creation is reused, so
        // changing one person or place redraws only that one; all share the same style images and treatment.
        $paths = array_map(fn ($k) => $dir.'/sheet-'.$k.'.png', array_combine(array_keys($subjects), array_keys($subjects)));
        $prior = $ctx['prior_subjects'] ?? [];
        foreach (array_keys($jobs) as $k) {
            if (isset($prior[$keys[$k]]) && ($bytes = $this->assetBytes((int) ($prior[$keys[$k]]['asset_id'] ?? 0)))) { file_put_contents($paths[$k], $bytes); unset($jobs[$k]); }
        }
        $drawn = count($jobs);
        if ($jobs) $this->drawKept($jobs, array_intersect_key($keys, $jobs), array_intersect_key($paths, $jobs), (int) ($ctx['workspace_id'] ?? 0), array_intersect_key(array_column($subjects, 'name'), $jobs));
        foreach ($subjects as $k => $subject) $files[] = ['path' => $paths[$k], 'title' => 'Sheet · '.$subject['name'], 'pose' => $subject['name']];
        $first = array_shift($files);
        return ['path' => $first['path'], 'mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($first['path']), 'title' => $first['title'], 'provider_id' => 'sheet-'.Str::uuid(),
            'extra' => $files, 'poses' => array_column($subjects, 'name'), 'character_contract' => CharacterApproval::CONTRACT,
            'subject_keys' => array_values($keys), 'credits' => $drawn * CapabilityCatalogue::CHARACTER_MASTER_CREDITS];
    }

    /**
     * The combined sheet (fair credits 3, 2026-10-20): the cast and every storyboard panel as one 4K picture, cut into
     * the cast's files and the panels' files. A person is drawn from their photo and a product from its own photo, so
     * face and colour hold; then the likeness, the product's look and each panel are checked before the user sees it.
     */
    /** Looks that are drawn, not photographed: a person in them is drawn in the look, never shown by their photo. */
    private const DRAWN_LOOK = '/anime|cartoon|illustrat|comic|manga|pixel|clay|\b3d\b|watercolou?r|sketch|hand[- ]drawn|vector|flat design|isometric|paper ?cut|doodle|chibi|toon|painted|painting|line art|halftone|storybook|mascot/i';

    private function combinedSheet(string $description, array $ctx, string $dir): array
    {
        $subjects = array_values($ctx['shot']['subjects']); $panels = array_values($ctx['shot']['board_panels']);
        $aspect = (string) ($ctx['aspect_ratio'] ?? '9:16'); $style = (string) ($ctx['character_style'] ?? '');
        $avatar = collect($ctx['source_images'] ?? [])->first(); $mime = fn (string $f) => (string) (new \finfo(FILEINFO_MIME_TYPE))->file($f);
        // The pictures it is drawn from: the user's photo for their person, a subject's own photo (named, or the one other
        // photo for a product), then style images; at most four.
        $refs = []; $roles = []; $photoOf = [];
        foreach ($subjects as $k => $sub) {
            $photo = null;
            if (! empty($sub['avatar']) && $avatar) $photo = $avatar;
            elseif (! empty($sub['photo']) && ($f = self::namedFile((string) $sub['photo'], (array) ($ctx['cutout_files'] ?? [])))) $photo = $f['path'];
            elseif (($sub['kind'] ?? '') === 'product' && count($others = array_values(array_filter($ctx['source_images'] ?? [], fn ($p) => $p !== $avatar))) === 1) $photo = $others[0];
            if (! $photo || ! is_file($photo) || count($refs) >= 3) continue;
            $refs[] = $photo; $photoOf[$k] = $photo;
            $roles[] = ($sub['kind'] ?? 'character') === 'character' ? 'the person '.$sub['name'].': keep their exact face, skin tone, hair and build'
                : 'the '.$sub['kind'].' '.$sub['name'].': keep its exact shape, colours, materials and any real label';
        }
        foreach (array_slice($ctx['character_style_images'] ?? [], 0, 4 - count($refs)) as $img) { $refs[] = $img; $roles[] = 'a style reference only: match its rendering, palette and light, not its people, text or branding'; }
        // Who everyone is, once, tied to their own cell and the image they are drawn from; each frame then names who is in it.
        $imageOf = []; foreach (array_keys($photoOf) as $n => $k) $imageOf[$k] = $n + 1;
        // A person the user gave a photo of, in a photographic look, is not drawn: their photo is their cast picture and
        // every frame is drawn from it (2026-10-20: drawn cast cells scored 42 against the photo; frames copy the drawing).
        // An illustrated look still draws them, so they match its style.
        $photoreal = ! preg_match(self::DRAWN_LOOK, $description.' '.$style);
        $asPhoto = array_filter($photoOf, fn ($photo, $k) => $photoreal && ($subjects[$k]['kind'] ?? 'character') === 'character', ARRAY_FILTER_USE_BOTH);
        $cellOf = []; foreach (array_keys($subjects) as $k) if (! isset($asPhoto[$k])) $cellOf[$k] = count($cellOf);
        $where = fn (int $k) => isset($asPhoto[$k]) ? 'image '.$imageOf[$k] : 'cell '.($cellOf[$k] + 1);
        $identity = [];
        foreach ($subjects as $k => $sub) {
            $from = isset($imageOf[$k]) ? ', drawn from image '.$imageOf[$k] : '';
            if (isset($asPhoto[$k])) { $identity[] = $sub['name'].' is the person in image '.$imageOf[$k].', their own photo: in every cell they appear in they are exactly that person, with the same face shape, eyes, nose, lips, jaw, eyebrows, skin tone, hairline, hair colour, length and texture, age and build. Their clothes suit each cell; their face and body never change.'; continue; }
            $identity[] = match ($sub['kind'] ?? 'character') {
                'character' => $sub['name'].' (cell '.($cellOf[$k] + 1).$from.') is one specific person: '.$sub['looks'].'. The same face shape, eyes, nose, lips, jaw, eyebrows, skin tone, hairline, hair colour, length and texture, age and build in every cell.',
                'product' => $sub['name'].' (cell '.($cellOf[$k] + 1).$from.') is one specific product: '.$sub['looks'].'. The same shape, proportions, colours, finish, cap and label in every cell.',
                default => $sub['name'].' (cell '.($cellOf[$k] + 1).$from.') is one specific place: '.$sub['looks'].'. The same architecture, colours and objects in every cell it appears in.',
            };
        }
        $byName = []; foreach ($subjects as $k => $sub) $byName[mb_strtolower($sub['name'])] = $k;
        $castIn = function (array $p) use ($subjects, $byName, $where): string {
            $refs = array_map(fn ($r) => mb_strtolower(preg_replace('/^sheet:/', '', (string) $r)), (array) ($p['refs'] ?? ['sheet']));
            $ks = in_array('sheet', $refs, true) ? array_keys($subjects) : array_values(array_filter(array_map(fn ($r) => $r === 'avatar' ? array_search(true, array_map(fn ($s) => ! empty($s['avatar']), $subjects), true) : ($byName[$r] ?? false), $refs), fn ($k) => $k !== false));
            return $ks ? ' In this cell: '.implode(', ', array_map(fn ($k) => $subjects[$k]['name'].' exactly as in '.$where($k), array_unique($ks))).'.' : '';
        };
        $cells = [];
        foreach ($subjects as $k => $sub) if (! isset($asPhoto[$k])) $cells[] = ['text' => $sub['name'].', a reference picture: '.$sub['looks'].'. '.match ($sub['kind'] ?? 'character') {
            'place' => 'An empty establishing view of this place: no people, nothing happening, its architecture, light and recurring objects clearly visible.',
            'product' => 'The product alone in a three-quarter view on a plain surface, its shape, materials, colours and any real label clearly visible.',
            default => (($sub['framing'] ?? 'full') === 'portrait' ? 'A head-and-shoulders portrait' : 'The whole figure').', standing relaxed in a three-quarter view, neutral expression, evenly lit.',
        }];
        foreach ($panels as $p) {
            $toCamera = (bool) preg_match('/\b(to|into|at) (the )?(camera|lens|viewer)\b/i', (string) ($p['gaze'] ?? ''));
            $cells[] = ['text' => 'the opening moment of a shot: '.trim((string) ($p['description'] ?? '')).'.'.$castIn($p)
                .(! empty($p['action']) ? ' Action (its first moment): '.$p['action'].'.' : '').(! empty($p['gaze']) ? ' Gaze: '.$p['gaze'].'.' : '')
                .(! empty($p['camera']) ? ' Camera and framing: '.$p['camera'].'.' : '').(! empty($p['screen']) ? ' The device screen is blank, evenly lit and bright, facing the camera.' : '')
                .(! empty($p['note']) ? ' Correction from the user, which overrides the rest: '.$p['note'].'.' : '').($toCamera ? '' : ' Nobody looks into the camera.')];
        }
        [$cols, $rows] = CombinedSheet::layout(count($cells));
        $prompt = CombinedSheet::prompt($cells, $roles, $description, $style, $aspect, $identity);
        $urls = array_map(fn ($f) => $this->replicateUpload((string) file_get_contents($f), $mime($f)), $refs);
        $sheet = $dir.'/combined.png'; $gridNote = null;
        foreach ([0, 1] as $try) {
            $key = hash('sha256', json_encode([$prompt, $aspect, '4K', array_map(fn ($f) => hash_file('sha256', $f), $refs), $try]));
            $this->drawKept([0 => [$prompt, $style ?: 'cinematic', $aspect, $urls, ['resolution' => '4K']]], [0 => $key], [0 => $sheet], (int) ($ctx['workspace_id'] ?? 0), [0 => 'The combined sheet']);
            if ($rects = CombinedSheet::cells($sheet, $cols, $rows)) break;
        }
        // Drawn twice without a clean grid: cut on the even grid, and say so beside the pictures.
        if (! $rects) { $rects = CombinedSheet::evenCells($sheet, $cols, $rows); $gridNote = 'The sheet\'s grid came out uneven, so it was cut on an even grid: check each picture\'s edges.'; }
        $castFiles = []; $boardFiles = [];
        foreach ($subjects as $k => $sub) {
            $out = $dir.'/sheet-'.$k.'.png';
            // A person shown by their own photo keeps it as their cast picture (as a PNG, like the cut cells).
            if (isset($asPhoto[$k])) { Process::timeout(60)->run(['ffmpeg', '-v', 'error', '-y', '-i', $asPhoto[$k], '-frames:v', '1', $out]); if (! is_file($out)) throw new RuntimeException('The photo of '.$sub['name'].' could not be read. Try again.'); }
            elseif (! CombinedSheet::cut($sheet, $rects[$cellOf[$k]], $aspect, $out)) throw new RuntimeException('The combined sheet could not be cut. Try again.');
            $castFiles[] = ['path' => $out, 'title' => 'Sheet · '.$sub['name'], 'pose' => $sub['name']];
        }
        foreach ($panels as $j => $p) {
            $out = $dir.'/panel-'.$j.'.png';
            if (! CombinedSheet::cut($sheet, $rects[count($cellOf) + $j], $aspect, $out)) throw new RuntimeException('The combined sheet could not be cut. Try again.');
            $boardFiles[] = ['path' => $out, 'title' => $p['label'].(! empty($p['beat']) ? ' · '.$p['beat'] : ''), 'pose' => $p['label']];
        }
        // The panels' keys, as the storyboard computes them from this cast: it then reuses them instead of drawing.
        $cast = array_map(fn ($f, $k) => ['sha256' => hash_file('sha256', $f['path']), 'subject' => $subjects[$k]['name']], $castFiles, array_keys($castFiles));
        $hashes = array_map(fn ($p) => Storyboard::panelHash($p, $cast, $style, (string) ($p['aspect'] ?? $aspect), CharacterApproval::sourceIdentity($ctx)), $panels);
        $checks = $this->panelChecks($boardFiles, $panels, (array) ($ctx['agreement']['required'] ?? []));
        $checks['panels'] = [...$this->castChecks($subjects, $castFiles, array_diff_key($photoOf, $asPhoto)), ...$this->frameLikeness($subjects, $panels, $boardFiles, $photoOf, $byName), ...$checks['panels'], ...($gridNote ? [['panel' => 'Sheet', 'ok' => false, 'issue' => $gridNote]] : [])];
        if (collect($checks['panels'])->contains('ok', false)) $checks['status'] = 'issues';
        $first = array_shift($castFiles);
        return ['path' => $first['path'], 'mime' => 'image/png', 'title' => $first['title'], 'provider_id' => 'sheet-'.Str::uuid(), 'extra' => $castFiles,
            'poses' => array_column($subjects, 'name'), 'character_contract' => CharacterApproval::CONTRACT, 'board' => $boardFiles, 'board_hashes' => $hashes,
            'board_labels' => array_column($panels, 'label'), 'panel_checks' => $checks, 'credits' => CapabilityCatalogue::COMBINED_SHEET_CREDITS, 'uncut' => $sheet];
    }

    /**
     * The cast cells against the photos they were drawn from: a person's likeness (the UGC face check, under 70 is
     * flagged) and a product's or place's look (its shape and colours, a small vision check). [] when there are none.
     */
    private function castChecks(array $subjects, array $castFiles, array $photoOf): array
    {
        $uri = fn (string $f) => 'data:'.(new \finfo(FILEINFO_MIME_TYPE))->file($f).';base64,'.base64_encode((string) file_get_contents($f));
        $out = [];
        foreach ($photoOf as $k => $photo) {
            $sub = $subjects[$k]; $cell = $castFiles[$k]['path'] ?? null;
            if (! $cell) continue;
            if (($sub['kind'] ?? 'character') === 'character') {
                $score = app(\App\Services\Ugc\UgcFaceCheck::class)->scoreImage($uri($photo), $uri($cell));
                if ($score !== null) $out[] = ['panel' => $sub['name'], 'ok' => $score >= 70, 'issue' => $score >= 70 ? '' : 'does not look enough like their photo (likeness '.$score.' of 100)'];
                continue;
            }
            if ($v = $this->sameThing($photo, $cell, (string) $sub['name'])) $out[] = ['panel' => $sub['name'], 'ok' => $v['ok'], 'issue' => $v['issue']];
        }
        return $out;
    }

    /**
     * Each frame a person with a photo appears in, scored against that photo (2026-10-20: the presenter's face shifted in
     * a frame though her cast cell passed). A small face scores lower, so only under 60 is flagged, beside the frame.
     */
    private function frameLikeness(array $subjects, array $panels, array $boardFiles, array $photoOf, array $byName): array
    {
        $uri = fn (string $f) => 'data:'.(new \finfo(FILEINFO_MIME_TYPE))->file($f).';base64,'.base64_encode((string) file_get_contents($f));
        $out = [];
        foreach ($panels as $j => $p) {
            $refs = array_map(fn ($r) => mb_strtolower(preg_replace('/^sheet:/', '', (string) $r)), (array) ($p['refs'] ?? ['sheet']));
            foreach ($photoOf as $k => $photo) {
                $sub = $subjects[$k];
                if (($sub['kind'] ?? 'character') !== 'character' || ! isset($boardFiles[$j])) continue;
                if (! in_array('sheet', $refs, true) && ! in_array(mb_strtolower($sub['name']), $refs, true) && ! (in_array('avatar', $refs, true) && ! empty($sub['avatar']))) continue;
                $score = app(\App\Services\Ugc\UgcFaceCheck::class)->scoreImage($uri($photo), $uri($boardFiles[$j]['path']));
                if ($score !== null && $score < 60) $out[] = ['panel' => (string) $p['label'], 'ok' => false, 'issue' => $sub['name'].' looks different here (likeness '.$score.' of 100)'];
            }
        }
        return $out;
    }

    /** Whether a drawn product or place is the one in its photo (shape, colours, label): ['ok', 'issue'] or null. */
    private function sameThing(string $photo, string $drawn, string $name): ?array
    {
        $key = (string) config('services.anthropic.key');
        if ($key === '') return null;
        $img = function (string $f) { $small = $f.'.same.jpg'; Process::timeout(30)->run(['ffmpeg', '-v', 'error', '-y', '-i', $f, '-vf', 'scale=512:-2', '-q:v', '5', $small]);
            $b = is_file($small) ? base64_encode((string) file_get_contents($small)) : ''; @unlink($small); return $b; };
        [$a, $b] = [$img($photo), $img($drawn)];
        if ($a === '' || $b === '') return null;
        try {
            $r = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->acceptJson()->timeout(60)->post('https://api.anthropic.com/v1/messages', [
                'model' => (string) config('create.check_model', 'claude-haiku-4-5-20251001'), 'max_tokens' => 200, 'messages' => [['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => 'Image 1 is a real photo of '.$name.'. Image 2 is a drawing meant to show the same thing. Is image 2 clearly the same thing, with the same main colours and shape? Ignore style, angle and background. Reply with JSON only: {"ok": true|false, "issue": "what differs, in under 12 words, or empty"}'],
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $a]],
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => $b]]]]]]);
            $text = collect($r->json('content', []))->where('type', 'text')->pluck('text')->implode('');
            $json = json_decode((string) substr($text, (int) strpos($text, '{'), (int) strrpos($text, '}') - (int) strpos($text, '{') + 1), true);
        } catch (\Throwable) { return null; }
        return is_bool($json['ok'] ?? null) ? ['ok' => $json['ok'], 'issue' => $json['ok'] ? '' : mb_substr(trim((string) ($json['issue'] ?? 'differs from its photo')), 0, 120)] : null;
    }

    /**
     * The storyboard: one panel per generated shot, drawn from the cast (identity) and the shot's direction (the
     * opening moment: composition, pose, gaze, light). An unchanged panel is reused, not redrawn; only drawn panels
     * are charged. A cheap vision check then flags panels that contradict their direction.
     */
    private function storyboard(string $description, array $ctx, string $dir): array
    {
        $panels = $ctx['shot']['panels'] ?? []; $cast = $ctx['cast'] ?? [];
        if (! $panels) throw new RuntimeException('The storyboard has no panels. Plan again.');
        if (! $cast) throw new RuntimeException('The cast is not ready, so the storyboard cannot be drawn.');
        $style = (string) ($ctx['character_style'] ?? ''); $aspect = (string) ($ctx['aspect_ratio'] ?? '9:16');
        $prior = $ctx['prior_panels'] ?? [];
        $byName = collect($cast)->keyBy(fn ($f) => mb_strtolower((string) ($f['subject'] ?? '')));
        $upload = fn (array $f) => $this->replicateUpload((string) $this->assetBytes((int) $f['asset_id']), 'image/png');
        $files = []; $hashes = []; $drawn = 0; $jobs = []; $keys = [];
        foreach ($panels as $k => $panel) {
            $h = Storyboard::panelHash($panel, $cast, $style, $panel['aspect'] ?? $aspect, CharacterApproval::sourceIdentity($ctx));
            $path = $dir.'/panel-'.$k.'.png';
            if (isset($prior[$h]) && ($bytes = $this->assetBytes((int) ($prior[$h]['asset_id'] ?? 0)))) file_put_contents($path, $bytes);
            else {
                $refs = [];
                foreach ((array) ($panel['refs'] ?? ['sheet']) as $ref) {
                    $name = mb_strtolower(preg_replace('/^sheet:/', '', (string) $ref));
                    if ($name === 'avatar') {
                        $photo = collect($ctx['source_images'] ?? [])->first();
                        if (! $photo) throw new RuntimeException('A panel uses your photo, but none is attached.');
                        $refs[] = ['url' => $this->replicateUpload((string) file_get_contents($photo), (new \finfo(FILEINFO_MIME_TYPE))->file($photo)), 'name' => 'the user (keep this exact person)'];
                        continue;
                    }
                    $use = $name === 'sheet' ? $cast : [$byName[$name] ?? throw new RuntimeException('A panel names "'.$ref.'", which is not in the cast. Plan again.')];
                    foreach ($use as $f) $refs[] = ['url' => $upload($f), 'name' => (string) ($f['subject'] ?? 'the cast')];
                }
                $toCamera = (bool) preg_match('/\b(to|into|at) (the )?(camera|lens|viewer)\b/i', (string) ($panel['gaze'] ?? ''));
                $prompt = 'Storyboard panel: the opening moment of this shot, drawn as one finished frame in the video\'s look. Shot: '.trim((string) $panel['description']).'.'
                    .(! empty($panel['action']) ? ' Action (show its first moment): '.$panel['action'].'.' : '')
                    .(! empty($panel['gaze']) ? ' Gaze: '.$panel['gaze'].'.' : '')
                    .(! empty($panel['camera']) ? ' Camera and framing: '.$panel['camera'].'.' : '')
                    .(! empty($panel['screen']) ? ' The device screen is blank, evenly lit and bright, fully visible and facing the camera.' : '')
                    .(! empty($panel['note']) ? ' Correction from the user, which overrides the rest: '.$panel['note'].'.' : '')
                    .($refs ? ' References: '.implode('; ', array_map(fn ($r, $i) => '[Image'.($i + 1).'] is '.$r['name'], $refs, array_keys($refs))).'. Each referenced person is that exact person: the same face shape, eyes, nose, lips, jaw, eyebrows, skin tone, hairline, hair colour, length and texture, age and build; each product the same shape, colours, finish and label; each place the same architecture and colours. Only the pose, expression, framing and light are this scene\'s own: the references show identity, not a pose. Show each person\'s face clearly enough to recognise them unless the shot says otherwise.' : '')
                    .($toCamera ? '' : ' People never look into the camera.').($style !== '' ? ' Look: '.$style.'.' : '').' One frame, no panel borders, no text, no captions, no numbers, no logos.';
                $jobs[$k] = [$prompt, $style ?: 'cinematic', (string) ($panel['aspect'] ?? $aspect), array_column($refs, 'url')];
                $keys[$k] = $h;
            }
            $files[] = ['path' => $path, 'title' => $panel['label'].(! empty($panel['beat']) ? ' · '.$panel['beat'] : ''), 'pose' => $panel['label']];
            $hashes[] = $h;
        }
        // Panels to draw are independent of each other: drawn at the same time (F2), each kept as it finishes.
        $drawn = count($this->drawKept($jobs, $keys, array_map(fn ($k) => $dir.'/panel-'.$k.'.png', array_combine(array_keys($jobs), array_keys($jobs))), (int) ($ctx['workspace_id'] ?? 0), array_column($panels, 'label')));
        $checks = $this->panelChecks($files, $panels, (array) ($ctx['agreement']['required'] ?? []));
        $first = array_shift($files);
        return ['path' => $first['path'], 'mime' => 'image/png', 'title' => $first['title'], 'provider_id' => 'board-'.Str::uuid(), 'extra' => $files,
            'poses' => array_column($panels, 'label'), 'panel_hashes' => $hashes, 'panel_checks' => $checks, 'credits' => $drawn * ShotRoute::PANEL_CREDITS,
            'character_contract' => CharacterApproval::CONTRACT];
    }

    /**
     * Independent images drawn at the same time (each job: prompt, style, aspect, reference urls), in child processes.
     * A failure fails the item (a sheet or storyboard failure is a plain failure: paid only when delivered); it is
     * never redrawn one at a time, which could make the images twice. Results keep their keys.
     */
    public static function drawAll(array $jobs): array
    {
        if (! $jobs) return [];
        $tasks = [];
        // Each job reports its own failure, so the ones that finished are not lost with it.
        foreach ($jobs as $k => $j) $tasks[$k] = static function () use ($j) {
            try { return app(\App\Services\Generation\Image\NanoBananaProImageAdapter::class)->generate($j[0], $j[1], $j[2], ['reference_image_urls' => $j[3]] + (array) ($j[4] ?? [])); }
            catch (\Throwable $e) { return ['error' => mb_substr($e->getMessage(), 0, 300)]; }
        };
        $results = count($tasks) === 1 || app()->runningUnitTests() ? array_map(fn ($t) => $t(), $tasks) : \Illuminate\Support\Facades\Concurrency::run($tasks);
        // The image model sometimes refuses for a moment ("high demand", rate limits): those are drawn once more after
        // a short wait before the batch reports them, so a busy minute does not stop a step.
        $busy = array_filter($results, fn ($r) => self::busy((string) ($r['error'] ?? '')));
        if ($busy && ! app()->runningUnitTests()) {
            sleep(20);
            $again = array_intersect_key($tasks, $busy);
            foreach (count($again) === 1 ? array_map(fn ($t) => $t(), $again) : \Illuminate\Support\Facades\Concurrency::run($again) as $k => $r) $results[$k] = $r;
        }
        return $results;
    }

    /** A refusal that passes: the model is busy or rate limited, not refusing the request itself. */
    public static function busy(string $error): bool
    {
        return (bool) preg_match('/high demand|ModelRateLimitError|rate limit|temporarily unavailable|currently unavailable|overloaded|\b(429|503)\b/i', $error);
    }

    /**
     * Draws the jobs not already finished in an earlier attempt. Every image is kept the moment it is saved (keyed by
     * its request), so when one fails the others are not drawn and paid for again on the next attempt; the store is
     * emptied once the whole batch is delivered. Returns [k => path]; throws, after keeping the rest, when any failed.
     */
    private function drawKept(array $jobs, array $keys, array $paths, int $workspaceId, array $names): array
    {
        $disk = app(\App\Services\Create\CreateStorage::class); $kept = fn ($k) => 'create/image-jobs/'.$workspaceId.'/'.$keys[$k].'.png';
        $out = [];
        foreach ($jobs as $k => $j) if ($disk->exists($kept($k))) { file_put_contents($paths[$k], $disk->get($kept($k))); $out[$k] = $paths[$k]; unset($jobs[$k]); }
        $failed = [];
        foreach (self::drawAll($jobs) as $k => $r) {
            try {
                if (! empty($r['error'])) throw new RuntimeException((string) $r['error']);
                if (! empty($r['image_b64'])) file_put_contents($paths[$k], base64_decode($r['image_b64']));
                elseif (! empty($r['image_url'])) $this->fetch((string) $r['image_url'], $paths[$k]);
                else throw new RuntimeException('The image model returned nothing.');
                $disk->put($kept($k), (string) file_get_contents($paths[$k]));
                $out[$k] = $paths[$k];
            } catch (\Throwable $e) { $failed[$k] = ($names[$k] ?? 'An image').': '.$e->getMessage(); }
        }
        if ($failed) throw new RuntimeException(count($failed).' of '.count($keys).' images could not be made ('.mb_substr(reset($failed), 0, 160).'); the others are kept for the next try.');
        foreach (array_keys($keys) as $k) $disk->delete($kept($k));
        return $out;
    }

    private function assetBytes(int $assetId): ?string
    {
        $a = $assetId ? Asset::find($assetId) : null;
        $bytes = $a?->storage_url ? app(StorageService::class)->get((string) $a->storage_url) : null;
        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * A cheap vision pass over the panels (A5): does each one match its direction? Only clear contradictions are
     * reported (a person looking into the camera when told otherwise, a missing or different subject, lettering). A
     * panel is one still, so motion is judged by its pose, and what the direction never mentions is not a fault: 5 of
     * the 17 flags from 7 to 20 Oct asked a still to move or objected to a prop the direction never named. A check that could not run
     * is "unverified", never a pass.
     */
    public function panelChecks(array $files, array $panels, array $required): array
    {
        $key = (string) config('services.anthropic.key');
        if ($key === '' || ! $files) return ['status' => 'unverified', 'panels' => []];
        $content = [['type' => 'text', 'text' => 'These are storyboard panels for a video, each the opening moment of one shot. For each panel, compare the picture with its direction and report only clear contradictions: a person looking into the camera when the gaze says otherwise, a missing or wrong subject or product, a different person (gender, age, or a different face than in other panels), the wrong place, an item the direction says is held or used that is not there, fewer or more people than a number the direction names, a panel in a clearly different style from the rest, visible text or lettering. Each panel is one still frame: an action in motion (swinging, skipping, jumping, walking, pouring) needs only its pose or setup, never visible movement, and a gaze is judged by where the eyes point. Never report what the direction does not mention (extra props, background details, the design of a generic item) or a pose that fits the action at another instant. Reply with JSON only: {"panels": [{"panel": "Panel 1", "ok": true|false, "issue": "under 20 words, empty when ok"}]}.'.($required ? ' The video must also show: '.implode('; ', $required).'.' : '')]];
        foreach ($files as $k => $f) {
            $small = $f['path'].'.check.jpg';
            Process::timeout(30)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $f['path'], '-vf', 'scale=640:-2', '-q:v', '5', $small]);
            if (! is_file($small)) return ['status' => 'unverified', 'panels' => []];
            $p = $panels[$k] ?? [];
            $content[] = ['type' => 'text', 'text' => ($p['label'] ?? 'Panel '.($k + 1)).': '.implode(' ', array_filter([(string) ($p['description'] ?? ''), ! empty($p['action']) ? 'Action: '.$p['action'].'.' : null, ! empty($p['gaze']) ? 'Gaze: '.$p['gaze'].'.' : null, ! empty($p['note']) ? 'User correction: '.$p['note'].'.' : null]))];
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode((string) file_get_contents($small))]];
            @unlink($small);
        }
        try {
            $r = \App\Services\Create\NetRetry::run(fn () => Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->acceptJson()->timeout(120)
                ->post('https://api.anthropic.com/v1/messages', ['model' => (string) config('create.check_model', 'claude-haiku-4-5-20251001'), 'max_tokens' => 2000, 'messages' => [['role' => 'user', 'content' => $content]]]));
            $text = collect($r->json('content', []))->where('type', 'text')->pluck('text')->implode('');
            $a = strpos($text, '{'); $b = strrpos($text, '}');
            $json = $a !== false && $b !== false ? json_decode(substr($text, $a, $b - $a + 1), true) : null;
        } catch (\Throwable) { $json = null; }
        if (! is_array($json['panels'] ?? null)) return ['status' => 'unverified', 'panels' => []];
        $expected = array_map(fn ($k) => (string) ($panels[$k]['label'] ?? 'Panel '.($k + 1)), array_keys($files));
        $out = []; $seen = [];
        foreach ($json['panels'] as $x) {
            if (! is_array($x) || ! is_string($x['panel'] ?? null) || ! is_bool($x['ok'] ?? null)
                || ! in_array($x['panel'], $expected, true) || isset($seen[$x['panel']])
                || (isset($x['issue']) && ! is_string($x['issue']))) return ['status' => 'unverified', 'panels' => []];
            $seen[$x['panel']] = true;
            $out[] = ['panel' => $x['panel'], 'ok' => $x['ok'], 'issue' => mb_substr(trim($x['issue'] ?? ''), 0, 160)];
        }
        if (count($seen) !== count($expected)) return ['status' => 'unverified', 'panels' => $out];
        return ['status' => collect($out)->contains('ok', false) ? 'issues' : 'ok', 'panels' => $out];
    }

    /**
     * Reference images for a shot, as Replicate file URLs with the name the prompt calls each by: "avatar" (the user's
     * photo), "sheet" (every approved subject) or one subject by name. A name with no approved image is an error.
     */
    private function shotReferences(array $shot, array $ctx): array
    {
        return $this->uploadImages($this->shotReferenceImages($shot, $ctx));
    }

    /** The reference images themselves (bytes, type, the name the prompt calls each by), before they are uploaded. */
    private function shotReferenceImages(array $shot, array $ctx): array
    {
        $out = [];
        foreach ((array) ($shot['refs'] ?? []) as $ref) {
            if ($ref === 'avatar') {
                $photos = array_slice($ctx['source_images'] ?? [], 0, 2);
                if (! $photos) throw new RuntimeException('This shot uses your photo, but none is attached.');
                foreach ($photos as $photo) $out[] = ['bytes' => (string) file_get_contents($photo), 'mime' => (string) (new \finfo(FILEINFO_MIME_TYPE))->file($photo), 'name' => 'the user (keep this exact person)'];
                continue;
            }
            // "sheet" is the whole cast, never the storyboard panels approved beside it.
            $files = $ref === 'sheet' ? array_values(array_filter($ctx['sheet_files'] ?? [], fn ($f) => ! str_starts_with((string) ($f['label'] ?? ''), 'Panel '))) : [$this->sheetFile(preg_replace('/^sheet:/', '', $ref), $ctx)];
            if (! $files) throw new RuntimeException('This shot uses the approved sheet, but no sheet is approved.');
            foreach ($files as $f) {
                app(InputSnapshotService::class)->verify([$f]);
                $out[] = ['bytes' => (string) app(\App\Services\Create\CreateStorage::class)->get($f['storage_path']), 'mime' => (string) $f['mime_type'], 'name' => $f['label'] ?? 'the cast'];
            }
        }
        return $out;
    }

    /** @param list<array{bytes: string, mime: string, name: string}> $images @return list<array{url: string, name: string}> */
    private function uploadImages(array $images, ?string $engine = null): array
    {
        return array_map(fn ($i) => ['url' => $this->videoInput($i['bytes'], $i['mime'], $engine), 'name' => $i['name']], $images);
    }

    /**
     * An image as the video model can fetch it. Seedance on OpenRouter cannot open a Replicate file link (it needs our
     * Replicate key): every shot failed "resource download failed" (2026-12-13), so it gets the bytes inline, as UGC takes do.
     */
    private function videoInput(string $bytes, string $mime, ?string $engine): string
    {
        if ($engine === 'seedance25' && \App\Services\Generation\Video\ReplicateVeoAdapter::seedanceViaOpenRouter()) {
            if ($bytes === '') throw new RuntimeException('The character image could not be read.');
            return 'data:'.$mime.';base64,'.base64_encode($bytes);
        }
        return $this->replicateUpload($bytes, $mime);
    }

    /** The approved sheet image of one subject, by its exact name; never another subject in its place. */
    private function sheetFile(string $name, array $ctx): array
    {
        $f = collect($ctx['sheet_files'] ?? [])->first(fn ($f) => mb_strtolower((string) ($f['label'] ?? '')) === mb_strtolower(trim($name)));
        if (! $f) throw new RuntimeException('This shot names "'.$name.'", which is not in the approved sheet. Plan again.');
        return $f;
    }

    /** The still a shot starts from: the user's photo or one approved sheet subject, by name. */
    /** The take's presenter picture: the user's photo, or the presenter on the approved sheet. @return array{0: string, 1: string} */
    private function presenterPhoto(array $shot, array $ctx): array
    {
        if (($shot['presenter'] ?? '') === 'avatar') {
            $photo = collect($ctx['source_images'] ?? [])->first();
            if (! $photo) throw new RuntimeException('This take uses your photo, but none is attached.');
            return [(string) file_get_contents($photo), (string) (new \finfo(FILEINFO_MIME_TYPE))->file($photo)];
        }
        $f = $ctx['sheet_files'][0] ?? throw new RuntimeException('The take has no presenter image.');
        return [(string) app(\App\Services\Create\CreateStorage::class)->get($f['storage_path']), (string) $f['mime_type']];
    }

    private function firstFrame(array $shot, array $ctx): string
    {
        [$bytes, $mime] = $this->firstFrameImage($shot, $ctx);
        return $this->replicateUpload($bytes, $mime);
    }

    /** @return array{0: string, 1: string} the start still's bytes and type */
    private function firstFrameImage(array $shot, array $ctx): array
    {
        if (($shot['first_frame'] ?? '') === 'avatar') {
            $photo = collect($ctx['source_images'] ?? [])->first();
            if (! $photo) throw new RuntimeException('This shot starts from your photo, but none is attached.');
            return [(string) file_get_contents($photo), (string) (new \finfo(FILEINFO_MIME_TYPE))->file($photo)];
        }
        $f = $this->sheetFile((string) ($shot['first_frame'] ?? ''), $ctx);
        app(InputSnapshotService::class)->verify([$f]);
        return [(string) app(\App\Services\Create\CreateStorage::class)->get($f['storage_path']), (string) $f['mime_type']];
    }

    /**
     * The look before a clip is bought (ClipPrecheck): the prompt to buy with, rewritten when it asked for something
     * the video model garbles. Frame problems are noted, never a stop: the plan and its pictures were approved.
     */
    private function precheck(string $prompt, array $images, array $shot, array $ctx, int $k): string
    {
        return app(\App\Services\Generation\ClipPrecheck::class)->check($prompt, $images, 'create', [
            'workspace_id' => (int) ($ctx['workspace_id'] ?? 0) ?: null, 'seconds' => (int) ($shot['seconds'] ?? 5),
            'ref' => trim(($ctx['plan_id'] ?? '').':'.($shot['beat'] ?? '').':'.$k, ':'),
        ])['prompt'];
    }

    private function shotPrompt(string $description, array $shot, array $refs): string
    {
        $named = $refs ? ' References: '.implode('; ', array_map(fn ($r, $i) => '[Image'.($i + 1).'] is '.$r['name'], $refs, array_keys($refs))).'. Keep every referenced character, place and product exactly as shown.' : '';
        $sound = match ($shot['audio'] ?? 'ambient') {
            'speech' => ' Sound: natural ambience, and the character says exactly: "'.str_replace('"', "'", (string) $shot['line']).'" — nothing else is spoken.',
            'none' => ' Sound: quiet room tone only, no music, no dialogue.',
            default => ' Sound: natural ambience for the scene only, no music, no dialogue.',
        };
        // The shot's direction: what happens, where people look, the camera, how it ends. People never look into the
        // camera unless the direction says so.
        $direction = implode(' ', array_filter([
            ! empty($shot['action']) ? 'Action: '.$shot['action'].'.' : null,
            ! empty($shot['gaze']) ? 'Gaze: '.$shot['gaze'].'.' : null,
            ! empty($shot['camera']) ? 'Camera: '.$shot['camera'].'.' : null,
            ! empty($shot['end_state']) ? 'It ends on: '.$shot['end_state'].'.' : null,
        ]));
        $toCamera = (bool) preg_match('/\b(to|into|at) (the )?(camera|lens|viewer)\b/i', (string) ($shot['gaze'] ?? ''));
        // The real app is pinned onto this screen afterwards: it must be blank, evenly lit and held still.
        $screen = ! empty($shot['screen']) ? ' The device screen is blank, evenly lit and bright, fully visible, facing the camera, nothing covering it; the camera is locked off and does not move.' : '';
        return trim($description).($direction !== '' ? ' '.$direction : '').$screen.$named.$sound.($toCamera ? '' : ' People never look into the camera.')
            .' No on-screen text, captions, subtitles, logos, watermarks or user interface. Frame the shot as directed.';
    }

    /** How many provider jobs an item makes: one per segment of a native UGC take, one otherwise. */
    public function jobCount(string $kind, array $ctx): int
    {
        $shot = $ctx['shot'] ?? [];
        return $kind === 'ugc_take' && ($shot['speech_mode'] ?? '') !== 'cloned_lipsync' ? max(1, count($shot['segments'] ?? [])) : 1;
    }

    /**
     * Start one provider job of a generated shot or take and return its prediction id at once: the job runs at the
     * provider (Seedance 2.5 can take 5-15 minutes) while the worker checks back. Each job is started and recorded on
     * its own, so a failure partway through a take never strands the parts already paid for.
     */
    public function startJob(string $kind, string $description, array $ctx, int $k): string
    {
        $shot = $ctx['shot'] ?? [];
        $engine = (string) ($shot['engine'] ?? '');
        if (! empty($shot['problem'])) throw new RuntimeException($shot['problem'].' Plan again.');
        $veo = app(\App\Services\Generation\Video\ReplicateVeoAdapter::class);
        if ($kind === 'ugc_take' && ($shot['speech_mode'] ?? '') === 'cloned_lipsync') {
            // The approved cloned narration drives the presenter's mouth (audio-driven lip-sync from one image).
            $voice = \Illuminate\Support\Facades\DB::table('create_plan_media')->where('plan_id', $ctx['plan_id'] ?? '')->whereIn('kind', ['cloned_voiceover', 'voiceover'])->where('status', 'succeeded')->first();
            $file = json_decode((string) $voice?->record_json, true)['file'] ?? null;
            $audio = $file ? Asset::find((int) ($file['asset_id'] ?? 0)) : null;
            $bytes = $audio?->storage_url ? app(StorageService::class)->get((string) $audio->storage_url) : null;
            if (! is_string($bytes) || $bytes === '') throw new RuntimeException('The cloned narration is not ready, so the take cannot be lip-synced.');
            [$photo, $photoMime] = $this->presenterPhoto($shot, $ctx);
            // Lip-sync moves the mouth of this one picture: an outfit, place or prop the video asks for is put on the
            // presenter first, in a photo of the same person (UgcLook, face-checked), or it would never appear
            // (2026-10-20: "a casual shirt at his tech desk, holding the headphones" stayed outdoors before a banner).
            if (($shot['outfit'] ?? '') !== '' || ($shot['setting'] ?? '') !== '' || ($shot['holding'] ?? '') !== '') {
                $dressed = app(\App\Services\Ugc\UgcLook::class)->make('data:'.$photoMime.';base64,'.base64_encode($photo), null,
                    (string) (($shot['outfit'] ?? '') !== '' ? $shot['outfit'] : 'the same clothes as in image 1'), (string) ($shot['setting'] ?? ''),
                    (string) ($ctx['aspect_ratio'] ?? $shot['aspect'] ?? '9:16'), (string) ($shot['holding'] ?? ''));
                if (! $dressed) throw new RuntimeException('The presenter could not be dressed for this video, so the take was not made. Try again.');
                [$photo, $photoMime] = [(string) base64_decode(substr($dressed['uri'], strpos($dressed['uri'], ',') + 1)), 'image/png'];
            }
            return app(\App\Services\Generation\Video\ReplicateFabricAdapter::class)->start($this->replicateUpload($photo, $photoMime), $this->replicateUpload($bytes, (string) ($audio->mime_type ?: 'audio/wav')), null);
        }
        if ($kind === 'ugc_take') {
            $seg = ($shot['segments'] ?? [])[$k] ?? throw new RuntimeException('The take has no part '.($k + 1).'.');
            $refImages = match ($shot['presenter'] ?? 'none') {
                'avatar' => $this->shotReferenceImages(['refs' => ['avatar']], $ctx),
                'sheet' => $this->shotReferenceImages(['refs' => ['sheet']], $ctx),
                default => [],
            };
            $refs = $this->uploadImages($refImages, $engine ?: 'omni');
            $words = self::pronounce(implode(' ', $seg['lines']), (int) $ctx['workspace_id']);
            // The presenter's clothes, place and prop as this video asks; the image decides only who they are.
            $dress = implode(' ', array_filter([($shot['outfit'] ?? '') !== '' ? 'They wear '.rtrim($shot['outfit'], '.').'.' : null,
                ($shot['setting'] ?? '') !== '' ? 'They are at '.rtrim($shot['setting'], '.').'.' : null, ($shot['holding'] ?? '') !== '' ? 'They hold '.rtrim($shot['holding'], '.').', clearly visible.' : null]));
            $prompt = trim($description).($dress !== '' ? ' '.$dress : '').($refs ? ' The presenter is '.$refs[0]['name'].' - keep this exact person; the image decides who they are, whatever "he" or "she" the direction says.' : '')
                .' Handheld selfie-style UGC to camera, one continuous performance, natural gestures and expressions. The presenter says exactly, in '.($ctx['language'] ?? 'en').': '
                .json_encode($words, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).' Complete every word, nothing else is spoken. No music, no subtitles, no on-screen text or logos.'
                .($k > 0 ? ' Same person, outfit and setting as before, continuing the same take.' : '');
            $prompt = $this->precheck($prompt, array_map(fn ($i) => $i + ['role' => 'reference'], $refImages), ['seconds' => $seg['seconds']] + $shot, $ctx, $k);
            return $veo->start($prompt, (int) $seg['seconds'], null, $engine ?: 'omni', array_column($refs, 'url'), null, '720p', [], (string) ($shot['aspect'] ?? '9:16'));
        }
        if (isset(ShotRoute::FIRST_FRAME[$engine])) {
            $tier = ShotRoute::FIRST_FRAME[$engine]['tier'];
            [$startBytes, $startMime] = $this->firstFrameImage($shot, $ctx);
            $prompt = $this->precheck($this->shotPrompt($description, $shot, []), [['bytes' => $startBytes, 'mime' => $startMime, 'role' => 'start']], $shot, $ctx, $k);
            [$model, $version, $input] = app(\App\Services\Generation\Video\ReplicateI2VAdapter::class)->buildRequestForTier($tier, $this->replicateUpload($startBytes, $startMime), $prompt, (int) $shot['seconds'],
                ['aspect_ratio' => $shot['aspect'] ?? ($ctx['aspect_ratio'] ?? '9:16'), \App\Services\CreditService::videoQualityParam($tier) => \App\Services\CreditService::videoQuality($tier, null)]);
            $http = Http::withToken((string) config('services.replicate.api_token'))->acceptJson()->timeout(60);
            $res = $version ? $http->post('https://api.replicate.com/v1/predictions', ['version' => $version, 'input' => $input])
                : $http->post('https://api.replicate.com/v1/models/'.$model.'/predictions', ['input' => $input]);
            $id = (string) $res->json('id');
            if (! $res->successful() || $id === '') throw new RuntimeException('The video model did not accept this shot: '.mb_substr($res->body(), 0, 200));
            return $id;
        }
        if (! isset(ShotRoute::REF[$engine])) throw new RuntimeException('This shot has no video model. Plan again.');
        // Omni and Veo take a start frame and references together; Seedance one or the other (ShotRoute::INPUTS).
        $refImages = $this->shotReferenceImages($shot, $ctx);
        $startImage = ! empty($shot['first_frame']) ? $this->firstFrameImage($shot, $ctx) : null;
        $refs = $this->uploadImages($refImages, $engine);
        $start = $startImage ? $this->videoInput($startImage[0], $startImage[1], $engine) : null;
        $checked = array_merge($startImage ? [['bytes' => $startImage[0], 'mime' => $startImage[1], 'role' => 'start']] : [], array_map(fn ($i) => $i + ['role' => 'reference'], $refImages));
        return $veo->start($this->precheck($this->shotPrompt($description, $shot, $refs), $checked, $shot, $ctx, $k), (int) $shot['seconds'], $start, $engine, array_column($refs, 'url'), null, '720p', [], (string) ($shot['aspect'] ?? '9:16'));
    }

    /** One provider job's state: running, succeeded with its clip, or failed (declined says whether moderation refused it). */
    public function pollJob(string $id): array
    {
        if (str_starts_with($id, 'or:')) {
            $state = app(\App\Services\Generation\Video\OpenRouterVideoAdapter::class)->check(substr($id, 3));
            if ($state['status'] === 'running') return $state;
            if ($state['status'] === 'succeeded') return ['status' => 'succeeded', 'url' => (string) $state['file'], 'metrics' => []];
            $kind = \App\Services\Vendors\VendorAlerts::observe('openrouter', $state['error'], null, ['prediction_id' => $id, 'kind' => 'generated_video']);
            if (in_array($kind, \App\Services\Vendors\VendorAlerts::OURS, true) || $kind === 'busy') return ['status' => 'failed', 'declined' => false, 'error' => \App\Services\Vendors\VendorAlerts::userMessage('openrouter', $kind)];
            return ['status' => 'failed', 'declined' => $state['declined'], 'error' => $state['declined'] ? 'The video model declined this shot: its moderation flags some content even in tasteful ads. Nothing was charged.' : 'The video model could not make this shot: '.mb_substr($state['error'], 0, 200)];
        }
        $p = Http::withToken((string) config('services.replicate.api_token'))->acceptJson()->timeout(30)->get('https://api.replicate.com/v1/predictions/'.$id)->json();
        $status = (string) ($p['status'] ?? '');
        if (in_array($status, ['failed', 'canceled'], true)) {
            $error = (string) ($p['error'] ?? 'no detail');
            \Illuminate\Support\Facades\Log::info('generated video failed', ['prediction_id' => $id, 'error' => mb_substr($error, 0, 500)]);
            // Kept and acted on like every vendor failure (a refusal is a moderation event; our credit alerts the team).
            $kind = \App\Services\Vendors\VendorAlerts::observe('replicate', $error, null, ['prediction_id' => $id, 'kind' => 'generated_video']);
            if (in_array($kind, \App\Services\Vendors\VendorAlerts::OURS, true) || $kind === 'busy') return ['status' => 'failed', 'declined' => false, 'error' => \App\Services\Vendors\VendorAlerts::userMessage('replicate', $kind)];
            $declined = $kind === 'content_refused' || str_contains($error, 'E006') || str_contains($error, 'E005') || stripos($error, 'sensitive') !== false;
            return ['status' => 'failed', 'declined' => $declined, 'error' => $declined ? 'The video model declined this shot: its moderation flags some content even in tasteful ads. Nothing was charged.' : 'The video model could not make this shot: '.mb_substr($error, 0, 200)];
        }
        if ($status !== 'succeeded') return ['status' => 'running'];
        $out = $p['output'] ?? null;
        $url = is_array($out) ? (string) ($out[0] ?? '') : (string) $out;
        return $url === '' ? ['status' => 'failed', 'declined' => false, 'error' => 'The video model finished without a clip.'] : ['status' => 'succeeded', 'url' => $url, 'metrics' => (array) ($p['metrics'] ?? [])];
    }

    /** Stop a job we no longer need, so it is not billed further. Best effort. */
    public function cancelJob(string $id): void
    {
        rescue(fn () => Http::withToken((string) config('services.replicate.api_token'))->acceptJson()->timeout(20)->post('https://api.replicate.com/v1/predictions/'.$id.'/cancel'), report: false);
    }

    /** The finished clip from its jobs' outputs (a take's segments joined into one), in the shape produce() returns. */
    public function finishGenerated(string $kind, string $description, array $ctx, string $dir, array $urls, array $ids, string $engine): array
    {
        $shot = $ctx['shot'] ?? [];
        $tag = preg_replace('/[^a-zA-Z0-9_-]/', '', implode('-', $ids));
        if ($kind !== 'ugc_take') {
            $path = $this->fetch($urls[0], $dir.'/shot.mp4');
            return ['path' => $path, 'mime' => 'video/mp4', 'title' => ShotRoute::label($engine).' · '.Str::limit($description, 50, '…'), 'provider_id' => 'shot-'.$tag, 'engine' => $engine, 'seconds' => (float) ($shot['seconds'] ?? 0)];
        }
        $parts = array_map(fn ($u, $k) => $this->fetch($u, $dir.'/part-'.$k.'.mp4'), array_values($urls), array_keys(array_values($urls)));
        $path = $dir.'/take.mp4';
        if (count($parts) === 1) copy($parts[0], $path);
        else {
            // Re-encode on join: segments can differ slightly in size and timing.
            $inputs = []; $filter = '';
            foreach ($parts as $k => $part) { array_push($inputs, '-i', $part); $filter .= '['.$k.':v]scale=720:-2,setsar=1,fps=30[v'.$k.'];'; }
            $filter .= implode('', array_map(fn ($k) => '[v'.$k.']['.$k.':a]', array_keys($parts))).'concat=n='.count($parts).':v=1:a=1[v][a]';
            $p = Process::timeout(180)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', ...$inputs, '-filter_complex', $filter, '-map', '[v]', '-map', '[a]', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-c:a', 'aac', $path]);
            if (! $p->successful() || ! is_file($path)) throw new RuntimeException('The take could not be joined.');
        }
        $lines = collect($shot['segments'] ?? [])->flatMap(fn ($x) => $x['lines'] ?? [])->all();
        return ['path' => $path, 'mime' => 'video/mp4', 'title' => 'UGC take · '.Str::limit(implode(' ', $lines), 40, '…'), 'provider_id' => 'take-'.$tag,
            'line' => implode(' ', $lines), 'speech_mode' => ($shot['speech_mode'] ?? '') === 'cloned_lipsync' ? 'cloned_lipsync' : 'native', 'engine' => $engine,
            'speech_check' => $this->speechCheck($path, implode(' ', $lines))];
    }

    /**
     * Did the take say every approved word? The delivered audio is transcribed and aligned in order with the script;
     * approved words it never says are listed. A transcript that could not be made is "unverified", never a pass.
     */
    public function speechCheck(string $path, string $approved): array
    {
        $norm = fn ($t) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $t));
        $want = array_values(array_filter(array_map($norm, preg_split('/\s+/u', $approved, -1, PREG_SPLIT_NO_EMPTY))));
        try {
            $r = app(\App\Services\Media\MediaTranscriptionService::class)->transcribeLocalMediaWithTimestamps($path, 'video/mp4');
            if (($r['provider_key'] ?? '') === 'local_fallback' || empty($r['words'])) return ['status' => 'unverified', 'missing' => []];
            $heard = array_values(array_filter(array_map(fn ($w) => $norm($w['text'] ?? ''), (array) $r['words'])));
        } catch (\Throwable) { return ['status' => 'unverified', 'missing' => []]; }
        return ['status' => ($missing = self::missingWords($want, $heard)) ? 'missing_words' : 'ok', 'missing' => $missing];
    }

    /** Approved words not matched, in order, by what was heard (the longest common subsequence). */
    public static function missingWords(array $want, array $heard): array
    {
        $n = count($want); $m = count($heard);
        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) for ($j = $m - 1; $j >= 0; $j--)
            $dp[$i][$j] = $want[$i] === $heard[$j] ? $dp[$i + 1][$j + 1] + 1 : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
        $missing = []; $i = 0; $j = 0;
        while ($i < $n) {
            if ($j < $m && $want[$i] === $heard[$j]) { $i++; $j++; }
            elseif ($j < $m && $dp[$i][$j + 1] >= $dp[$i + 1][$j]) $j++;
            else { $missing[] = $want[$i]; $i++; }
        }
        return $missing;
    }

    /** Upload bytes to Replicate's file store so a model can read a private image. */
    private function replicateUpload(string $bytes, string $mime): string
    {
        if ($bytes === '') throw new RuntimeException('The character image could not be read.');
        $r = Http::withToken((string) config('services.replicate.api_token'))->timeout(60)->attach('content', $bytes, (str_starts_with($mime, 'video/') ? 'video.' : (str_starts_with($mime, 'audio/') ? 'audio.' : 'image.')).(['image/jpeg' => 'jpg', 'image/webp' => 'webp', 'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'audio/wav' => 'wav', 'audio/mpeg' => 'mp3'][$mime] ?? 'png'), ['Content-Type' => $mime])
            ->post('https://api.replicate.com/v1/files');
        $url = $r->json('urls.get');
        if (! $r->successful() || ! is_string($url)) throw new RuntimeException('The character image could not be prepared for the model.');
        return $url;
    }

    /**
     * Music models sometimes finish the song early and leave silence. Keep the
     * audible part, loop it with a crossfade until the bed covers the video,
     * and fade out over the last second.
     */
    public static function fillMusic(string $path, int $seconds, string $dir): string
    {
        $r = Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-nostats', '-i', $path, '-af', 'silencedetect=n=-40dB:d=1', '-f', 'null', '-']);
        $log = $r->errorOutput().$r->output();
        $total = (float) trim(Process::timeout(20)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $path])->output());
        $audible = $total;
        // A silence that runs to the end of the file (ffmpeg reports its end at EOF) is the early ending.
        preg_match_all('/silence_start: ([0-9.]+)/', $log, $s);
        preg_match_all('/silence_end: ([0-9.]+)/', $log, $e);
        if ($s[1] && (count($s[1]) > count($e[1]) || (float) end($e[1]) >= $total - 0.25)) $audible = (float) end($s[1]);
        if ($audible >= $seconds - 0.5 || $audible < 3) {
            $out = $dir.'/music-bed.wav';
            Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $path, '-t', (string) $seconds, '-af', 'afade=t=out:st='.max(0, $seconds - 1).':d=1', $out]);
            return is_file($out) ? $out : $path;
        }
        $body = $dir.'/music-body.wav';
        Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $path, '-t', (string) round($audible, 2), $body]);
        $chain = $body; $len = $audible; $i = 0;
        while ($len < $seconds + 1 && $i < 8) {
            $next = $dir.'/music-loop-'.(++$i).'.wav';
            Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $chain, '-i', $body, '-filter_complex', 'acrossfade=d=0.8', $next]);
            if (! is_file($next)) break;
            $chain = $next; $len += $audible - 0.8;
        }
        $out = $dir.'/music-bed.wav';
        Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $chain, '-t', (string) $seconds, '-af', 'afade=t=out:st='.max(0, $seconds - 1).':d=1', $out]);
        return is_file($out) ? $out : $path;
    }

    /**
     * One Stable Audio file holding every cue, separated by silence, then
     * mapped into cues by silence detection. One $0.20 call instead of one per cue.
     */
    private function soundSheet(string $description, string $dir): array
    {
        $names = array_values(array_slice(array_filter(array_map('trim', preg_split('/[,;\n]+/', preg_replace('/^[^:]*:\s*/', '', $description)))), 0, 6)) ?: ['soft UI click', 'quick whoosh', 'light pop'];
        $url = $this->replicate('stability-ai/stable-audio-2.5', ['prompt' => 'Sound design sheet: '.count($names).' distinct one-shot sound effects, each 0.4 to 1 second long, separated by one and a half seconds of complete silence, in this order: '.implode('; ', $names).'. Each effect is a single clear sound, not a rhythm or loop. No music, no voice.',
            'duration' => (int) min(20, count($names) * 2 + 1), 'steps' => 8]);
        $raw = $this->fetch($url, $dir.'/sfx.audio');
        $wav = $dir.'/sfx.wav';
        if (! Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $raw, '-ac', '2', '-ar', '44100', $wav])->successful()) throw new RuntimeException('The sound effects could not be prepared.');
        $r = Process::timeout(60)->run(['ffmpeg', '-hide_banner', '-nostats', '-i', $wav, '-af', 'silencedetect=n=-40dB:d=0.25', '-f', 'null', '-']);
        preg_match_all('/silence_(start|end): ([0-9.]+)/', $r->errorOutput().$r->output(), $m, PREG_SET_ORDER);
        $d = Process::timeout(20)->run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $wav]);
        $total = (float) trim($d->output());
        $sounds = self::cueRanges($m, $total);
        if (! $sounds) throw new RuntimeException('No distinct sound effects were produced.');
        $cues = array_map(fn ($s, $i) => ['name' => $names[$i] ?? 'sound '.($i + 1), 'start' => $s[0], 'end' => $s[1]], array_slice($sounds, 0, 6), array_keys(array_slice($sounds, 0, 6)));
        return ['path' => $wav, 'mime' => 'audio/x-wav', 'title' => 'Sound effects · '.implode(', ', array_slice($names, 0, 3)), 'provider_id' => 'sfx-'.Str::uuid(), 'cues' => $cues];
    }

    /**
     * Sound ranges from silencedetect events: fragments closer than 0.35 s
     * merge into one cue, and specks under 0.15 s are dropped.
     *
     * @param array<int, array{0:string,1:string,2:string}> $events
     */
    public static function cueRanges(array $events, float $total): array
    {
        $raw = []; $at = 0.0; $silent = false;
        foreach ($events as $e) {
            if ($e[1] === 'start') { if ((float) $e[2] - $at > 0.01) $raw[] = [$at, (float) $e[2]]; $silent = true; }
            else { $at = (float) $e[2]; $silent = false; }
        }
        // Sound runs to the end only if the file does not finish in silence.
        if (! $silent && $total - $at > 0.01) $raw[] = [$at, $total];
        $merged = [];
        foreach ($raw as $r) {
            if ($merged && $r[0] - $merged[count($merged) - 1][1] < 0.35) $merged[count($merged) - 1][1] = $r[1];
            else $merged[] = $r;
        }
        return array_values(array_map(fn ($r) => [round($r[0], 2), round($r[1], 2)], array_filter($merged, fn ($r) => $r[1] - $r[0] >= 0.15)));
    }

    /** Run an official Replicate model and return its output URL. */
    private function replicate(string $model, array $input, int $seconds = 240): string
    {
        $token = (string) config('services.replicate.api_token');
        if ($token === '') throw new RuntimeException('The media provider is not configured.');
        $http = fn () => Http::withToken($token)->acceptJson()->timeout(90);
        $res = $http()->withHeaders(['Prefer' => 'wait=60'])->post('https://api.replicate.com/v1/models/'.$model.'/predictions', ['input' => $input]);
        // Community models are run by version id, not by name.
        if ($res->status() === 404) {
            $version = $http()->get('https://api.replicate.com/v1/models/'.$model)->json('latest_version.id');
            if (! is_string($version) || $version === '') throw new RuntimeException('The '.explode('/', $model)[1].' model is not available.');
            $res = $http()->withHeaders(['Prefer' => 'wait=60'])->post('https://api.replicate.com/v1/predictions', ['version' => $version, 'input' => $input]);
        }
        $p = $res->json();
        $name = explode('/', $model)[1];
        // Replicate puts an API error's message in detail (a 402 for credit, 401 for the key, 422 for bad input), a
        // failed prediction's in error. A refused request (4xx) made nothing: a known failure, never a credit hold.
        if (! $res->successful()) {
            $why = 'The '.$name.' model could not start ('.$res->status().'): '.mb_substr((string) ($p['detail'] ?? $p['error'] ?? $res->body()), 0, 160);
            throw \App\Services\Generation\ProviderFailed::rejectedAtStart($res->status()) ? new \App\Services\Generation\ProviderFailed($why) : new RuntimeException($why);
        }
        $deadline = time() + $seconds;
        while (in_array($p['status'] ?? '', ['starting', 'processing'], true) && time() < $deadline) {
            sleep(2);
            // Checking on a job only reads it: a network drop is waited out, never a reason to hold the run.
            $p = NetRetry::run(fn () => $http()->get('https://api.replicate.com/v1/predictions/'.($p['id'] ?? '')), true)->json();
        }
        // Past the deadline the job is cancelled rather than left running at our cost; once cancelled, its outcome is known.
        if (in_array($p['status'] ?? '', ['starting', 'processing'], true) && ($p['id'] ?? '') !== '') {
            $c = $http()->post('https://api.replicate.com/v1/predictions/'.$p['id'].'/cancel')->json();
            if (is_array($c) && isset($c['status'])) $p = $c;
        }
        if (in_array($p['status'] ?? '', ['failed', 'canceled'], true)) throw new \App\Services\Generation\ProviderFailed('The '.$name.' model did not finish: '.mb_substr((string) ($p['error'] ?? $p['status']), 0, 160).'.');
        if (($p['status'] ?? '') !== 'succeeded') throw new RuntimeException('The '.$name.' model did not finish: '.(($p['error'] ?? null) ? mb_substr((string) $p['error'], 0, 120) : ($p['status'] ?? 'no response')).'.');
        $out = is_array($p['output'] ?? null) ? ($p['output'][0] ?? null) : ($p['output'] ?? null);
        if (! is_string($out) || ! str_starts_with($out, 'https://')) throw new RuntimeException('The model returned no file.');
        return $out;
    }

    /** The workspace's pronunciations that the text uses: [{written, spoken}] (the listening check holds the voice to them). */
    public static function pronunciationsIn(string $text, int $workspaceId): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('create_pronunciations')) return [];
        return \Illuminate\Support\Facades\DB::table('create_pronunciations')->where('workspace_id', $workspaceId)->get(['written', 'spoken'])
            ->filter(fn ($p) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($p->written, '/').'(?![\p{L}\p{N}])/iu', $text))
            ->map(fn ($p) => ['written' => $p->written, 'spoken' => $p->spoken])->values()->all();
    }

    /** Apply the workspace's pronunciations to spoken text only (whole words, any case). */
    public static function pronounce(string $text, int $workspaceId): string
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('create_pronunciations')) return $text;
        foreach (\Illuminate\Support\Facades\DB::table('create_pronunciations')->where('workspace_id', $workspaceId)->get() as $p) {
            $text = preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($p->written, '/').'(?![\p{L}\p{N}])/iu', $p->spoken, $text);
        }
        return $text;
    }

    private function music(string $q, array $ctx, string $dir): array
    {
        $words = array_values(array_filter(preg_split('/\W+/', mb_strtolower($q)), fn ($w) => mb_strlen($w) > 2));
        $tracks = Asset::where('workspace_id', $ctx['workspace_id'])->where('asset_type', 'music')->where('status', 'active')->limit(50)->get();
        if ($tracks->isEmpty()) throw new RuntimeException('The music library is empty in this workspace.');
        $best = $tracks->sortByDesc(fn ($a) => collect($words)->sum(fn ($w) => (str_contains(mb_strtolower((string) $a->title), $w) ? 3 : 0) + (str_contains(mb_strtolower((string) $a->description), $w) ? 2 : 0)))->first();
        $url = app(StorageService::class)->isManagedUrl((string) $best->storage_url) ? app(StorageService::class)->url((string) $best->storage_url) : (string) $best->storage_url;
        $path = $this->fetch($url, $dir.'/music.mp3');
        return ['path' => $path, 'mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($path), 'title' => 'Music · '.Str::limit((string) $best->title, 60, '…'), 'provider_id' => 'music-'.$best->id];
    }

    /** Colours and fonts go to the agent as facts; the logo, if any, becomes a usable file. */
    private function brand(array $ctx, string $dir): array
    {
        $kit = BrandKit::where('workspace_id', $ctx['workspace_id'])->orderBy('id')->first();
        if (! $kit) throw new RuntimeException('This workspace has no brand kit yet.');
        $brand = array_filter(['name' => $kit->name, 'colors' => array_values(array_filter([$kit->primary_color, $kit->secondary_color, $kit->accent_color])),
            'fonts' => array_values(array_filter([$kit->font_primary, $kit->font_secondary]))]);
        $logo = $kit->logo_asset_id ? Asset::find($kit->logo_asset_id) : null;
        if (! $logo?->storage_url) return ['path' => '', 'mime' => '', 'title' => 'Brand kit · '.$kit->name, 'provider_id' => 'brand-'.$kit->id, 'brand' => $brand];
        $url = app(StorageService::class)->isManagedUrl((string) $logo->storage_url) ? app(StorageService::class)->url((string) $logo->storage_url) : (string) $logo->storage_url;
        $path = $this->fetch($url, $dir.'/logo.img');
        return ['path' => $path, 'mime' => (new \finfo(FILEINFO_MIME_TYPE))->file($path), 'title' => 'Logo · '.$kit->name, 'provider_id' => 'brand-'.$kit->id, 'brand' => $brand];
    }

    private function fetch(string $url, string $path): string
    {
        // A clip pollJob() already downloaded from OpenRouter (its link needs our key).
        if (\App\Services\Generation\Video\OpenRouterVideoAdapter::isOwnDownload($url)) {
            rename($url, $path);
            if (filesize($path) > (int) config('create.input_file_bytes')) throw new RuntimeException('The media file is larger than 100 MB.');
            return $path;
        }
        // Our own storage (minio://, b2://): read it directly, never over HTTP.
        $storage = app(StorageService::class);
        if ($storage->isManagedUrl($url)) {
            $bytes = $storage->get($url);
            if (! is_string($bytes) || $bytes === '') throw new RuntimeException('The media file could not be read from storage.');
            file_put_contents($path, $bytes);
            if (filesize($path) > (int) config('create.input_file_bytes')) throw new RuntimeException('The media file is larger than 100 MB.');
            return $path;
        }
        abort_unless(str_starts_with($url, 'https://') || app()->environment(['local', 'testing']), 422, 'Media must come from a secure address.');
        // A network blip (a host that briefly does not resolve) is retried; still failing, the finished output is lost to us.
        try { $r = NetRetry::run(fn () => Http::timeout(120)->get($url), true); }
        catch (\Illuminate\Http\Client\ConnectionException) { throw new OutputUnavailable('The finished file could not be downloaded from the provider. Nothing was charged; try again.'); }
        if (! $r->successful() || strlen($r->body()) === 0) throw new RuntimeException('The media file could not be downloaded.');
        file_put_contents($path, $r->body());
        if (filesize($path) > (int) config('create.input_file_bytes')) throw new RuntimeException('The media file is larger than 100 MB.');
        return $path;
    }
}
