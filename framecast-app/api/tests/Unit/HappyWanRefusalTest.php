<?php

namespace Tests\Unit;

use App\Services\Generation\Video\ReplicateI2VAdapter;
use PHPUnit\Framework\TestCase;

class HappyWanRefusalTest extends TestCase
{
    public function test_a_safety_refusal_of_the_finished_clip_says_so_plainly(): void
    {
        $say = fn (array $state) => (new \ReflectionMethod(ReplicateI2VAdapter::class, 'sketchFailure'))->invoke(null, $state, 'happywan');
        $refused = $say(['status' => 'failed', 'error' => '{"name": "DataInspectionFailed", "code": 400, "message": "Green net check rejected audio_sync (output)"}']);
        $this->assertStringContainsString("HappyWan's safety check refused the finished clip", $refused);
        $this->assertStringContainsString('not charged', $refused);
        $this->assertStringNotContainsString('{', $refused);
        $this->assertStringStartsWith('The video model failed: timeout', $say(['status' => 'failed', 'error' => 'timeout']));
    }
}
