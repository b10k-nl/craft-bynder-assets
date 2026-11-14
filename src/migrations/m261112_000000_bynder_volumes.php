<?php

namespace b10k\bynderassets\migrations;

use craft\db\Migration;

/**
 * Adds the table that links Craft assets in Bynder volumes to Bynder assets.
 */
class m261112_000000_bynder_volumes extends Migration
{
    public function safeUp(): bool
    {
        Install::createAssetsTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261112_000000_bynder_volumes cannot be reverted.\n";

        return false;
    }
}
