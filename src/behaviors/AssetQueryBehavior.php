<?php

namespace b10k\bynderassets\behaviors;

use b10k\bynderassets\services\Collections;
use craft\db\Query;
use craft\elements\db\AssetQuery;
use craft\elements\db\ElementQuery;
use yii\base\Behavior;

/**
 * Adds `bynderCollection` to asset queries:
 *
 * ```twig
 * {% set bikes = craft.assets().bynderCollection('3C9A…').all() %}
 * ```
 *
 * @property AssetQuery<array-key,\craft\elements\Asset> $owner
 */
class AssetQueryBehavior extends Behavior
{
    /** @var string|string[]|null Bynder collection ID(s). */
    public string|array|null $bynderCollection = null;

    /**
     * @param string|string[]|null $value
     * @return AssetQuery<array-key,\craft\elements\Asset>
     */
    public function bynderCollection(string|array|null $value): AssetQuery
    {
        $this->bynderCollection = $value;

        return $this->owner;
    }

    /**
     * @return array<string,string>
     */
    public function events(): array
    {
        return [ElementQuery::EVENT_BEFORE_PREPARE => 'beforePrepare'];
    }

    public function beforePrepare(): void
    {
        if ($this->bynderCollection === null || $this->bynderCollection === '' || $this->bynderCollection === []) {
            return;
        }

        $this->owner->subQuery?->andWhere(['elements.id' => (new Query())
            ->select(['assetId'])
            ->from(Collections::ASSETS_TABLE)
            ->where(['collectionId' => $this->bynderCollection]),
        ]);
    }
}
