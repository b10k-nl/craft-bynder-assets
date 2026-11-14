<?php

namespace b10k\bynderassets\migrations;

use Craft;
use craft\db\Migration;

/**
 * Removes the old picker field's plugin settings from the project config:
 * the plugin keeps no settings of its own any more.
 */
class m261114_300000_drop_plugin_settings extends Migration
{
    public function safeUp(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();
        if ($projectConfig->get('plugins.bynder-assets.settings', true) !== null) {
            $projectConfig->remove('plugins.bynder-assets.settings', 'Drop the old Bynder picker settings');
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}
