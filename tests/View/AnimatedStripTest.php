<?php

namespace Tests\View;

use App\Board\AnimatedStrip;
use PHPUnit\Framework\TestCase;

/** An animated image cut into a strip of still frames, with its loop's duration. */
class AnimatedStripTest extends TestCase
{
    private string $gif;

    protected function setUp(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('imagick absent: the board plays the image as it is');
        }
        $this->gif = 'img/test_strip_' . uniqid() . '.gif';
        $animation = new \Imagick();
        foreach ([['red', 1], ['blue', 30], ['green', 30]] as [$colour, $delay]) {
            $frame = new \Imagick();
            $frame->newImage(4, 4, $colour, 'gif');
            $frame->setImageDelay($delay);
            $animation->addImage($frame);
        }
        $animation->writeImages($this->gif, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->gif)) {
            @unlink($this->gif);
            array_map('unlink', glob(AnimatedStrip::DIR . '/' . preg_replace('#[^\w-]+#', '_', $this->gif) . '-*') ?: []);
        }
    }

    public function testTheFramesStackUnderOneAnotherAtTheBrowsersPace(): void
    {
        $strip = AnimatedStrip::of($this->gif);

        $this->assertNotNull($strip);
        $this->assertSame(3, $strip['frames']);
        $this->assertSame(0.7, $strip['seconds'], 'a hundredth of a second plays as a tenth, as in browsers');
        $this->assertStringStartsWith('strip.php?img=' . rawurlencode($this->gif) . '&v=', $strip['strip']);
        $sheet = new \Imagick((string) AnimatedStrip::file($this->gif));
        $this->assertSame([4, 12], [$sheet->getImageWidth(), $sheet->getImageHeight()]);
    }

    public function testAStillImageHasNoStrip(): void
    {
        $still = 'img/test_still_' . uniqid() . '.png';
        $image = new \Imagick();
        $image->newImage(4, 4, 'red', 'png');
        $image->writeImage($still);
        try {
            $this->assertNull(AnimatedStrip::of($still));
        } finally {
            unlink($still);
            array_map('unlink', glob(AnimatedStrip::DIR . '/' . preg_replace('#[^\w-]+#', '_', $still) . '-*') ?: []);
        }
    }
}
