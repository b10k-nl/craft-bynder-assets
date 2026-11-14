<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\Plugin;
use b10k\dam\Asset as DamAsset;
use b10k\dam\Transform;
use craft\elements\Asset;
use craft\events\DefineAssetThumbUrlEvent;
use craft\events\DefineAssetUrlEvent;
use craft\helpers\ImageTransforms;
use craft\models\ImageTransform;
use InvalidArgumentException;
use Throwable;
use yii\base\Component;

/**
 * Points the URLs of assets in Bynder volumes at Bynder's CDN, and turns
 * Craft transforms into Dynamic Asset Transformation (DAT) URLs, so
 * `asset.url`, `asset.getUrl({ width: 800 })`, `getSrcset()` and `getImg()`
 * work unchanged in templates.
 */
class Urls extends Component
{
    public function handleBeforeDefineUrl(DefineAssetUrlEvent $event): void
    {
        $row = $this->rowFor($event->asset);
        if ($row === null) {
            return;
        }

        $event->url = $this->url($row, $event->transform);
        $event->handled = true;
    }

    public function handleThumbUrl(DefineAssetThumbUrlEvent $event): void
    {
        $row = $this->rowFor($event->asset);
        if ($row === null) {
            return;
        }

        if ($row['type'] === 'image' && !empty($row['transformBaseUrl'])) {
            $event->url = $this->url($row, ['width' => $event->width, 'height' => $event->height, 'mode' => 'crop']);
        } else {
            $event->url = $row['thumbnailUrl'] ?: null;
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    public function url(array $row, mixed $transform = null): ?string
    {
        $plain = $row['url'] ?: null;

        if (!$transform || $row['type'] !== 'image' || empty($row['transformBaseUrl'])) {
            return $plain;
        }

        $t = self::toTransform($transform);
        if ($t === null || $t->isEmpty()) {
            return $plain;
        }

        $asset = new DamAsset(
            provider: 'bynder',
            id: (string)$row['bynderId'],
            name: (string)$row['filename'],
            type: DamAsset::TYPE_IMAGE,
            url: (string)$plain,
            width: $row['width'] !== null ? (int)$row['width'] : null,
            height: $row['height'] !== null ? (int)$row['height'] : null,
            data: ['datUrl' => (string)$row['transformBaseUrl']],
        );

        return Plugin::getInstance()->getProvider()->transformUrl($asset, $t);
    }

    /**
     * A Craft transform (handle, array or ImageTransform) as a core transform.
     */
    public static function toTransform(mixed $transform): ?Transform
    {
        if (!$transform) {
            return null;
        }

        if (is_array($transform)) {
            $values = $transform;
        } else {
            try {
                $craft = $transform instanceof ImageTransform ? $transform : ImageTransforms::normalizeTransform($transform);
            } catch (Throwable) {
                return null;
            }
            if ($craft === null) {
                return null;
            }
            $values = [
                'width' => $craft->width,
                'height' => $craft->height,
                'mode' => $craft->mode,
                'position' => $craft->position,
                'format' => $craft->format,
                'quality' => $craft->quality,
            ];
        }

        $format = isset($values['format']) ? strtolower((string)$values['format']) : null;
        $format = $format === 'jpeg' ? 'jpg' : $format;

        try {
            return Transform::fromArray(array_filter([
                'width' => $values['width'] ?? null,
                'height' => $values['height'] ?? null,
                'mode' => $values['mode'] ?? null,
                'position' => $values['position'] ?? null,
                'format' => in_array($format, Transform::FORMATS, true) ? $format : null,
                'quality' => $values['quality'] ?? null,
            ], fn($value) => $value !== null && $value !== ''));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private function rowFor(Asset $asset): ?array
    {
        if (!$asset->id || !$asset->getVolumeId()) {
            return null;
        }

        try {
            if (!$asset->getVolume()->getFs() instanceof BynderFs) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        return Plugin::getInstance()->getRecords()->findByAssetId((int)$asset->id);
    }
}
