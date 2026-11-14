<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\BynderProvider;
use b10k\dam\Asset;
use b10k\dam\ProviderRegistry;
use b10k\dam\Transform;
use PHPUnit\Framework\TestCase;

/**
 * The payload below follows the fields documented for Universal Compact View.
 * The exact `files` derivative names (`transformBaseUrl`, `webImage`,
 * `thumbnail`) still need checking against a real portal.
 */
final class BynderProviderTest extends TestCase
{
    private BynderProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new BynderProvider();
        ProviderRegistry::reset();
        ProviderRegistry::register($this->provider);
    }

    /**
     * @return array<string,mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'id' => 'QXNzZXRfMTIz',
            'databaseId' => 'A1B2C3D4-0000-4000-8000-000000000001',
            'name' => 'Spring campaign hero',
            'type' => 'IMAGE',
            'description' => 'Rider on a gravel road at sunrise',
            'copyright' => '© Acme 2026',
            'tags' => ['spring', 'gravel', 'spring'],
            'isLimitedUse' => true,
            'width' => 4000,
            'height' => 2000,
            'extensions' => ['jpg'],
            'originalUrl' => 'https://acme.bynder.com/m/abc/original/hero.jpg',
            'files' => [
                'thumbnail' => ['url' => 'https://acme-cdn.bynder.com/m/abc/thul-hero.jpg', 'width' => 250, 'height' => 125],
                'webImage' => ['url' => 'https://acme-cdn.bynder.com/m/abc/webimage-hero.jpg', 'width' => 800, 'height' => 400],
                'transformBaseUrl' => ['url' => 'https://acme-cdn.bynder.com/transform/abc/hero'],
            ],
        ], $overrides);
    }

    private function asset(array $overrides = []): Asset
    {
        $asset = $this->provider->normalize($this->payload($overrides));
        $this->assertNotNull($asset);

        return $asset;
    }

    public function testNormalize(): void
    {
        $asset = $this->asset();

        $this->assertSame('bynder', $asset->provider);
        $this->assertSame('A1B2C3D4-0000-4000-8000-000000000001', $asset->id);
        $this->assertSame('Spring campaign hero', $asset->name);
        $this->assertSame(Asset::TYPE_IMAGE, $asset->type);
        $this->assertSame('https://acme-cdn.bynder.com/m/abc/webimage-hero.jpg', $asset->url);
        $this->assertSame('https://acme-cdn.bynder.com/m/abc/thul-hero.jpg', $asset->thumbnailUrl);
        $this->assertSame(4000, $asset->width);
        $this->assertSame(2000, $asset->height);
        $this->assertSame('jpg', $asset->extension);
        $this->assertSame('Rider on a gravel road at sunrise', $asset->getAlt());
        $this->assertSame('© Acme 2026', $asset->copyright);
        $this->assertSame(['spring', 'gravel'], $asset->tags);
        $this->assertTrue($asset->isLimitedUse());
        $this->assertSame('https://acme-cdn.bynder.com/transform/abc/hero', $asset->data('datUrl'));
        $this->assertSame('QXNzZXRfMTIz', $asset->data('ucvId'));
    }

    public function testStoredAssetSurvivesRoundTrip(): void
    {
        $asset = $this->asset();

        $this->assertEquals($asset, Asset::fromArray(json_decode(json_encode($asset), true)));
    }

    public function testNormalizeRejectsUnusablePayloads(): void
    {
        $this->assertNull($this->provider->normalize(['name' => 'no id']));
        $this->assertNull($this->provider->normalize(['databaseId' => 'x', 'files' => []]));
    }

    public function testFallbacks(): void
    {
        $asset = $this->provider->normalize([
            'id' => 'gql-only',
            'type' => 'document',
            'originalUrl' => 'https://acme.bynder.com/m/x/original/Brochure.PDF',
            'tags' => [['name' => 'print']],
        ]);

        $this->assertNotNull($asset);
        $this->assertSame('gql-only', $asset->id);
        $this->assertSame('gql-only', $asset->name);
        $this->assertSame(Asset::TYPE_DOCUMENT, $asset->type);
        $this->assertSame('https://acme.bynder.com/m/x/original/Brochure.PDF', $asset->url);
        $this->assertSame('pdf', $asset->extension);
        $this->assertSame(['print'], $asset->tags);
        $this->assertFalse($this->provider->supportsTransforms($asset));
    }

    public function testCustomDerivativeNames(): void
    {
        $provider = new BynderProvider(urlDerivative: 'Web', transformDerivative: 'DAT');

        $asset = $provider->normalize($this->payload(['files' => [
            'Web' => ['url' => 'https://cdn/web.jpg'],
            'DAT' => ['url' => 'https://cdn/transform/x'],
        ]]));

        $this->assertSame('https://cdn/web.jpg', $asset?->url);
        $this->assertSame('https://cdn/transform/x', $asset?->data('datUrl'));
    }

    public function testFillTransform(): void
    {
        $url = $this->asset()->transform(['width' => 800, 'height' => 600, 'format' => 'webp', 'quality' => 80]);

        $this->assertSame(
            'https://acme-cdn.bynder.com/transform/abc/hero?io=transform:fill,width:800,height:600,gravity:center&format=webp&quality=80',
            $url,
        );
    }

    public function testPositionBecomesGravity(): void
    {
        $url = $this->asset()->transform(['width' => 400, 'height' => 400, 'position' => 'top-left']);

        $this->assertStringContainsString('gravity:topleft', $url);
    }

    public function testFitHasNoGravity(): void
    {
        $url = $this->asset()->transform(['width' => 400, 'height' => 400, 'mode' => 'fit']);

        $this->assertSame('https://acme-cdn.bynder.com/transform/abc/hero?io=transform:fit,width:400,height:400', $url);
    }

    public function testOneSideIsAProportionalScale(): void
    {
        $this->assertSame(
            'https://acme-cdn.bynder.com/transform/abc/hero?io=transform:scale,width:1000,height:500',
            $this->asset()->transform(['width' => 1000]),
        );
        $this->assertSame(
            'https://acme-cdn.bynder.com/transform/abc/hero?io=transform:scale,width:600,height:300',
            $this->asset()->transform(['height' => 300]),
        );
    }

    public function testNeverAsksForMoreThanTheOriginal(): void
    {
        // A square was asked for: still a square, as large as the 4000×2000 original allows.
        $url = $this->asset()->transform(['width' => 9000, 'height' => 9000]);
        $this->assertStringContainsString('width:2000,height:2000', $url);

        // Seen in srcset: 1600×800 from a 1376×768 original keeps 2:1.
        $asset = $this->provider->normalize($this->payload(['width' => 1376, 'height' => 768]));
        $this->assertNotNull($asset);
        $this->assertStringContainsString('width:1376,height:688', $asset->transform(['width' => 1600, 'height' => 800, 'mode' => 'crop']));

        // One side: capped, the other follows the original's shape.
        $this->assertStringContainsString('width:4000,height:2000', $this->asset()->transform(['width' => 9000]));
    }

    public function testFormatOnly(): void
    {
        $this->assertSame('https://acme-cdn.bynder.com/transform/abc/hero?format=avif', $this->asset()->transform(['format' => 'avif']));
    }

    public function testQualityIsDroppedForPngAndAvif(): void
    {
        $this->assertStringNotContainsString('quality', $this->asset()->transform(['width' => 100, 'format' => 'png', 'quality' => 50]));
    }

    public function testExistingQueryString(): void
    {
        $asset = $this->asset(['files' => ['transformBaseUrl' => ['url' => 'https://cdn/transform/x?v=2']]]);

        $this->assertSame('https://cdn/transform/x?v=2&io=transform:scale,width:100,height:50', $asset->transform(['width' => 100]));
    }

    public function testNoDatMeansPlainUrl(): void
    {
        $asset = $this->asset(['files' => ['webImage' => ['url' => 'https://cdn/web.jpg']]]);

        $this->assertSame('https://cdn/web.jpg', $asset->transform(['width' => 100]));
        $this->assertSame('', $asset->srcset());
    }

    public function testVideosAreNotTransformed(): void
    {
        $asset = $this->asset(['type' => 'VIDEO']);

        $this->assertFalse($asset->canTransform());
        $this->assertSame($asset->url, $asset->transform(['width' => 100]));
    }

    public function testSrcset(): void
    {
        $srcset = $this->asset()->srcset([800, 1600], ['format' => 'webp']);

        $this->assertSame(
            'https://acme-cdn.bynder.com/transform/abc/hero?io=transform:scale,width:800,height:400&format=webp 800w, '
            . 'https://acme-cdn.bynder.com/transform/abc/hero?io=transform:scale,width:1600,height:800&format=webp 1600w',
            $srcset,
        );
    }

    public function testDirectTransformObject(): void
    {
        $url = $this->provider->transformUrl($this->asset(), new Transform(width: 200, height: 200, mode: Transform::MODE_CROP, position: 'bottom-right'));

        $this->assertStringContainsString('io=transform:crop,width:200,height:200,gravity:bottomright', $url);
    }
}
