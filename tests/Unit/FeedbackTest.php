<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\api\BynderApi;
use b10k\bynderassets\api\BynderMedia;
use b10k\bynderassets\BynderProvider;
use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\services\Records;
use b10k\bynderassets\services\Urls;
use b10k\dam\Asset;
use b10k\dam\Transform;
use PHPUnit\Framework\TestCase;

/**
 * Focus points, metaproperty filters and images without DAT.
 */
final class FeedbackTest extends TestCase
{
    private function media(array $item = []): BynderMedia
    {
        $media = BynderMedia::fromApi($item + ['id' => 'A1', 'name' => 'Hero', 'type' => 'image', 'width' => 4000, 'height' => 2000]);
        self::assertNotNull($media);

        return $media;
    }

    public function testFocalPointInPixels(): void
    {
        $media = $this->media(['activeOriginalFocusPoint' => ['x' => 1000, 'y' => 500]]);

        self::assertSame(['x' => 0.25, 'y' => 0.25], $media->focalPoint);
        self::assertTrue($media->hasFocalPoint());
    }

    public function testFocalPointAsFractions(): void
    {
        self::assertSame(['x' => 0.7, 'y' => 0.3], $this->media(['focusPoint' => ['x' => 0.7, 'y' => 0.3]])->focalPoint);
    }

    public function testNoOrMiddleFocalPoint(): void
    {
        self::assertNull($this->media()->focalPoint);
        self::assertFalse($this->media()->hasFocalPoint());
        self::assertFalse($this->media(['activeOriginalFocusPoint' => ['x' => 2000, 'y' => 1000]])->hasFocalPoint());
        self::assertNull($this->media(['activeOriginalFocusPoint' => ['x' => 9000, 'y' => 10]])->focalPoint);
    }

    public function testFocalPointFromSingleAssetEndpoint(): void
    {
        // The media list has no focus point; the single-asset endpoint gives it, in pixels, decimals allowed.
        $listed = $this->media(['tags' => ['hero']]);
        self::assertNull($listed->focalPoint);

        $point = BynderMedia::focalPoint(['activeOriginalFocusPoint' => ['y' => 500.5, 'x' => 1000]], $listed->width, $listed->height);
        $media = $listed->withFocalPoint($point);

        self::assertSame(['x' => 0.25, 'y' => 0.2503], $media->focalPoint);
        self::assertTrue($media->hasFocalPoint());
        self::assertSame(['hero'], $media->tags);
        self::assertSame($listed->id, $media->id);
        self::assertSame(4000, $media->width);
    }

    public function testFocalPointKeptInRecord(): void
    {
        self::assertSame(['x' => 0.25, 'y' => 0.5], Records::focalPointOf(['data' => json_encode(['focalPoint' => ['x' => 0.25, 'y' => 0.5]])]));
        self::assertNull(Records::focalPointOf(['data' => json_encode(['focalPoint' => null])]));
    }

    private function datAsset(?array $focalPoint): Asset
    {
        return new Asset(
            provider: 'bynder',
            id: 'A1',
            name: 'hero.jpg',
            type: Asset::TYPE_IMAGE,
            url: 'https://cdn/transform/abc/hero',
            width: 4000,
            height: 2000,
            data: array_filter(['datUrl' => 'https://cdn/transform/abc/hero', 'focalPoint' => $focalPoint]),
        );
    }

    public function testCropFollowsFocalPoint(): void
    {
        $url = (new BynderProvider())->transformUrl($this->datAsset(['x' => 0.25, 'y' => 0.4]), Transform::fromArray(['width' => 800, 'height' => 800]));

        self::assertSame('https://cdn/transform/abc/hero?io=transform:fill,width:800,height:800&focuspoint=0.25,0.4', $url);
    }

    public function testResizeIgnoresFocalPoint(): void
    {
        $url = (new BynderProvider())->transformUrl($this->datAsset(['x' => 0.25, 'y' => 0.4]), Transform::fromArray(['width' => 800]));

        self::assertStringNotContainsString('focuspoint', $url);
    }

    public function testWithoutFocalPointGravityStays(): void
    {
        $url = (new BynderProvider())->transformUrl($this->datAsset(null), Transform::fromArray(['width' => 800, 'height' => 800]));

        self::assertStringContainsString('gravity:center', $url);
        self::assertStringNotContainsString('focuspoint', $url);
    }

