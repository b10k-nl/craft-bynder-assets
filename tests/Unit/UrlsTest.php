<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\services\Urls;
use b10k\dam\Transform;
use PHPUnit\Framework\TestCase;

final class UrlsTest extends TestCase
{
    public function testCraftTransformBecomesCoreTransform(): void
    {
        $t = Urls::toTransform(['width' => 800, 'height' => 600, 'mode' => 'crop', 'position' => 'top-left', 'format' => 'webp', 'quality' => 70]);

        $this->assertNotNull($t);
        $this->assertSame(800, $t->width);
        $this->assertSame(600, $t->height);
        $this->assertSame(Transform::MODE_FILL, $t->mode);
        $this->assertSame('top-left', $t->position);
        $this->assertSame('webp', $t->format);
        $this->assertSame(70, $t->quality);
    }

    public function testCraftModes(): void
    {
        $this->assertSame(Transform::MODE_FIT, Urls::toTransform(['width' => 100, 'mode' => 'fit'])?->mode);
        $this->assertSame(Transform::MODE_SCALE, Urls::toTransform(['width' => 100, 'mode' => 'stretch'])?->mode);
        $this->assertSame(Transform::MODE_FIT, Urls::toTransform(['width' => 100, 'mode' => 'letterbox'])?->mode);
    }

    public function testUnsupportedFormatIsDropped(): void
    {
        $t = Urls::toTransform(['width' => 100, 'format' => 'gif']);

        $this->assertSame(100, $t?->width);
        $this->assertNull($t?->format);
    }

    public function testNothingToTransform(): void
    {
        $this->assertNull(Urls::toTransform(null));
        $this->assertNull(Urls::toTransform([]));
    }
}
