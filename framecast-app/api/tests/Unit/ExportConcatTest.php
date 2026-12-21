<?php

namespace Tests\Unit;

use App\Traits\RendersExportScenes;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** 2026-12-21: a 48-scene export timed out encoding the join in one pass; matching segments are now joined by copy. */
class ExportConcatTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! is_executable('/usr/bin/ffmpeg')) $this->markTestSkipped('ffmpeg not installed');
        $this->dir = sys_get_temp_dir().'/concat-test-'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** A segment like the export renders: 30 fps H.264 with AAC, the sound a little longer or shorter than the picture. */
    private function segment(int $i, float $video, float $audio, int $channels, int $rate = 30): string
    {
        $path = sprintf('%s/segment-%03d.mp4', $this->dir, $i);
        (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', "testsrc=size=320x180:rate={$rate}:duration={$video}",
            '-f', 'lavfi', '-i', "sine=frequency=".(300 + $i * 50).":duration={$audio}", '-ac', (string) $channels,
            '-r', (string) $rate, '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-ar', '44100', $path]))->mustRun();

        return $path;
    }

    private function joiner(): object
    {
        return new class {
            use RendersExportScenes;

            public function join(array $paths, string $out, string $dir): void { $this->concatSegments($paths, $out, $dir); }
            public function length(string $path, string $stream): float
            {
                $p = new Process(['ffprobe', '-v', 'error', '-select_streams', $stream, '-show_entries', 'stream=duration', '-of', 'csv=p=0', $path]);
                $p->mustRun();
                return (float) trim($p->getOutput());
            }
        };
    }

    public function test_matching_segments_are_joined_by_copy_with_sound_held_to_each_picture(): void
    {
        // Mono and stereo sound, some longer and some shorter than their picture: the join still lines up.
        $paths = [$this->segment(0, 2, 2.4, 1), $this->segment(1, 3, 2.5, 2), $this->segment(2, 2, 2.3, 1)];
        $out = $this->dir.'/out.mp4';
        $j = $this->joiner();
        $j->join($paths, $out, $this->dir);

        $this->assertFileExists($out);
        $this->assertFileDoesNotExist($this->dir.'/concat-video.mp4', 'intermediate files are removed');
        $this->assertEqualsWithDelta(7.0, $j->length($out, 'v:0'), 0.1);
        $this->assertEqualsWithDelta(7.0, $j->length($out, 'a:0'), 0.1, 'sound follows the pictures, not its own lengths');
    }

    public function test_segments_with_a_different_picture_format_are_left_to_the_encoding_join(): void
    {
        $paths = [$this->segment(0, 2, 2, 2), $this->segment(1, 2, 2, 2, 25)];
        $dir = $this->dir;
        $this->assertFalse((fn () => $this->concatByCopy($paths, $dir.'/x.mp4', $dir))->call($this->joiner()));
        $this->assertFileDoesNotExist($dir.'/x.mp4');
    }
}
