<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\jobs\UsageJob;
use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\events\ElementEvent;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use Throwable;
use yii\base\Component;

/**
 * Tells Bynder where its assets are used (Bynder's Asset Tracker), so a
 * Bynder user sees “used on /bikes/gravel” on the asset.
 *
 * Usage is reported per page: an element with a URL, together with the
 * nested entries (Matrix blocks) it owns. Saving a page queues a job that
 * compares what the page uses now with what was reported, and adds or
 * removes the difference.
 */
class Usage extends Component
{
    public const TABLE = '{{%bynderassets_usage}}';

    /** Owners walked up to find the page a nested entry belongs to. */
    private const MAX_DEPTH = 10;

    /** @var array<int,true> Pages already queued in this request. */
    private array $queued = [];

    public function handleAfterSave(ElementEvent $event): void
    {
        $this->queueFor($event->element);
    }

    public function handleAfterDelete(ElementEvent $event): void
    {
        $this->queueFor($event->element);
    }

    public function isEnabled(): bool
    {
        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            $fs = $volume->getFs();
            if ($fs instanceof BynderFs && $fs->getUsageIntegrationId() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Queues a usage report for every page that uses a Bynder asset — for
     * pages saved before usage reporting was turned on.
     *
     * @return int Pages queued.
     */
    public function queueAll(): int
    {
        $sourceIds = (new Query())
            ->select(['r.sourceId'])
            ->from(['r' => Table::RELATIONS])
            ->innerJoin(['b' => Records::TABLE], '[[b.assetId]] = [[r.targetId]]')
            ->distinct()
            ->column();

        $before = count($this->queued);
        foreach ($sourceIds as $id) {
            $element = Craft::$app->getElements()->getElementById((int)$id);
            if ($element) {
                $this->queueFor($element);
            }
        }

        return count($this->queued) - $before;
    }

    private function queueFor(ElementInterface $element): void
    {
        if (
            $element instanceof Asset ||
            ElementHelper::isDraftOrRevision($element) ||
            $element->propagating ||
            !$this->isEnabled()
        ) {
            return;
        }

        $pageId = $this->pageId($element);
        if ($pageId === null || isset($this->queued[$pageId])) {
            return;
        }

        $this->queued[$pageId] = true;
        Queue::push(new UsageJob(['elementId' => $pageId]), 2048);
    }

    /**
     * The element whose URL a nested entry appears on.
     */
    private function pageId(ElementInterface $element): ?int
    {
        for ($i = 0; $i < self::MAX_DEPTH; $i++) {
            $owner = $element instanceof NestedElementInterface ? $element->getPrimaryOwner() : null;
            if (!$owner) {
                // Only elements that can have a URL are pages.
                return $element->id && $element::hasUris() ? (int)$element->id : null;
            }
            $element = $owner;
        }

        return null;
    }

    /**
     * Brings Bynder's usage records for one page in line with what it uses now.
     */
    public function sync(int $elementId): void
    {
        $desired = $this->desiredUsage($elementId);
        $reported = $this->reportedUsage($elementId);

        foreach ($reported as $key => $row) {
            if (!isset($desired[$key])) {
                $this->remove($row);
            }
        }

        foreach ($desired as $key => $usage) {
            if (!isset($reported[$key])) {
                $this->add($elementId, $usage);
            }
        }
    }

    /**
     * What the page uses now, per site.
     *
     * @return array<string,array{siteId:int, volumeId:int, bynderId:string, uri:string, additional:string}>
     */
    private function desiredUsage(int $elementId): array
    {
        $usage = [];
        $ids = $this->withNested([$elementId]);

        foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
            $element = Craft::$app->getElements()->getElementById($elementId, null, $siteId);
            if (!$element || $element->trashed || !$element->enabled || !$element->getEnabledForSite()) {
                continue;
            }
            $uri = $element->getUrl();
            if (!$uri) {
                continue;
            }

            $rows = (new Query())
                ->select(['b.volumeId', 'b.bynderId'])
                ->from(['r' => Table::RELATIONS])
                ->innerJoin(['b' => Records::TABLE], '[[b.assetId]] = [[r.targetId]]')
                ->where(['r.sourceId' => $ids])
                ->andWhere(['or', ['r.sourceSiteId' => null], ['r.sourceSiteId' => $siteId]])
                ->distinct()
                ->all();

            foreach ($rows as $row) {
                if ($this->integrationIdFor((int)$row['volumeId']) === null) {
                    continue;
                }
                $usage[$this->key($siteId, (string)$row['bynderId'], $uri)] = [
                    'siteId' => $siteId,
                    'volumeId' => (int)$row['volumeId'],
                    'bynderId' => (string)$row['bynderId'],
                    'uri' => $uri,
                    'additional' => (string)($element->title ?? ''),
                ];
            }
        }

        return $usage;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function reportedUsage(int $elementId): array
    {
        $rows = [];
        foreach ((new Query())->from(self::TABLE)->where(['elementId' => $elementId])->all() as $row) {
            $rows[$this->key((int)$row['siteId'], (string)$row['bynderId'], (string)$row['uri'])] = $row;
        }

        return $rows;
    }

    /**
     * The page plus every element nested in it, at any depth.
     *
     * @param int[] $ids
     * @return int[]
     */
    private function withNested(array $ids): array
    {
        $all = $ids;
        for ($i = 0; $i < self::MAX_DEPTH && $ids !== []; $i++) {
            $ids = array_map('intval', (new Query())
                ->select(['elementId'])
                ->from(Table::ELEMENTS_OWNERS)
                ->where(['ownerId' => $ids])
                ->column());
            $ids = array_values(array_diff($ids, $all));
            $all = [...$all, ...$ids];
        }

        return $all;
    }

    /**
     * @param array{siteId:int, volumeId:int, bynderId:string, uri:string, additional:string} $usage
     */
    private function add(int $elementId, array $usage): void
    {
        $fs = $this->fs($usage['volumeId']);
        $integrationId = $fs?->getUsageIntegrationId();
        if (!$fs || $integrationId === null) {
            return;
        }

        try {
            $fs->getApi()->addUsage($integrationId, $usage['bynderId'], $usage['uri'], $usage['additional']);
        } catch (Throwable $e) {
            Craft::warning("Couldn’t report Bynder usage of {$usage['bynderId']} on {$usage['uri']}: {$e->getMessage()}", __METHOD__);
            return;
        }

        Db::insert(self::TABLE, [
            'elementId' => $elementId,
            'siteId' => $usage['siteId'],
            'volumeId' => $usage['volumeId'],
            'bynderId' => $usage['bynderId'],
            'uri' => $usage['uri'],
        ]);
    }

    /**
     * @param array<string,mixed> $row
     */
    private function remove(array $row): void
    {
        $fs = $this->fs((int)$row['volumeId']);
        $integrationId = $fs?->getUsageIntegrationId();

        if ($fs && $integrationId !== null) {
            try {
                $fs->getApi()->deleteUsage($integrationId, (string)$row['bynderId'], (string)$row['uri']);
            } catch (Throwable $e) {
                Craft::warning("Couldn’t remove Bynder usage of {$row['bynderId']} on {$row['uri']}: {$e->getMessage()}", __METHOD__);
                return;
            }
        }

        Db::delete(self::TABLE, ['id' => $row['id']]);
    }

    private function integrationIdFor(int $volumeId): ?string
    {
        return $this->fs($volumeId)?->getUsageIntegrationId();
    }

    private function fs(int $volumeId): ?BynderFs
    {
        $fs = Craft::$app->getVolumes()->getVolumeById($volumeId)?->getFs();

        return $fs instanceof BynderFs ? $fs : null;
    }

    private function key(int $siteId, string $bynderId, string $uri): string
    {
        return $siteId . '|' . $bynderId . '|' . $uri;
    }
}
