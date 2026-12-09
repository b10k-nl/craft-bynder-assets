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
        [$row, $fs] = $this->rowFor($event->asset);
        if ($row === null || $fs === null) {
            return;
        }

        // Craft makes this transform itself, from the original, into the transform filesystem.
        if ($event->transform && $row['type'] === 'image' && $this->craftTransforms($event->asset, $fs)) {
            return;
        }

        $event->url = $this->url($row, $event->transform, $fs);
        $event->handled = true;
    }

    public function handleThumbUrl(DefineAssetThumbUrlEvent $event): void
    {
        [$row, $fs] = $this->rowFor($event->asset);
        if ($row === null) {
            return;
        }

        if ($row['type'] === 'image' && $this->usesDat($row, $fs)) {
            $event->url = $this->url($row, ['width' => $event->width, 'height' => $event->height, 'mode' => 'crop'], $fs);
        } else {
            $event->url = $row['thumbnailUrl'] ?: null;
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    public function url(array $row, mixed $transform = null, ?BynderFs $fs = null): ?string
    {
        if ($row['type'] !== 'image') {
            return $row['url'] ?: null;
        }

        if (!$this->usesDat($row, $fs)) {
            return $this->derivativeUrl($row, $transform, $fs);
        }

        $plain = $row['url'] ?: null;
        if (!$transform) {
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
            data: array_filter([
                'datUrl' => (string)$row['transformBaseUrl'],
                'focalPoint' => Records::focalPointOf($row),
            ]),
        );

        return Plugin::getInstance()->getProvider()->transformUrl($asset, $t);
    }

    /**
     * Without DAT: one of Bynder's fixed derivatives. A named Craft transform
     * whose handle matches a derivative (say `hero` and a `hero` derivative)
     * gets that one; anything else the volume's default derivative.
     *
     * @param array<string,mixed> $row
     */
    public function derivativeUrl(array $row, mixed $transform = null, ?BynderFs $fs = null): ?string
    {
        $data = Records::dataOf($row);
        $derivatives = array_filter((array)($data['thumbnails'] ?? []), fn($url) => is_string($url) && $url !== '');

        $handle = match (true) {
            is_string($transform) => $transform,
            $transform instanceof ImageTransform => $transform->handle,
            default => null,
        };
        if (is_string($handle) && $handle !== '') {
            foreach ($derivatives as $name => $url) {
                if (strcasecmp((string)$name, $handle) === 0) {
                    return $url;
                }
            }
        }

        $default = $fs !== null ? trim($fs->imageDerivative) : 'webimage';
        foreach ($derivatives as $name => $url) {
            if (strcasecmp((string)$name, $default) === 0) {
                return $url;
            }
        }

        $original = $data['original'] ?? null;

        return $derivatives['webimage'] ?? (is_string($original) && $original !== '' ? $original : null) ?? ($row['url'] ?: null);
    }

    /**
     * Whether image URLs go through DAT: the volume says so and Bynder gave
     * the asset a DAT URL (portals without DAT don't).
     *
     * @param array<string,mixed> $row
     */
    public function usesDat(array $row, ?BynderFs $fs): bool
    {
        return ($fs === null || $fs->imageUrls === BynderFs::IMAGES_DAT) && !empty($row['transformBaseUrl']);
    }

    /**
     * Whether Craft makes this volume's transforms itself: the volume asks
     * for it and has a transform filesystem to write them to (a Bynder
     * volume can't hold files).
     */
    public function craftTransforms(Asset $asset, BynderFs $fs): bool
    {
        if ($fs->imageUrls !== BynderFs::IMAGES_CRAFT) {
            return false;
        }

        try {
            return !$asset->getVolume()->getTransformFs() instanceof BynderFs;
        } catch (Throwable) {
            return false;
        }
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
     * The sync record and filesystem of an asset in a Bynder volume.
     *
     * @return array{0:array<string,mixed>|null,1:BynderFs|null}
     */
    private function rowFor(Asset $asset): array
    {
        if (!$asset->id || !$asset->getVolumeId()) {
            return [null, null];
        }

        try {
            $fs = $asset->getVolume()->getFs();
        } catch (Throwable) {
            return [null, null];
        }
        if (!$fs instanceof BynderFs) {
            return [null, null];
        }

        return [Plugin::getInstance()->getRecords()->findByAssetId((int)$asset->id), $fs];
    }
}
