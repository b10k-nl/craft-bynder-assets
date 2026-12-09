<?php

namespace b10k\bynderassets;

use b10k\dam\Asset;
use b10k\dam\ProviderInterface;
use b10k\dam\Transform;

/**
 * Maps Universal Compact View payloads onto assets and builds Dynamic Asset
 * Transformation (DAT) URLs.
 *
 * DAT syntax: `<DAT derivative URL>?io=transform:fill,width:800,height:600,gravity:center&format=webp&quality=80`
 *
 * @see https://developers.bynder.com/universal-compact-view
 * @see https://support.bynder.com/hc/en-us/articles/18953104053266
 */
final class BynderProvider implements ProviderInterface
{
    public const HANDLE = 'bynder';

    /** Core transform positions → DAT gravity values. */
    private const GRAVITY = [
        'top-left' => 'topleft',
        'top-center' => 'top',
        'top-right' => 'topright',
        'center-left' => 'left',
        'center-center' => 'center',
        'center-right' => 'right',
        'bottom-left' => 'bottomleft',
        'bottom-center' => 'bottom',
        'bottom-right' => 'bottomright',
    ];

    private const TYPES = [
        'IMAGE' => Asset::TYPE_IMAGE,
        'VIDEO' => Asset::TYPE_VIDEO,
        'DOCUMENT' => Asset::TYPE_DOCUMENT,
        'AUDIO' => Asset::TYPE_AUDIO,
    ];

    /**
     * @param string $urlDerivative Bynder derivative for the plain file URL.
     * @param string $transformDerivative Derivative whose URL takes DAT parameters.
     * @param string $thumbnailDerivative Derivative for control-panel thumbnails.
     */
    public function __construct(
        private readonly string $urlDerivative = 'webImage',
        private readonly string $transformDerivative = 'transformBaseUrl',
        private readonly string $thumbnailDerivative = 'thumbnail',
    ) {
    }

    public function getHandle(): string
    {
        return self::HANDLE;
    }

    public function getDisplayName(): string
    {
        return 'Bynder';
    }

    /**
     * @param array<string,mixed> $payload One asset from UCV's `onSuccess`.
     */
    public function normalize(array $payload): ?Asset
    {
        $id = $payload['databaseId'] ?? $payload['id'] ?? null;
        if (!is_scalar($id) || (string)$id === '') {
            return null;
        }

        $files = is_array($payload['files'] ?? null) ? $payload['files'] : [];
        $originalUrl = self::string($payload['originalUrl'] ?? null);

        $url = $this->fileUrl($files, $this->urlDerivative)
            ?? $this->fileUrl($files, 'webImage')
            ?? $originalUrl
            ?? $this->firstFileUrl($files);

        if ($url === null) {
            return null;
        }

        $type = self::TYPES[strtoupper((string)($payload['type'] ?? ''))] ?? Asset::TYPE_DOCUMENT;
        $datUrl = $this->fileUrl($files, $this->transformDerivative);

        // Original size: the asset's own fields when selected, else the original or DAT file.
        // (Never a derivative such as webImage: that would cap transforms at its size.)
        $width = self::int($payload['width'] ?? null)
            ?? self::int($files['original']['width'] ?? null)
            ?? self::int($files[$this->transformDerivative]['width'] ?? null);
        $height = self::int($payload['height'] ?? null)
            ?? self::int($files['original']['height'] ?? null)
            ?? self::int($files[$this->transformDerivative]['height'] ?? null);

        $name = self::string($payload['name'] ?? null) ?? (string)$id;

        return new Asset(
            provider: self::HANDLE,
            id: (string)$id,
            name: $name,
            type: $type,
            url: $url,
            thumbnailUrl: $this->fileUrl($files, $this->thumbnailDerivative) ?? $this->fileUrl($files, 'thumbnail'),
            width: $width,
            height: $height,
            extension: $this->extension($payload, $url),
            description: self::string($payload['description'] ?? null),
            copyright: self::string($payload['copyright'] ?? null),
            tags: $this->tags($payload['tags'] ?? []),
            limitedUse: (bool)($payload['isLimitedUse'] ?? false),
            data: array_filter([
                'datUrl' => $datUrl,
                'originalUrl' => $originalUrl,
                // UCV's own (GraphQL) id, used to preselect the asset when the picker reopens.
                'ucvId' => isset($payload['id']) && is_scalar($payload['id']) ? (string)$payload['id'] : null,
            ], fn($value) => $value !== null),
        );
    }

    public function supportsTransforms(Asset $asset): bool
    {
        return $asset->isImage() && is_string($asset->data('datUrl')) && $asset->data('datUrl') !== '';
    }