    public function testMetapropertyFilters(): void
    {
        $fs = new BynderFs(['metaproperties' => [
            ['metaproperty' => 'Country', 'values' => 'Netherlands, Belgium'],
            ['metaproperty' => 'property_Brand', 'values' => 'Velo'],
            ['metaproperty' => '', 'values' => ''],
        ]]);

        self::assertSame(['Country' => ['Netherlands', 'Belgium'], 'Brand' => ['Velo']], $fs->getMetapropertyFilters());
        $query = $fs->getMediaQuery();
        self::assertSame('Netherlands,Belgium', $query['property_Country']);
        self::assertSame('Velo', $query['property_Brand']);
    }

    public function testEmptyTablePostIsNoFilter(): void
    {
        self::assertSame([], (new BynderFs(['metaproperties' => '']))->metaproperties);
    }

    /**
     * @return array<string,mixed>
     */
    private function row(?string $transformBaseUrl = 'https://cdn/transform/abc/hero'): array
    {
        return [
            'type' => 'image',
            'bynderId' => 'A1',
            'filename' => 'hero.jpg',
            'url' => 'https://cdn/transform/abc/hero',
            'transformBaseUrl' => $transformBaseUrl,
            'width' => 4000,
            'height' => 2000,
            'data' => json_encode(['thumbnails' => [
                'mini' => 'https://cdn/mini.jpg',
                'webimage' => 'https://cdn/webimage.jpg',
                'Hero' => 'https://cdn/hero.jpg',
            ]]),
        ];
    }

    public function testDerivativesMode(): void
    {
        $urls = new Urls();
        $fs = new BynderFs(['imageUrls' => BynderFs::IMAGES_DERIVATIVES]);

        self::assertFalse($urls->usesDat($this->row(), $fs));
        self::assertSame('https://cdn/webimage.jpg', $urls->derivativeUrl($this->row(), null, $fs));
        self::assertSame('https://cdn/hero.jpg', $urls->derivativeUrl($this->row(), 'hero', $fs));
        self::assertSame('https://cdn/webimage.jpg', $urls->derivativeUrl($this->row(), ['width' => 300], $fs));

        $fs->imageDerivative = 'mini';
        self::assertSame('https://cdn/mini.jpg', $urls->derivativeUrl($this->row(), null, $fs));
    }

    public function testNoDatUrlMeansDerivatives(): void
    {
        $urls = new Urls();

        self::assertTrue($urls->usesDat($this->row(), new BynderFs()));
        self::assertFalse($urls->usesDat($this->row(null), new BynderFs()));
    }

    public function testMetapropertyChoices(): void
    {
        $choices = BynderApi::parseMetaproperties([
            'Usage_Rights' => ['name' => 'Usage_Rights', 'label' => 'Usage Rights', 'options' => [
                ['name' => 'Royalty_Free', 'label' => 'Royalty-Free'],
                ['name' => 'Editorial', 'label' => 'Editorial'],
            ]],
            'Notes' => ['name' => 'Notes', 'label' => 'Notes', 'options' => []],
            'Country' => ['name' => 'Country', 'label' => '', 'options' => [['name' => 'NL', 'displayLabel' => 'Netherlands']]],
        ]);

        self::assertSame([
            ['name' => 'Country', 'label' => 'Country', 'options' => [['name' => 'NL', 'label' => 'Netherlands']]],
            ['name' => 'Usage_Rights', 'label' => 'Usage Rights', 'options' => [
                ['name' => 'Editorial', 'label' => 'Editorial'],
                ['name' => 'Royalty_Free', 'label' => 'Royalty-Free'],
            ]],
        ], $choices);
    }

    public function testTickedOptionsAndLabelNames(): void
    {
        $fs = new BynderFs(['metaproperties' => [
            ['metaproperty' => 'Usage Rights', 'values' => ['Royalty_Free', 'Editorial', '']],
            ['metaproperty' => '', 'values' => ''],
        ]]);

        self::assertSame([['metaproperty' => 'Usage Rights', 'values' => 'Royalty_Free, Editorial']], $fs->metaproperties);
        self::assertSame('Royalty_Free,Editorial', $fs->getMediaQuery()['property_Usage_Rights']);
    }

    public function testMetapropertyValuesKeptOneByOne(): void
    {
        $media = $this->media(['property_Asset_Sub-Type' => ['Corporate', 'Product', ' ', 'Product'], 'property_Year' => '2026']);

        self::assertSame(['Asset_Sub-Type' => ['Corporate', 'Product'], 'Year' => ['2026']], $media->propertyValues);
        self::assertSame('Corporate, Product', $media->properties['Asset_Sub-Type']);
    }
}
