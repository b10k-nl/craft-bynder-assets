<?php

namespace b10k\bynderassets\migrations;

use craft\db\Migration;

/**
 * Adds the tables behind Bynder collection sources.
 */
class m261114_100000_collections extends Migration
{
    public function safeUp(): bool
    {
        Install::createCollectionTables($this);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261114_100000_collections cannot be reverted.\n";

        return false;
    }
}
