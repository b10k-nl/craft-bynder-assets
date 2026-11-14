<?php

namespace b10k\bynderassets\migrations;

use craft\db\Migration;

/**
 * Adds the table that remembers which asset usage was reported to Bynder.
 */
class m261114_000000_usage extends Migration
{
    public function safeUp(): bool
    {
        Install::createUsageTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261114_000000_usage cannot be reverted.\n";

        return false;
    }
}
