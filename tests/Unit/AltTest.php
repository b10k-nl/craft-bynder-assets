<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\api\BynderMedia;
use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\services\Records;
use PHPUnit\Framework\TestCase;

final class AltTest extends TestCase
{
    private function media(array $item = []): BynderMedia
    {
        $media = BynderMedia::fromApi($item + [
            'id' => 'A1',
            'name' => 'Gravel',
            'type' => 'image',
            'description' => '  Cyclist on gravel  ',
            'property_AltText' => ['Cyclist at dusk'],
        ]);
        self::assertNotNull($media);

        return $media;
    }

    public function testFromDescription(): void
    {
        $fs = new BynderFs();

        self::assertTrue($fs->isAltManagedInBynder());
        self::assertSame('Cyclist on gravel', $fs->bynderAlt($this->media()));
        self::assertNull($fs->bynderAlt($this->media(['description' => '   '])));
    }

    public function testFromMetaproperty(): void
    {
        $fs = new BynderFs(['altSource' => BynderFs::ALT_FROM_METAPROPERTY, 'altMetaproperty' => 'AltText']);

        self::assertSame('Cyclist at dusk', $fs->bynderAlt($this->media()));

        $fs->altMetaproperty = 'Missing';
        self::assertNull($fs->bynderAlt($this->media()));
    }

    public function testCraftOwner(): void
    {
        $fs = new BynderFs(['altOwner' => BynderFs::ALT_CRAFT]);

        self::assertFalse($fs->isAltManagedInBynder());
    }

    public function testStoredAlt(): void
    {
        self::assertFalse(Records::bynderAltOf(null));
        self::assertFalse(Records::bynderAltOf(['data' => '{"tags":[]}']));
        self::assertNull(Records::bynderAltOf(['data' => '{"alt":null}']));
        self::assertSame('Cyclist', Records::bynderAltOf(['data' => '{"alt":"Cyclist"}']));
    }
}
