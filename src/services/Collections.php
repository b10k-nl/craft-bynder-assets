<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\Plugin;
use Craft;
use craft\db\Query;
use craft\events\RegisterElementSourcesEvent;
use craft\helpers\Db;
use craft\models\Volume;
use yii\base\Component;

/**
 * Bynder collections as sources in the Assets index and asset pickers.
 *
 * A Bynder asset can sit in many collections; a Craft asset lives in one
 * folder. So collections aren't folders: each is a source, nested under its
 * volume, that lists the volume's assets in that collection. An asset shows
 * in every collection it belongs to. Files stay where they are.
 */
class Collections extends Component
{
    public const TABLE = '{{%bynderassets_collections}}';
    public const ASSETS_TABLE = '{{%bynderassets_collection_assets}}';

    /** Bynder refuses page × limit above 100 000. */
    private const PAGE_SIZE = 200;
    private const MAX_PAGES = 500;

    /**
     * Fetches the collections and what's in them.
     *
     * @param callable(string):void|null $log
     * @return int|null Collections stored, or null when the volume doesn't use them.
     */
    public function syncVolume(Volume $volume, BynderFs $fs, ?callable $log = null): ?int
    {
        $volumeId = (int)$volume->id;
        if (!$fs->hasCollections()) {
            $this->clear($volumeId);
            return null;
        }

        $api = $fs->getApi();
        $assetIds = $this->assetIdsByBynderId($volumeId);

        $collections = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $items = $api->collections($page, self::PAGE_SIZE);
            foreach ($items as $item) {
                $collections[$item['id']] = $item;
            }
            if (count($items) < self::PAGE_SIZE) {
                break;
            }
        }
        $log && $log(sprintf('%d collections', count($collections)));

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        try {
            $this->clear($volumeId);
            $sortOrder = 0;
            foreach ($collections as $collection) {
                $members = [];
                foreach ($api->collectionMediaIds($collection['id']) as $bynderId) {
                    if (isset($assetIds[$bynderId])) {
                        $members[$assetIds[$bynderId]] = true;
                    }
                }

                Db::insert(self::TABLE, [
                    'volumeId' => $volumeId,
                    'collectionId' => $collection['id'],
                    'name' => mb_substr($collection['name'], 0, 255),
                    'assetCount' => count($members),
                    'sortOrder' => ++$sortOrder,
                ]);

                if ($members !== []) {
                    Db::batchInsert(self::ASSETS_TABLE, ['volumeId', 'collectionId', 'assetId'], array_map(
                        fn(int $assetId) => [$volumeId, $collection['id'], $assetId],
                        array_keys($members),
                    ));
                }
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return count($collections);
    }

    /**
     * @return array<int,array{collectionId:string, name:string, assetCount:int}>
     */
    public function forVolume(int $volumeId): array
    {
        /** @var array<int,array{collectionId:string, name:string, assetCount:int}> */
        return (new Query())
            ->select(['collectionId', 'name', 'assetCount'])
            ->from(self::TABLE)
            ->where(['volumeId' => $volumeId])
            ->orderBy(['sortOrder' => SORT_ASC])
            ->all();
    }

    /**
     * Nests a source per collection under each Bynder volume, where its
     * subfolders would be (Bynder volumes have none).
     */
    public function handleSources(RegisterElementSourcesEvent $event): void
    {
        $user = Craft::$app->getUser();

        foreach ($event->sources as $i => $source) {
            if (!preg_match('/^volume:([a-z0-9\-]+)$/', (string)($source['key'] ?? ''), $m)) {
                continue;
            }
            $volume = Craft::$app->getVolumes()->getVolumeByUid($m[1]);
            $fs = $volume?->getFs();
            if (!$volume || !$fs instanceof BynderFs || !$fs->hasCollections()) {
                continue;
            }
            if ($event->context !== 'settings' && !$user->checkPermission("viewAssets:$volume->uid")) {
                continue;
            }

            $nested = [];
            foreach ($this->forVolume((int)$volume->id) as $collection) {
                $nested[] = [
                    'key' => self::sourceKey($volume, $collection['collectionId']),
                    'label' => $collection['name'],
                    'hasThumbs' => true,
                    'criteria' => [
                        'volumeId' => (int)$volume->id,
                        'bynderCollection' => $collection['collectionId'],
                    ],
                    'defaultSort' => ['title', 'asc'],
                    'data' => [
                        'can-upload' => false,
                        'can-move-to' => false,
                        'fs-type' => BynderFs::class,
                    ],
                ];
            }

            if ($nested !== []) {
                $event->sources[$i]['nested'] = [...($source['nested'] ?? []), ...$nested];
            }
        }
    }

    public static function sourceKey(Volume $volume, string $collectionId): string
    {
        return "bynder:$volume->uid:$collectionId";
    }

    /**
     * The volume behind a collection source key, or null.
     */
    public static function volumeForSource(string $source): ?Volume
    {
        if (!preg_match('/^bynder:([a-z0-9\-]+):/', $source, $m)) {
            return null;
        }

        return Craft::$app->getVolumes()->getVolumeByUid($m[1]);
    }

    private function clear(int $volumeId): void
    {
        Db::delete(self::ASSETS_TABLE, ['volumeId' => $volumeId]);
        Db::delete(self::TABLE, ['volumeId' => $volumeId]);
    }

    /**
     * @return array<string,int>
     */
    private function assetIdsByBynderId(int $volumeId): array
    {
        return array_map('intval', (new Query())
            ->select(['assetId', 'bynderId'])
            ->from(Records::TABLE)
            ->where(['volumeId' => $volumeId])
            ->indexBy('bynderId')
            ->column());
    }
}
