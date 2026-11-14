<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\api\BynderMedia;
use PHPUnit\Framework\TestCase;

/**
 * Shapes follow the v4 `/api/v4/media/` schema; URLs follow what the
 * b10k sandbox portal returned through UCV.
 */
final class BynderMediaTest extends TestCase
{
    /**
     * @return array<string,mixed>
     */
    private function item(array $overrides = []): array
    {
        return array_replace([
            'id' => '32DFC43A-CDE0-4F17-B4F7AB9A9B6327CD',
            'name' => 'Generated Image July 15, 2026 - 12_03PM (5)',
            'type' => 'image',
            'extension' => ['png'],
            'width' => 2048,
            'height' => 1152,
            'fileSize' => 3145728,
            'dateModified' => '2026-11-12T09:30:00Z',
            'description' => 'Bottle on a rock in a stream',
            'copyright' => '© b10k',
            'tags' => ['website', 'summer'],
            'isPublic' => true,
            'limited' => false,
            'thumbnails' => [
                'mini' => 'https://b10k-sandbox.bynder.com/asset/32dfc43a/thumbnail/mini-x',
                'thul' => 'https://b10k-sandbox.bynder.com/asset/32dfc43a/thumbnail/thul-x',
                'webimage' => 'https://b10k-sandbox.bynder.com/asset/32dfc43a/thumbnail/webimage-x',
            ],
            'transformBaseUrl' => 'https://b10k-sandbox.bynder.com/transform/32dfc43a/Generated-Image-July-15-2026-12_03PM-5',
            'original' => null,
        ], $overrides);
    }

    public function testFromApi(): void
    {
        $m = BynderMedia::fromApi($this->item());

        $this->assertNotNull($m);
        $this->assertSame('png', $m->extension);
        $this->assertSame(2048, $m->width);
        $this->assertSame(1152, $m->height);
        $this->assertSame(3145728, $m->fileSize);
        $this->assertSame(strtotime('2026-11-12T09:30:00Z'), $m->dateModified);
        $this->assertSame(['website', 'summer'], $m->tags);
        $this->assertTrue($m->isPublic);
        $this->assertNull($m->original);
    }

    public function testFilename(): void
    {
        $this->assertSame('Generated-Image-July-15-2026-12_03PM-5.png', BynderMedia::fromApi($this->item())?->filename());
        $this->assertSame('Brochure.pdf', BynderMedia::fromApi($this->item(['name' => 'Brochure.PDF', 'extension' => ['pdf']]))?->filename());
        $this->assertNull(BynderMedia::fromApi($this->item(['extension' => []]))?->filename());
        $this->assertSame('ABC.jpg', BynderMedia::fromApi($this->item(['id' => 'ABC', 'name' => '???', 'extension' => ['jpg']]))?->filename());
    }

    public function testImageUrlIsTheDatBase(): void
    {
        $m = BynderMedia::fromApi($this->item());

        $this->assertSame('https://b10k-sandbox.bynder.com/transform/32dfc43a/Generated-Image-July-15-2026-12_03PM-5', $m?->url());
        $this->assertSame('https://b10k-sandbox.bynder.com/asset/32dfc43a/thumbnail/thul-x', $m?->thumbnailUrl());
    }

    public function testOtherTypesUseTheOriginalOrWebImage(): void
    {
        $video = BynderMedia::fromApi($this->item(['type' => 'video', 'extension' => ['mp4'], 'transformBaseUrl' => null, 'original' => 'https://cdn/x.mp4']));
        $private = BynderMedia::fromApi($this->item(['type' => 'document', 'extension' => ['pdf'], 'transformBaseUrl' => null]));

        $this->assertSame('https://cdn/x.mp4', $video?->url());
        $this->assertSame('https://b10k-sandbox.bynder.com/asset/32dfc43a/thumbnail/webimage-x', $private?->url());
    }

    public function testDatBaseAmongThumbnails(): void
    {
        $m = BynderMedia::fromApi($this->item([
            'transformBaseUrl' => null,
            'thumbnails' => ['transformBaseUrl' => 'https://cdn/transform/x'],
        ]));

        $this->assertSame('https://cdn/transform/x', $m?->transformBaseUrl);
    }

    public function testRejectsItemsWithoutId(): void
    {
        $this->assertNull(BynderMedia::fromApi(['name' => 'x']));
    }

    public function testUnknownTypeBecomesDocument(): void
    {
        $this->assertSame('document', BynderMedia::fromApi($this->item(['type' => 'archive']))?->type);
    }

    public function testMetaproperties(): void
    {
        $media = BynderMedia::fromApi($this->item([
            'property_AltText' => ['Cyclist on a gravel road at dusk'],
            'property_Season' => ['Summer', 'Autumn'],
            'property_Empty' => [],
            'property_Note' => 'Single value',
        ]));

        self::assertSame('Cyclist on a gravel road at dusk', $media?->property('AltText'));
        self::assertSame('Cyclist on a gravel road at dusk', $media?->property('property_AltText'));
        self::assertSame('Cyclist on a gravel road at dusk', $media?->property('alttext'));
        self::assertSame('Summer, Autumn', $media?->property('Season'));
        self::assertSame('Single value', $media?->property('Note'));
        self::assertNull($media?->property('Empty'));
        self::assertNull($media?->property('Missing'));
        self::assertNull($media?->property(''));
    }

    public function testVideoPlaysFromPreview(): void
    {
        $media = BynderMedia::fromApi($this->item([
            'type' => 'video',
            'extension' => ['mov'],
            'original' => null,
            'transformBaseUrl' => null,
            'videoPreviewURLs' => [
                'https://b10k-sandbox.bynder.com/m/abc/original/clip.webm',
                'https://b10k-sandbox.bynder.com/m/abc/original/clip.mp4',
                'javascript:alert(1)',
            ],
        ]));

        $this->assertSame('https://b10k-sandbox.bynder.com/m/abc/original/clip.mp4', $media?->url());
    }

    public function testVideoWithoutPreviewFallsBack(): void
    {
        $media = BynderMedia::fromApi($this->item(['type' => 'video', 'original' => 'https://cdn/clip.mp4', 'transformBaseUrl' => null]));

        $this->assertSame('https://cdn/clip.mp4', $media?->url());
    }
}
