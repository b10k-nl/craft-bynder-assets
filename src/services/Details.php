<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\Plugin;
use Craft;
use craft\elements\Asset;
use craft\events\DefineMetadataEvent;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\i18n\Formatter;
use yii\base\Component;

/**
 * What Bynder knows about an asset: in the sidebar a link to it in Bynder,
 * limited use and when it was synced; in the content area (BynderDetails)
 * its description, tags, copyright and metaproperties. All from the last
 * sync; no API call.
 */
class Details extends Component
{
    public function handleMetadata(DefineMetadataEvent $event): void
    {
        $asset = $event->sender;
        if (!$asset instanceof Asset || !$asset->id) {
            return;
        }
        $row = Plugin::getInstance()->getRecords()->findByAssetId((int)$asset->id);
        if ($row === null) {
            return;
        }

        try {
            $fs = $asset->getVolume()->getFs();
        } catch (\Throwable) {
            return;
        }
        $rows = [];

        $portal = $fs instanceof BynderFs ? $fs->getPortalDomain() : '';
        $rows[Craft::t('bynder-assets', 'Bynder')] = $portal !== ''
            ? Html::a(Craft::t('bynder-assets', 'Open in Bynder'), "https://$portal/media/?mediaId=" . rawurlencode((string)$row['bynderId']), [
                'target' => '_blank',
                'rel' => 'noopener',
                // Tells the CP script this is a Bynder asset (see hideEditImage in bynder-cp.js).
                'data-bynder-asset' => true,
            ])
            : Html::tag('span', Html::encode((string)$row['bynderId']), ['data-bynder-asset' => true]);

        if (!empty($row['limited'])) {
            $rows[Craft::t('bynder-assets', 'Use')] = Html::tag('span', Html::encode(Craft::t('bynder-assets', 'Limited in Bynder')), ['class' => 'warning with-icon']);
        }

        $synced = DateTimeHelper::toDateTime($row['dateSynced'] ?? null);
        if ($synced) {
            $rows[Craft::t('bynder-assets', 'Synced')] = Craft::$app->getFormatter()->asDatetime($synced, Formatter::FORMAT_WIDTH_SHORT);
        }

        $event->metadata = $rows + $event->metadata;
    }

    /**
     * Description, tags, copyright and metaproperties from the last sync, as
     * HTML by label; null when the asset isn't from Bynder.
     *
     * @return array<string,string>|null
     */
    public function attributes(Asset $asset): ?array
    {
        $row = $asset->id ? Plugin::getInstance()->getRecords()->findByAssetId((int)$asset->id) : null;

        return $row !== null ? $this->attributesOf(Records::dataOf($row)) : null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,string>
     */
    private function attributesOf(array $data): array
    {
        $rows = [];

        $description = $data['description'] ?? null;
        if (is_string($description) && trim($description) !== '') {
            $rows[Craft::t('bynder-assets', 'Description')] = nl2br(Html::encode(trim($description)));
        }

        $tags = array_filter((array)($data['tags'] ?? []), 'is_string');
        if ($tags !== []) {
            $rows[Craft::t('bynder-assets', 'Tags')] = Html::encode(implode(', ', $tags));
        }

        $copyright = $data['copyright'] ?? null;
        if (is_string($copyright) && $copyright !== '') {
            $rows[Craft::t('bynder-assets', 'Copyright')] = Html::encode($copyright);
        }

        foreach ((array)($data['properties'] ?? []) as $name => $value) {
            if (is_string($name) && is_scalar($value) && (string)$value !== '') {
                $rows[$this->metapropertyLabel($name)] = Html::encode((string)$value);
            }
        }

        return $rows;
    }

    /**
     * A metaproperty's label: Bynder's own when the portal's metaproperties
     * are at hand (cached), else its name with spaces (`Usage_Rights` → `Usage Rights`).
     */
    public function metapropertyLabel(string $name): string
    {
        if (!isset($this->labels)) {
            $this->labels = [];
            foreach (Plugin::getInstance()->getSync()->getBynderVolumes() as $volume) {
                $fs = $volume->getFs();
                foreach ($fs instanceof BynderFs ? ($fs->getMetapropertyChoices() ?? []) : [] as $choice) {
                    $this->labels[$choice['name']] = $choice['label'];
                }
            }
        }

        return $this->labels[$name] ?? str_replace('_', ' ', $name);
    }

    /** @var array<string,string> */
    private array $labels;
}