    public function transformUrl(Asset $asset, Transform $transform): string
    {
        $base = $asset->data('datUrl');
        if (!$this->supportsTransforms($asset) || !is_string($base)) {
            return $asset->url;
        }

        $params = [];

        $focalPoint = self::focalPoint($asset);
        $operation = $this->operation($asset, $transform, $focalPoint !== null);
        if ($operation !== null) {
            $params[] = 'io=' . $operation;
            // Crops follow the focus point, as Craft's own transforms do.
            if ($focalPoint !== null && preg_match('/^transform:(fill|crop),/', $operation) === 1) {
                $params[] = 'focuspoint=' . self::fraction($focalPoint['x']) . ',' . self::fraction($focalPoint['y']);
            }
        }
        if ($transform->format !== null) {
            $params[] = 'format=' . $transform->format;
        }
        // DAT applies quality to JPG and WebP only.
        if ($transform->quality !== null && in_array($transform->format, [null, 'jpg', 'webp'], true)) {
            $params[] = 'quality=' . $transform->quality;
        }

        if ($params === []) {
            return $base;
        }

        return $base . (str_contains($base, '?') ? '&' : '?') . implode('&', $params);
    }

    /**
     * The `io=transform:…` value, or null when no resize is asked for.
     */
    private function operation(Asset $asset, Transform $transform, bool $hasFocalPoint = false): ?string
    {
        // DAT requires sizes smaller than the derivative; never ask for more than the original.
        $width = $transform->width;
        $height = $transform->height;
        if ($width !== null && $height !== null) {
            // Both sides: shrink them together, so the crop keeps the asked-for shape.
            $factor = min(
                1,
                $asset->width ? $asset->width / $width : 1,
                $asset->height ? $asset->height / $height : 1,
            );
            $width = max(1, (int)floor($width * $factor));
            $height = max(1, (int)floor($height * $factor));
        } else {
            $width = $this->cap($width, $asset->width);
            $height = $this->cap($height, $asset->height);
        }

        if ($width === null && $height === null) {
            return null;
        }

        $mode = $transform->mode;

        // One side only: a proportional resize, whatever the mode.
        if ($width === null || $height === null) {
            $mode = Transform::MODE_SCALE;
            if ($asset->width && $asset->height) {
                $ratio = $asset->height / $asset->width;
                $width ??= max(1, (int)round($height / $ratio));
                $height ??= max(1, (int)round($width * $ratio));
            }
        }

        $parts = ['transform:' . $mode];
        if ($width !== null) {
            $parts[] = 'width:' . $width;
        }
        if ($height !== null) {
            $parts[] = 'height:' . $height;
        }
        // With a focus point, that decides what stays in the crop.
        if (!$hasFocalPoint && in_array($mode, [Transform::MODE_FILL, Transform::MODE_CROP], true)) {
            $parts[] = 'gravity:' . self::GRAVITY[$transform->position];
        }

        return implode(',', $parts);
    }

    /**
     * The asset's focus point (`data.focalPoint`, fractions), when set.
     *
     * @return array{x:float,y:float}|null
     */
    private static function focalPoint(Asset $asset): ?array
    {
        $point = $asset->data('focalPoint');
        if (!is_array($point) || !is_numeric($point['x'] ?? null) || !is_numeric($point['y'] ?? null)) {
            return null;
        }

        return ['x' => (float)$point['x'], 'y' => (float)$point['y']];
    }

    private static function fraction(float $value): string
    {
        return rtrim(rtrim(number_format(max(0, min(1, $value)), 4, '.', ''), '0'), '.') ?: '0';
    }

    private function cap(?int $requested, ?int $original): ?int
    {
        if ($requested === null) {
            return null;
        }

        return $original !== null && $original > 0 ? min($requested, $original) : $requested;
    }

    /**
     * @param array<string,mixed> $files
     */
    private function fileUrl(array $files, string $derivative): ?string
    {
        $file = $files[$derivative] ?? null;

        return is_array($file) ? self::string($file['url'] ?? null) : null;
    }

    /**
     * @param array<string,mixed> $files
     */
    private function firstFileUrl(array $files): ?string
    {
        foreach ($files as $file) {
            if (is_array($file) && ($url = self::string($file['url'] ?? null)) !== null) {
                return $url;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function extension(array $payload, string $url): ?string
    {
        $extensions = $payload['extensions'] ?? $payload['extension'] ?? null;
        if (is_array($extensions) && isset($extensions[0]) && is_scalar($extensions[0])) {
            return strtolower((string)$extensions[0]);
        }
        if (is_string($extensions) && $extensions !== '') {
            return strtolower($extensions);
        }

        $path = parse_url($url, PHP_URL_PATH);
        $extension = is_string($path) ? pathinfo($path, PATHINFO_EXTENSION) : '';

        return $extension !== '' ? strtolower($extension) : null;
    }

    /**
     * UCV returns tags as strings; accept `{ name }` objects too.
     *
     * @return string[]
     */
    private function tags(mixed $tags): array
    {
        if (!is_array($tags)) {
            return [];
        }

        $names = [];
        foreach ($tags as $tag) {
            $name = is_array($tag) ? ($tag['name'] ?? null) : $tag;
            if (is_scalar($name) && (string)$name !== '') {
                $names[] = (string)$name;
            }
        }

        return array_values(array_unique($names));
    }

    private static function string(mixed $value): ?string
    {
        return is_scalar($value) && (string)$value !== '' ? (string)$value : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) && (int)$value > 0 ? (int)$value : null;
    }
}
