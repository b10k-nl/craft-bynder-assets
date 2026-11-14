<?php

namespace b10k\bynderassets\migrations;

use craft\db\Migration;

/**
 * Adds the table of webhook topics this site trusts.
 */
class m261114_200000_webhook_topics extends Migration
{
    public function safeUp(): bool
    {
        Install::createWebhookTopicsTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261114_200000_webhook_topics cannot be reverted.\n";

        return false;
    }
}
