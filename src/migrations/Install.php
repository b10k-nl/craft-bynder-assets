<?php

namespace b10k\bynderassets\migrations;

use b10k\bynderassets\services\Collections;
use b10k\bynderassets\services\Records;
use b10k\bynderassets\services\Usage;
use b10k\bynderassets\services\Webhooks;
use craft\db\Migration;
use craft\db\Table;

class Install extends Migration
{
    public function safeUp(): bool
    {
        self::createAssetsTable($this);
        self::createUsageTable($this);
        self::createCollectionTables($this);
        self::createWebhookTopicsTable($this);
        self::createValuesTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Records::VALUES_TABLE);
        $this->dropTableIfExists(Webhooks::TOPICS_TABLE);
        $this->dropTableIfExists(Collections::ASSETS_TABLE);
        $this->dropTableIfExists(Collections::TABLE);
        $this->dropTableIfExists(Usage::TABLE);
        $this->dropTableIfExists(Records::TABLE);

        return true;
    }

    /**
     * Shared with the upgrade migration.
     */
    public static function createAssetsTable(Migration $m): void
    {
        if ($m->db->tableExists(Records::TABLE)) {
            return;
        }

        $m->createTable(Records::TABLE, [
            'assetId' => $m->integer()->notNull(),
            'volumeId' => $m->integer()->notNull(),
            'fsHandle' => $m->string()->notNull(),
            'bynderId' => $m->string(64)->notNull(),
            'filename' => $m->string()->notNull(),
            'type' => $m->string(16)->notNull(),
            'url' => $m->text(),
            'transformBaseUrl' => $m->text(),
            'thumbnailUrl' => $m->text(),
            'width' => $m->integer()->unsigned(),
            'height' => $m->integer()->unsigned(),
            'size' => $m->bigInteger()->unsigned(),
            'dateModified' => $m->integer()->unsigned(),
            'isPublic' => $m->boolean()->notNull()->defaultValue(false),
            'limited' => $m->boolean()->notNull()->defaultValue(false),
            'data' => $m->json(),
            'dateSynced' => $m->dateTime()->notNull(),
            'dateCreated' => $m->dateTime()->notNull(),
            'dateUpdated' => $m->dateTime()->notNull(),
            'uid' => $m->uid(),
            'PRIMARY KEY([[assetId]])',
        ]);

        $m->createIndex(null, Records::TABLE, ['volumeId', 'bynderId'], true);
        $m->createIndex(null, Records::TABLE, ['fsHandle', 'filename'], false);
        $m->addForeignKey(null, Records::TABLE, ['assetId'], Table::ASSETS, ['id'], 'CASCADE');
        $m->addForeignKey(null, Records::TABLE, ['volumeId'], Table::VOLUMES, ['id'], 'CASCADE');
    }

    public static function createUsageTable(Migration $m): void
    {
        if ($m->db->tableExists(Usage::TABLE)) {
            return;
        }

        $m->createTable(Usage::TABLE, [
            'id' => $m->primaryKey(),
            'elementId' => $m->integer()->notNull(),
            'siteId' => $m->integer()->notNull(),
            'volumeId' => $m->integer()->notNull(),
            'bynderId' => $m->string(64)->notNull(),
            'uri' => $m->text()->notNull(),
            'dateCreated' => $m->dateTime()->notNull(),
            'dateUpdated' => $m->dateTime()->notNull(),
            'uid' => $m->uid(),
        ]);

        $m->createIndex(null, Usage::TABLE, ['elementId', 'siteId'], false);
        $m->addForeignKey(null, Usage::TABLE, ['elementId'], Table::ELEMENTS, ['id'], 'CASCADE');
        $m->addForeignKey(null, Usage::TABLE, ['siteId'], Table::SITES, ['id'], 'CASCADE');
        $m->addForeignKey(null, Usage::TABLE, ['volumeId'], Table::VOLUMES, ['id'], 'CASCADE');
    }

    public static function createCollectionTables(Migration $m): void
    {
        if (!$m->db->tableExists(Collections::TABLE)) {
            $m->createTable(Collections::TABLE, [
                'id' => $m->primaryKey(),
                'volumeId' => $m->integer()->notNull(),
                'collectionId' => $m->string(64)->notNull(),
                'name' => $m->string()->notNull(),
                'assetCount' => $m->integer()->unsigned()->notNull()->defaultValue(0),
                'sortOrder' => $m->smallInteger()->unsigned(),
                'dateCreated' => $m->dateTime()->notNull(),
                'dateUpdated' => $m->dateTime()->notNull(),
                'uid' => $m->uid(),
            ]);
            $m->createIndex(null, Collections::TABLE, ['volumeId', 'collectionId'], true);
            $m->addForeignKey(null, Collections::TABLE, ['volumeId'], Table::VOLUMES, ['id'], 'CASCADE');
        }

        if (!$m->db->tableExists(Collections::ASSETS_TABLE)) {
            $m->createTable(Collections::ASSETS_TABLE, [
                'volumeId' => $m->integer()->notNull(),
                'collectionId' => $m->string(64)->notNull(),
                'assetId' => $m->integer()->notNull(),
                'PRIMARY KEY([[collectionId]], [[assetId]])',
            ]);
            $m->createIndex(null, Collections::ASSETS_TABLE, ['volumeId'], false);
            $m->createIndex(null, Collections::ASSETS_TABLE, ['assetId'], false);
            $m->addForeignKey(null, Collections::ASSETS_TABLE, ['assetId'], Table::ASSETS, ['id'], 'CASCADE');
            $m->addForeignKey(null, Collections::ASSETS_TABLE, ['volumeId'], Table::VOLUMES, ['id'], 'CASCADE');
        }
    }

    public static function createWebhookTopicsTable(Migration $m): void
    {
        if ($m->db->tableExists(Webhooks::TOPICS_TABLE)) {
            return;
        }

        $m->createTable(Webhooks::TOPICS_TABLE, [
            'id' => $m->primaryKey(),
            'topicArn' => $m->string(512)->notNull(),
            'trustedBy' => $m->string(64)->notNull(),
            'dateCreated' => $m->dateTime()->notNull(),
            'dateUpdated' => $m->dateTime()->notNull(),
            'uid' => $m->uid(),
        ]);
        $m->createIndex(null, Webhooks::TOPICS_TABLE, ['topicArn'], true);
    }

    public static function createValuesTable(Migration $m): void
    {
        if ($m->db->tableExists(Records::VALUES_TABLE)) {
            return;
        }

        $m->createTable(Records::VALUES_TABLE, [
            'id' => $m->primaryKey(),
            'assetId' => $m->integer()->notNull(),
            'name' => $m->string(255)->notNull(),
            'value' => $m->string(255)->notNull(),
        ]);
        $m->createIndex(null, Records::VALUES_TABLE, ['name', 'value'], false);
        $m->createIndex(null, Records::VALUES_TABLE, ['assetId'], false);
        $m->addForeignKey(null, Records::VALUES_TABLE, ['assetId'], Table::ASSETS, ['id'], 'CASCADE');
    }
}
