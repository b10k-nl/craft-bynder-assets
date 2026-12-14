<?php

namespace b10k\bynderassets\api;

/**
 * One asset as Bynder's REST API (v4 `/api/v4/media/`) returns it,
 * reduced to what the Craft side needs.
 *
 * @see https://api.bynder.com/reference/get_api-v4-media
 */
final class BynderMedia
{
    public const TYPES = ['image', 'video', 'document', 'audio', '3d'];

    /**
     * @param string[] $tags
     * @param array<string,string> $thumbnails mini, thul, webimage, …
     * @param array<string,string> $properties Metaproperty values by metaproperty name, e.g. `AltText`.
     * @param string[] $videoPreviewUrls Bynder's web-playable renditions of a video (MP4).
     * @param array<string,string[]> $propertyValues Metaproperty values by name, one by one.
     * @param array{x:float,y:float}|null $focalPoint Where the image's subject is, as
     * fractions of its width and height (0–1, from the top left); null when unset.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $type,
        public readonly ?string $extension,
        public readonly ?int $width,
        public readonly ?int $height,
        public readonly ?int $fileSize,
        public readonly ?int $dateModified,
        public readonly ?string $description,
        public readonly ?string $copyright,
        public readonly array $tags,
        public readonly bool $isPublic,
        public readonly bool $limited,
        public readonly array $thumbnails,
        public readonly ?string $transformBaseUrl,
        public readonly ?string $original,
        public readonly array $properties = [],
        public readonly array $videoPreviewUrls = [],
        public readonly ?array $focalPoint = null,
        public readonly array $propertyValues = [],
    ) {
    }

    /**
     * @param array<string,mixed> $item
     */
    public static function fromApi(array $item): ?self
    {
        $id = $item['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return null;
        }

        $extensions = $item['extension'] ?? [];
        $extension = is_array($extensions) ? ($extensions[0] ?? null) : $extensions;
        $extension = is_scalar($extension) && $extension !== '' ? strtolower((string)$extension) : null;

        $thumbnails = [];
        foreach ((array)($item['thumbnails'] ?? []) as $key => $url) {
            if (is_string($key) && is_string($url) && $url !== '') {
                $thumbnails[$key] = $url;
            }
        }

        // Older responses put the DAT base URL among the thumbnails.
        $transformBaseUrl = self::string($item['transformBaseUrl'] ?? null) ?? ($thumbnails['transformBaseUrl'] ?? null);

        $dateModified = self::string($item['dateModified'] ?? null);
        $timestamp = $dateModified !== null ? strtotime($dateModified) : false;

        $type = strtolower((string)($item['type'] ?? 'document'));

        // Metaproperties come as `property_<name>`: a list of values, or one value.
        $properties = [];
        $propertyValues = [];
        foreach ($item as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, 'property_')) {
                continue;
            }
            $values = array_filter(
                array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', is_array($value) ? $value : [$value]),
                fn(string $v) => $v !== '',
            );
            if ($values !== []) {
                $properties[substr($key, 9)] = implode(', ', array_unique($values));
                $propertyValues[substr($key, 9)] = array_values(array_unique($values));
            }
        }

        $width = self::int($item['width'] ?? null);
        $height = self::int($item['height'] ?? null);

        return new self(
            id: $id,
            name: self::string($item['name'] ?? null) ?? $id,
            type: in_array($type, self::TYPES, true) ? $type : 'document',
            extension: $extension,
            width: $width,
            height: $height,
            fileSize: self::int($item['fileSize'] ?? null),
            dateModified: $timestamp !== false ? $timestamp : null,
            description: self::string($item['description'] ?? null),
            copyright: self::string($item['copyright'] ?? null),
            tags: array_values(array_filter(array_map(fn($t) => is_scalar($t) ? (string)$t : null, (array)($item['tags'] ?? [])), fn($t) => $t !== null && $t !== '')),
            isPublic: (bool)($item['isPublic'] ?? false),
            limited: (bool)($item['limited'] ?? false),
            thumbnails: $thumbnails,
            transformBaseUrl: $transformBaseUrl,
            original: self::string($item['original'] ?? null),
            properties: $properties,
            videoPreviewUrls: array_values(array_filter(
                (array)($item['videoPreviewURLs'] ?? []),
                fn($url) => is_string($url) && str_starts_with($url, 'https://'),
            )),
            focalPoint: self::focalPoint($item, $width, $height),
            propertyValues: $propertyValues,
        );
    }

    /**
     * The focus point set in Bynder, as fractions. Bynder gives it in pixels
     * of the original (`activeOriginalFocusPoint: {x, y}`); fractions are
     * taken as they are.
     *
     * @param array<string,mixed> $item
     * @return array{x:float,y:float}|null
     */
    public static function focalPoint(array $item, ?int $width, ?int $height): ?array
    {
        $point = $item['activeOriginalFocusPoint'] ?? $item['focusPoint'] ?? $item['focalPoint'] ?? null;
        if (!is_array($point) || !is_numeric($point['x'] ?? null) || !is_numeric($point['y'] ?? null)) {
            return null;
        }

        $x = (float)$point['x'];
        $y = (float)$point['y'];
        if ($x > 1 || $y > 1) {
            if (!$width || !$height) {
                return null;
            }
            $x /= $width;
            $y /= $height;
        }
        if ($x < 0 || $y < 0 || $x > 1 || $y > 1) {
            return null;
        }

        return ['x' => round($x, 4), 'y' => round($y, 4)];
    }

    /**
     * The same asset with another focus point. Bynder's media list leaves the
     * focus point out; only the single-asset endpoint gives it.
     *
     * @param array{x:float,y:float}|null $focalPoint
     */
    public function withFocalPoint(?array $focalPoint): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            type: $this->type,
            extension: $this->extension,
            width: $this->width,
            height: $this->height,
            fileSize: $this->fileSize,
            dateModified: $this->dateModified,
            description: $this->description,
            copyright: $this->copyright,
            tags: $this->tags,
            isPublic: $this->isPublic,
            limited: $this->limited,
            thumbnails: $this->thumbnails,
            transformBaseUrl: $this->transformBaseUrl,
            original: $this->original,
            properties: $this->properties,
            videoPreviewUrls: $this->videoPreviewUrls,
            focalPoint: $focalPoint,
            propertyValues: $this->propertyValues,
        );
    }

    /**
     * Whether the image's subject is somewhere other than the middle — the
     * only case where a crop needs to know about it.
     */
    public function hasFocalPoint(): bool
    {
        return $this->focalPoint !== null
            && (abs($this->focalPoint['x'] - 0.5) > 0.001 || abs($this->focalPoint['y'] - 0.5) > 0.001);
    }

    /**
     * A file name for the Craft asset record: the Bynder name, made safe,
     * with the file's extension. Null when Bynder gives no extension.
     */
    public function filename(): ?string
    {
        if ($this->extension === null) {
            return null;
        }

        $base = preg_replace('/\.' . preg_quote($this->extension, '/') . '$/i', '', $this->name) ?? $this->name;
        $base = (string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $base);
        $base = trim((string)preg_replace('/-{2,}/', '-', $base), '-.');

        return ($base !== '' ? $base : $this->id) . '.' . $this->extension;
    }

    /**
     * The value of a metaproperty, by name (`AltText`) or API key (`property_AltText`).
     * Names are matched case-insensitively.
     */
    public function property(string $name): ?string
    {
        $name = preg_replace('/^property_/', '', trim($name)) ?? '';
        if ($name === '') {
            return null;
        }
        if (isset($this->properties[$name])) {
            return $this->properties[$name];
        }
        foreach ($this->properties as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The plain URL of the file.
     *
     * - Images: the DAT base URL, so transforms work.
     * - Videos: Bynder's MP4 preview, which every browser plays — the
     *   original may be a .mov, and is only reachable when public.
     * - Anything else: the original when public, else the web image.
     */
    public function url(): ?string
    {
        if ($this->type === 'image' && $this->transformBaseUrl !== null) {
            return $this->transformBaseUrl;
        }

        if ($this->type === 'video' && $this->videoPreviewUrls !== []) {
            foreach ($this->videoPreviewUrls as $url) {
                if (preg_match('/\.mp4(\?|$)/i', $url)) {
                    return $url;
                }
            }

            return $this->videoPreviewUrls[0];
        }

        return $this->original ?? $this->thumbnails['webimage'] ?? null;
    }

    public function thumbnailUrl(): ?string
    {
        return $this->thumbnails['thul'] ?? $this->thumbnails['webimage'] ?? $this->thumbnails['mini'] ?? null;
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
