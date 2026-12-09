<?php

namespace b10k\bynderassets\migrations;

use b10k\bynderassets\jobs\SyncJob;
use b10k\bynderassets\Plugin;
use craft\db\Migration;
use craft\helpers\Queue;

/**
 * Adds the table of metaproperty values and tags that the Assets index
 * filters by, and queues a sync of every Bynder volume to fill it.
 */
class m261209_000000_values extends Migration
{
    public function safeUp(): bool
    {
        Install::createValuesTable($this);

        foreach (Plugin::getInstance()->getSync()->getBynderVolumes() as $volume) {
            Queue::push(new SyncJob(['volumeId' => (int)$volume->id]));
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261209_000000_values cannot be reverted.\n";

        return false;
    }
}
