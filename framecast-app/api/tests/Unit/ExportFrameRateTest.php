<?php

namespace Tests\Unit;

use App\Services\Export\ExportFrameRate;
use PHPUnit\Framework\TestCase;

/** 2026-12-21: 24 fps AI clips rendered at 30 fps showed every fourth frame twice; a customer called it choppy. */
class ExportFrameRateTest extends TestCase
{
    public function test_an_export_takes_the_rate_most_of_its_clips_were_made_at(): void
    {
        $this->assertSame(24, ExportFrameRate::choose([[24.0, 5], [24.0, 6], [30.0, 4]]), 'HappyWan-style clips');
        $this->assertSame(24, ExportFrameRate::choose([[23.976, 8]]));
        $this->assertSame(25, ExportFrameRate::choose([[25.0, 10], [24.0, 3]]));
        $this->assertSame(30, ExportFrameRate::choose([[29.97, 8], [60.0, 4], [24.0, 5]]), 'by screen time');
    }

    public function test_an_export_with_no_clips_stays_at_30(): void
    {
        $this->assertSame(30, ExportFrameRate::choose([]));
    }
}
