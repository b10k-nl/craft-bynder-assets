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
 * What Bynder knows about an asset, in the asset's sidebar: a link to it in
 * Bynder, its tags, copyright and metaproperties, and when it was synced.
 * All from the last sync; no API call.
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
        $data = Records::dataOf($row);
        $rows = [];

        $portal = $fs instanceof BynderFs ? $fs->getPortalDomain() : '';
        $rows[Craft::t('bynder-assets', 'Bynder')] = $portal !== ''
            ? Html::a(Craft::t('bynder-assets', 'Open in Bynder'), "https://$portal/media/?mediaId=" . rawurlencode((string)$row['bynderId']), [
                'target' => '_blank',
                'rel' => 'noopener',
            ])
            : Html::encode((string)$row['bynderId']);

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
                // Metaproperty names come as Usage_Rights, Asset_Sub-Type.
                $rows[str_replace('_', ' ', $name)] = Html::encode((string)$value);
            }
        }

        if (!empty($row['limited'])) {
            $rows[Craft::t('bynder-assets', 'Use')] = Html::tag('span', Html::encode(Craft::t('bynder-assets', 'Limited in Bynder')), ['class' => 'warning with-icon']);
        }

        $synced = DateTimeHelper::toDateTime($row['dateSynced'] ?? null);
        if ($synced) {
            $rows[Craft::t('bynder-assets', 'Synced')] = Craft::$app->getFormatter()->asDatetime($synced, Formatter::FORMAT_WIDTH_SHORT);
        }

        $event->metadata = $rows + $event->metadata;
    }
}
