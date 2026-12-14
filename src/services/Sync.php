<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\api\BynderApi;
use b10k\bynderassets\api\BynderMedia;
use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\jobs\SyncJob;
use b10k\bynderassets\Plugin;
use Craft;
use craft\elements\Asset;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\Queue;
use craft\models\Volume;
use craft\models\VolumeFolder;
use DateTime;
use Throwable;
use yii\base\Component;

/**
 * Brings a Bynder volume in step with Bynder: one Craft asset record per
 * Bynder asset that matches the volume's filters, no files copied.
 */
class Sync extends Component
{
    public const PAGE_SIZE = 200;

    /** Bynder refuses page × limit above 100 000. */
    private const MAX_PAGES = 500;

    /**
     * @return Volume[] Volumes whose filesystem is Bynder.
     */
    public function getBynderVolumes(): array
    {
        return array_values(array_filter(
            Craft::$app->getVolumes()->getAllVolumes(),
            fn(Volume $volume) => $volume->getFs() instanceof BynderFs,
        ));
    }

    /**
     * @param callable(string):void|null $log
     */
    public function syncVolume(Volume $volume, ?callable $log = null): SyncResult
    {
        $fs = $volume->getFs();
        if (!$fs instanceof BynderFs) {
            throw new \InvalidArgumentException("Volume “{$volume->name}” doesn’t use a Bynder filesystem.");
        }

        $log ??= static function(string $message): void {
        };
        $result = new SyncResult();
        $api = $fs->getApi();
        $query = $fs->getMediaQuery();
        $root = Craft::$app->getAssets()->getRootFolderByVolumeId((int)$volume->id);
        if (!$root) {
            throw new \RuntimeException("Volume “{$volume->name}” has no root folder.");
        }

        $seen = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $items = $api->media($query, $page, self::PAGE_SIZE);
            $log(sprintf('Page %d: %d assets', $page, count($items)));

            foreach ($items as $media) {
                $seen[] = $media->id;
                try {
                    $this->syncMedia($volume, $root, $fs, $media, $result);
                } catch (Throwable $e) {
                    $result->errors[] = "{$media->name} ({$media->id}): {$e->getMessage()}";
                    Craft::warning($e->getMessage(), __METHOD__);
                }
            }

            if (count($items) < self::PAGE_SIZE) {
                break;
            }
        }

        // Gone from Bynder, or no longer matching the filters: remove the record, never a file.
        foreach (Plugin::getInstance()->getRecords()->assetIdsNotIn((int)$volume->id, $seen) as $assetId) {
            $asset = Asset::find()->id($assetId)->status(null)->one();
            if ($asset) {
                $asset->keepFileOnDelete = true;
                Craft::$app->getElements()->deleteElement($asset, true);
                Plugin::getInstance()->getChanges()->note($assetId);
                $result->deleted++;
            }
        }

        try {
            Plugin::getInstance()->getWebhooks()->rememberAccountId($fs, BynderApi::accountIdOf($api->account()));
        } catch (Throwable) {
            // Only used to recognise this portal's webhooks.
        }

        try {
            $result->collections = Plugin::getInstance()->getCollections()->syncVolume($volume, $fs, $log);
        } catch (Throwable $e) {
            $result->errors[] = "Collections: {$e->getMessage()}";
            Craft::warning($e->getMessage(), __METHOD__);
        }

        $this->rememberResult($volume, $result);
        $this->rememberStatus($volume, true);
        Craft::$app->getCache()->set($this->signatureKey($volume), $this->signature($fs), 0);

