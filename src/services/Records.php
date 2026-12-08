<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\api\BynderMedia;
use b10k\bynderassets\fs\BynderFs;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use yii\base\Component;

/**
 * The link between Craft asset records and Bynder assets: which Bynder asset
 * each Craft asset stands for, and the URLs to reach it.
 */
class Records extends Component
{
    public const TABLE = '{{%bynderassets_assets}}';

    /** @var array<int,array<string,mixed>|false> Rows by Craft asset ID, for this request. */
    private array $byAssetId = [];

    /**
     * @return iterable<array<string,mixed>>
     */
    public function listForFs(BynderFs $fs): iterable
    {
        return (new Query())
            ->from(self::TABLE)
            ->where(['fsHandle' => $fs->handle])
            ->each();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function findByFilename(BynderFs $fs, string $filename): ?array
    {
        $row = (new Query())
            ->from(self::TABLE)
            ->where(['fsHandle' => $fs->handle, 'filename' => $filename])
            ->one();

        return $row ?: null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function findByAssetId(int $assetId): ?array
    {
        if (!array_key_exists($assetId, $this->byAssetId)) {
            $this->byAssetId[$assetId] = (new Query())->from(self::TABLE)->where(['assetId' => $assetId])->one() ?: false;
        }

        return $this->byAssetId[$assetId] ?: null;
    }

    /**
     * The extra Bynder data kept with a row: tags, copyright, title,
     * metaproperties, …
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    public static function dataOf(?array $row): array
    {
        $data = $row['data'] ?? null;
        // Rows written before 1.0 hold the JSON encoded twice (a JSON string
        // holding JSON), so decode until it is an array.
        for ($i = 0; $i < 2 && is_string($data); $i++) {
            $data = Json::decodeIfJson($data);
        }

        return is_array($data) ? $data : [];
    }

    /**
     * The alternative text Bynder had for an asset at the last sync:
     * false when that sync predates alt-text support (nothing known yet).
     *
     * @param array<string,mixed>|null $row
     */
    public static function bynderAltOf(?array $row): string|null|false
    {
        $data = self::dataOf($row);
        if (!array_key_exists('alt', $data)) {
            return false;
        }

        return is_string($data['alt']) && $data['alt'] !== '' ? $data['alt'] : null;
    }

    /**
     * Loads the rows for many assets at once, so a page full of Bynder
     * images costs one query instead of one per image.
     *
     * @param int[] $assetIds
     */
    public function prime(array $assetIds): void
    {
        $missing = array_values(array_diff($assetIds, array_keys($this->byAssetId)));
        if ($missing === []) {
            return;
        }

        foreach ($missing as $id) {
            $this->byAssetId[$id] = false;
        }
        foreach ((new Query())->from(self::TABLE)->where(['assetId' => $missing])->all() as $row) {
            $this->byAssetId[(int)$row['assetId']] = $row;
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    public function findByBynderId(int $volumeId, string $bynderId): ?array
    {
        return (new Query())
            ->from(self::TABLE)
            ->where(['volumeId' => $volumeId, 'bynderId' => $bynderId])
            ->one() ?: null;
    }

    public function save(int $assetId, int $volumeId, BynderFs $fs, BynderMedia $media, string $filename): void
    {
        $values = [
            'volumeId' => $volumeId,
            'fsHandle' => $fs->handle,
            'bynderId' => $media->id,
            'filename' => $filename,
            'type' => $media->type,
            'url' => $media->url(),
            'transformBaseUrl' => $media->transformBaseUrl,
            'thumbnailUrl' => $media->thumbnailUrl(),
            'width' => $media->width,
            'height' => $media->height,
            'size' => $media->fileSize,
            'dateModified' => $media->dateModified,
            'isPublic' => $media->isPublic,
            'limited' => $media->limited,
            // An array: the JSON column encodes it once (a string would be encoded again).
            'data' => [
                'tags' => $media->tags,
                'copyright' => $media->copyright,
                'thumbnails' => $media->thumbnails,
                'original' => $media->original,
                'videoPreviewUrls' => $media->videoPreviewUrls,
                'alt' => $fs->bynderAlt($media),
                'title' => $media->name,
                'description' => $media->description,
                'properties' => $media->properties,
            ],
            'dateSynced' => Db::prepareDateForDb(new \DateTime()),
        ];

        Db::upsert(self::TABLE, ['assetId' => $assetId] + $values, $values);
        unset($this->byAssetId[$assetId]);
    }

    public function countForVolume(int $volumeId): int
    {
        return (int)(new Query())->from(self::TABLE)->where(['volumeId' => $volumeId])->count();
    }

    /**
     * Craft assets of a volume whose Bynder asset wasn't seen in the last sync.
     *
     * @param string[] $seenBynderIds
     * @return int[]
     */
    public function assetIdsNotIn(int $volumeId, array $seenBynderIds): array
    {
        $query = (new Query())
            ->select(['assetId'])
            ->from(self::TABLE)
            ->where(['volumeId' => $volumeId]);

        if ($seenBynderIds !== []) {
            $query->andWhere(['not in', 'bynderId', $seenBynderIds]);
        }

        return array_map('intval', $query->column());
    }
}