        return $result;
    }

    /**
     * Queues a sync of every Bynder volume whose filters (or alt text
     * settings) changed since its last sync: after the filesystem or volume
     * is saved, and after project config changes are applied on deploy.
     *
     * @return int How many syncs were queued.
     */
    public function syncChangedVolumes(?BynderFs $only = null): int
    {
        $queued = 0;
        foreach ($this->getBynderVolumes() as $volume) {
            $fs = $volume->getFs();
            if (!$fs instanceof BynderFs || ($only !== null && $fs->handle !== $only->handle)) {
                continue;
            }
            // The saved filesystem has the new settings; the volume may still hold the old object.
            $fs = $only ?? $fs;
            if ($fs->getPortalDomain() === '' || $fs->missingEnvVars() !== []) {
                continue;
            }
            $cache = Craft::$app->getCache();
            $signature = $this->signature($fs);
            if ($cache->get($this->signatureKey($volume)) === $signature) {
                continue;
            }
            // Remembered now, so the same change doesn't queue twice before the sync runs.
            $cache->set($this->signatureKey($volume), $signature, 0);
            Queue::push(new SyncJob(['volumeId' => (int)$volume->id]));
            $queued++;
        }

        return $queued;
    }

    /**
     * What decides which assets a volume has and what they hold.
     */
    private function signature(BynderFs $fs): string
    {
        return md5((string)json_encode([
            $fs->getPortalDomain(),
            $fs->getMediaQuery(),
            $fs->altOwner,
            $fs->altSource,
            (string)\craft\helpers\App::parseEnv($fs->altMetaproperty),
        ]));
    }

    private function signatureKey(Volume $volume): string
    {
        return 'bynder-assets:synced-filters:' . $volume->uid;
    }

    /**
     * Brings one Bynder asset up to date: created, updated, or removed when
     * Bynder no longer has it or it no longer matches the volume's filters.
     *
     * @param int|null $modifiedAt When Bynder says the asset changed. If the
     * API still serves an older version (it lags a few seconds behind
     * webhooks), nothing is done and `stale` is returned, to try again later.
     * @return string What happened: created, updated, unchanged, removed, nothing or stale.
     */
    public function syncOne(Volume $volume, string $bynderId, ?int $modifiedAt = null): string
    {
        $fs = $volume->getFs();
        if (!$fs instanceof BynderFs) {
            throw new \InvalidArgumentException("Volume “{$volume->name}” doesn’t use a Bynder filesystem.");
        }
        $root = Craft::$app->getAssets()->getRootFolderByVolumeId((int)$volume->id);
        if (!$root) {
            throw new \RuntimeException("Volume “{$volume->name}” has no root folder.");
        }

        // Asked through the list endpoint, so the volume's filters apply exactly as in a full sync.
        $items = $fs->getApi()->media([...$fs->getMediaQuery(), 'ids' => $bynderId], 1, 1);
        $media = null;
        foreach ($items as $item) {
            if ($item->id === $bynderId) {
                $media = $item;
            }
        }

        if ($media !== null && $modifiedAt !== null && $media->dateModified !== null && $media->dateModified < $modifiedAt) {
            return 'stale';
        }

        if ($media === null) {
            $row = Plugin::getInstance()->getRecords()->findByBynderId((int)$volume->id, $bynderId);
            if (!$row && $modifiedAt !== null) {
                // A new asset the list doesn't show yet — or one this volume filters out.
                return 'stale';
            }
            $asset = $row ? Asset::find()->id((int)$row['assetId'])->status(null)->one() : null;
            if (!$asset) {
                return 'nothing';
            }
            $asset->keepFileOnDelete = true;
            Craft::$app->getElements()->deleteElement($asset, true);
            Plugin::getInstance()->getChanges()->note((int)$asset->id);

            return 'removed';
        }

        $result = new SyncResult();
        $this->syncMedia($volume, $root, $fs, $media, $result);

        return match (true) {
            $result->created > 0 => 'created',
            $result->updated > 0 => 'updated',
            $result->skipped > 0 => 'skipped',
            default => 'unchanged',
        };
    }

    /**
     * Tests a volume's connection: who the token belongs to, how the
     * filters read, and the first matching asset as Bynder returns it.
     *
     * @return array{account:array<mixed>, user:string, query:array<string,string>, sample:array<string,mixed>|null}
     */
    public function check(Volume $volume): array
    {
        $fs = $volume->getFs();
        if (!$fs instanceof BynderFs) {
            throw new \InvalidArgumentException("Volume “{$volume->name}” doesn’t use a Bynder filesystem.");
        }

        $api = $fs->getApi();
        $query = $fs->getMediaQuery();

        // An OAuth app has no user profile unless it has the current.user:read scope.
        try {
            $user = $api->currentUser();
            $who = (string)($user['email'] ?? $user['username'] ?? $user['id'] ?? '?');
        } catch (\Throwable) {
            $who = $fs->authMethod === BynderFs::AUTH_OAUTH ? 'OAuth app' : 'permanent token';
        }

        // Webhook topics carry the account ID; remember it to tell this portal's webhooks from others'.
        try {
            $account = $api->account();
            Plugin::getInstance()->getWebhooks()->rememberAccountId($fs, BynderApi::accountIdOf($account));
        } catch (\Throwable $e) {
            $account = ['error' => $e->getMessage()];
        }

        $this->rememberStatus($volume, true);

        return [
            'account' => $account,
            'user' => $who,
            'query' => $query,
            'sample' => $api->rawFirstMedia($query),
        ];
    }

    /**
     * The outcome of the last sync of a volume, if any.
     *
     * @return array{time:int, summary:string, errors:string[]}|null
     */
    public function lastResult(Volume $volume): ?array
    {
        $value = Craft::$app->getCache()->get($this->cacheKey($volume));

        return is_array($value) ? $value : null;
    }

    /**
     * Whether the last contact with Bynder (check or sync) worked.
     *
     * @return array{ok:bool, time:int, message:?string}|null
     */
    public function connectionStatus(Volume $volume): ?array
    {
        $value = Craft::$app->getCache()->get('bynder-assets:status:' . $volume->uid);

        return is_array($value) ? $value : null;
    }

    public function rememberStatus(Volume $volume, bool $ok, ?string $message = null): void
    {
        Craft::$app->getCache()->set('bynder-assets:status:' . $volume->uid, [
            'ok' => $ok,
            'time' => time(),
            'message' => $message,
        ], 0);
    }

    private function rememberResult(Volume $volume, SyncResult $result): void
    {
        Craft::$app->getCache()->set($this->cacheKey($volume), [
            'time' => time(),
            'summary' => $result->summary(),
            'errors' => array_slice($result->errors, 0, 20),
        ], 0);
    }

    private function cacheKey(Volume $volume): string
    {
        return 'bynder-assets:last-sync:' . $volume->uid;
    }

    private function syncMedia(Volume $volume, VolumeFolder $root, BynderFs $fs, BynderMedia $media, SyncResult $result): void
    {
        $records = Plugin::getInstance()->getRecords();
        $row = $records->findByBynderId((int)$volume->id, $media->id);
        $asset = $row ? Asset::find()->id((int)$row['assetId'])->status(null)->one() : null;

        // Someone deleted it in Craft (it's in the trash): Bynder still has it, so bring it back.
        if ($row && !$asset) {
            $trashed = Asset::find()->id((int)$row['assetId'])->status(null)->trashed()->one();
            if ($trashed && Craft::$app->getElements()->restoreElement($trashed)) {
                $asset = $trashed;
            }
        }

        $media = $this->withFocalPoint($fs, $media, $row);
        $alt = $fs->bynderAlt($media);
        // Rows from before alt text and metaproperties were kept: refresh them once.
        $focalPoint = $media->hasFocalPoint() ? $media->focalPoint : null;
        $altInSync = Records::bynderAltOf($row) !== false
            && array_key_exists('properties', Records::dataOf($row))
            // The focus point changes without touching the asset's modified date.
            && array_key_exists('focalPoint', Records::dataOf($row))
            && array_key_exists('propertyValues', Records::dataOf($row))
            && Records::focalPointOf($row) == $focalPoint
            && (!$fs->isAltManagedInBynder() || ($asset && (string)$asset->alt === (string)$alt));

        if ($asset && $row && $altInSync && (int)($row['dateModified'] ?? 0) === (int)$media->dateModified && $row['url'] === $media->url()) {
            $result->unchanged++;
            return;
        }

        $isNew = $asset === null;

        if ($isNew) {
            $filename = $media->filename();
            if ($filename === null) {
                $result->skipped++;
                return;
            }

            $asset = new Asset();
            $asset->setVolumeId((int)$volume->id);
            $asset->folderId = $root->id;
            $asset->folderPath = $root->path;
            $asset->setFilename($this->uniqueFilename($root, $filename, $media->id));
            $asset->kind = AssetsHelper::getFileKindByExtension($asset->getFilename());
        }

        // Bynder is the source of truth for these.
        $asset->title = $media->name;
        if ($fs->isAltManagedInBynder()) {
            $asset->alt = $alt;
        } elseif ($fs->fillsEmptyAlt() && $alt !== null && trim((string)$asset->alt) === '') {
            // Craft owns it: Bynder only fills it in where nobody has written one yet.
            $asset->alt = $alt;
        }
        $asset->size = $media->fileSize;
        if ($asset->kind === Asset::KIND_IMAGE) {
            $asset->setWidth($media->width);
            $asset->setHeight($media->height);
            // Craft's own transforms crop around it, like Bynder's do.
            $asset->setFocalPoint($focalPoint);
        }
        if ($media->dateModified !== null) {
            $asset->dateModified = (new DateTime())->setTimestamp($media->dateModified);
        }

        $asset->setScenario(Asset::SCENARIO_INDEX);
        if (!Craft::$app->getElements()->saveElement($asset)) {
            throw new \RuntimeException(implode(' ', $asset->getErrorSummary(true)));
        }

        $records->save((int)$asset->id, (int)$volume->id, $fs, $media, $asset->getFilename());
        Plugin::getInstance()->getChanges()->note((int)$asset->id);
        $isNew ? $result->created++ : $result->updated++;
    }

    /**
     * Adds the focus point to an image, which Bynder's media list leaves out:
     * one request to the single-asset endpoint. If that fails, the focus
     * point from the last sync is kept.
     *
     * @param array<string,mixed>|null $row
     */
    private function withFocalPoint(BynderFs $fs, BynderMedia $media, ?array $row): BynderMedia
    {
        if ($media->type !== 'image' || $media->focalPoint !== null) {
            return $media;
        }

        try {
            $point = $fs->getApi()->focalPoint($media->id, $media->width, $media->height);
        } catch (Throwable $e) {
            Craft::warning("Focus point of {$media->id}: {$e->getMessage()}", __METHOD__);
            $point = Records::focalPointOf($row);
        }

        return $media->withFocalPoint($point);
    }

    /**
     * Bynder allows two assets with the same name; a Craft folder doesn't.
     */
    private function uniqueFilename(VolumeFolder $folder, string $filename, string $bynderId): string
    {
        $exists = Asset::find()->folderId($folder->id)->filename($filename)->status(null)->exists();
        if (!$exists) {
            return $filename;
        }

        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $base = pathinfo($filename, PATHINFO_FILENAME);

        return $base . '-' . strtolower(substr(str_replace('-', '', $bynderId), 0, 8)) . '.' . $extension;
    }
}
