<?php

namespace b10k\bynderassets\fs;

use b10k\bynderassets\api\BynderApi;
use b10k\bynderassets\api\BynderMedia;
use b10k\bynderassets\Plugin;
use Craft;
use craft\base\Fs;
use craft\errors\FsException;
use craft\helpers\App;
use craft\models\FsListing;
use Generator;

/**
 * A read-only filesystem backed by a Bynder portal.
 *
 * Files never leave Bynder. Craft keeps one asset record per Bynder asset
 * (a reference: name, size, alt, dimensions), kept in step by the plugin's
 * sync, and every URL and transform points at Bynder's CDN.
 */
class BynderFs extends Fs
{
    protected static bool $showHasUrlSetting = false;
    protected static bool $showUrlSetting = false;

    /** @var string Portal address, e.g. `acme.bynder.com` or `$BYNDER_PORTAL_URL`. */
    public string $portalUrl = '';

    public const AUTH_OAUTH = 'oauth';
    public const AUTH_TOKEN = 'token';

    /** Scopes the OAuth app needs. */
    public const SCOPES = ['asset:read', 'collection:read', 'meta.assetbank:read', 'asset.usage:write'];

    /** @var string `oauth` (an OAuth app, client credentials) or `token` (a permanent token). */
    public string $authMethod = self::AUTH_OAUTH;

    /** @var string OAuth app client ID, e.g. `$BYNDER_CLIENT_ID`. */
    public string $clientId = '';

    /** @var string OAuth app client secret, e.g. `$BYNDER_CLIENT_SECRET`. */
    public string $clientSecret = '';

    /** @var string Permanent token, e.g. `$BYNDER_TOKEN` — handy for development. */
    public string $token = '';

    /** @var string[] Bynder asset types to bring in. */
    public array $assetTypes = ['image', 'video', 'document'];

    /** @var string Only assets in this Bynder collection (its ID). */
    public string $collectionId = '';

    /** @var bool Show Bynder collections as sources in the Assets index and pickers. */
    public bool $showCollections = true;

    /**
     * Whether this volume gets collection sources: not when it is limited
     * to one collection already.
     */
    public function hasCollections(): bool
    {
        return $this->showCollections && trim((string)App::parseEnv($this->collectionId)) === '';
    }

    /** @var string Only assets with these tags (comma-separated). */
    public string $tags = '';

    /**
     * @var array<int,array{metaproperty?:string,values?:string}> Only assets with
     * these metaproperty options, e.g. `[['metaproperty' => 'Country', 'values' => 'Netherlands, Belgium']]`.
     * Rows combine with AND; the values within a row with OR.
     */
    public array $metaproperties = [];

    /**
     * The metaproperty filters with environment variables resolved and empty rows left out.
     *
     * @return array<string,string[]> Option names by metaproperty name.
     */
    public function getMetapropertyFilters(): array
    {
        $filters = [];
        foreach ($this->metaproperties as $row) {
            if (!is_array($row)) {
                continue;
            }
            // API names have underscores where Bynder's labels have spaces: Usage_Rights.
            $name = str_replace(' ', '_', preg_replace('/^property_/', '', trim((string)App::parseEnv((string)($row['metaproperty'] ?? '')))) ?? '');
            $values = array_values(array_filter(
                array_map('trim', explode(',', (string)App::parseEnv((string)($row['values'] ?? '')))),
                fn(string $value) => $value !== '',
            ));
            if ($name !== '' && $values !== []) {
                $filters[$name] = array_values(array_unique([...($filters[$name] ?? []), ...$values]));
            }
        }

        return $filters;
    }

    /**
     * The portal's metaproperties and their options, for the filter
     * dropdowns; null when Bynder can't be reached (not set up yet).
     * Cached for ten minutes.
     *
     * @return array<int,array{name:string, label:string, options:array<int,array{name:string, label:string}>}>|null
     */
    public function getMetapropertyChoices(): ?array
    {
        $domain = $this->getPortalDomain();
        if ($domain === '' || $this->missingEnvVars() !== []) {
            return null;
        }

        $cache = Craft::$app->getCache();
        $key = 'bynder-assets:metaproperties:' . $domain;
        $choices = $cache->get($key);
        if (is_array($choices)) {
            return $choices;
        }

        try {
            $choices = $this->getApi()->metaproperties();
        } catch (\Throwable $e) {
            Craft::warning("Couldn’t load Bynder metaproperties: {$e->getMessage()}", __METHOD__);
            return null;
        }
        $cache->set($key, $choices, 600);

        return $choices;
    }

    /** DAT: Bynder resizes and crops on the fly (Dynamic Asset Transformation). */
    public const IMAGES_DAT = 'dat';
    /** Bynder's fixed derivatives; Craft transforms pick a derivative by handle. */
    public const IMAGES_DERIVATIVES = 'derivatives';
    /** Craft makes the transforms itself, into the volume's transform filesystem. */
    public const IMAGES_CRAFT = 'craft';

    /** @var string How image URLs and transforms are made: `dat`, `derivatives` or `craft`. */
    public string $imageUrls = self::IMAGES_DAT;

    /** @var string The Bynder derivative for plain image URLs when not using DAT, e.g. `webimage`. */
    public string $imageDerivative = 'webimage';

    /** @var bool Tell Bynder where its assets are used on the site (Bynder's Asset Tracker). */
    public bool $reportUsage = false;

    /**
     * @var string The integration ID Bynder files usage under. Bynder issues it
     * per integration; ask your Bynder contact.
     */
    public string $usageIntegrationId = '';

    public const ALT_BYNDER = 'bynder';
    public const ALT_CRAFT = 'craft';
    /** Craft only: Bynder never touches alternative text. */
    public const ALT_CRAFT_ONLY = 'craftOnly';

    public const ALT_FROM_DESCRIPTION = 'description';
    public const ALT_FROM_METAPROPERTY = 'metaproperty';

    /**
     * @var string Who owns alternative text: `bynder` (synced, read-only in
     * Craft) or `craft` (written in Craft; Bynder only fills it on import).
     */
    public string $altOwner = self::ALT_BYNDER;

    /** @var string Where Bynder keeps alt text: `description` or `metaproperty`. */
    public string $altSource = self::ALT_FROM_DESCRIPTION;

    /** @var string The metaproperty holding alt text, e.g. `AltText`. */
    public string $altMetaproperty = '';

    /**
     * Whether Bynder fills in empty alternative text (Craft manages it, Bynder helps).
     */
    public function fillsEmptyAlt(): bool
    {
        return $this->altOwner === self::ALT_CRAFT;
    }

    public function isAltManagedInBynder(): bool
    {
        return $this->altOwner === self::ALT_BYNDER;
    }

    /**
     * The alternative text Bynder has for an asset, per these settings.
     */
    public function bynderAlt(BynderMedia $media): ?string
    {
        $alt = $this->altSource === self::ALT_FROM_METAPROPERTY
            ? $media->property((string)App::parseEnv($this->altMetaproperty))
            : $media->description;
        $alt = $alt !== null ? trim($alt) : null;

        return $alt !== '' ? $alt : null;
    }

    /**
     * Environment variables this filesystem refers to that aren't set —
     * the usual reason a fresh install can't connect.
     *
     * @return string[] Names, e.g. `BYNDER_CLIENT_SECRET`.
     */
    public function missingEnvVars(): array
    {
        $values = [$this->portalUrl];
        $values = [...$values, ...($this->authMethod === self::AUTH_TOKEN ? [$this->token] : [$this->clientId, $this->clientSecret])];

        $missing = [];
        foreach ($values as $value) {
            if (preg_match('/^\$(\w+)$/', trim($value), $m) && App::env($m[1]) === null) {
                $missing[] = $m[1];
            }
        }

        return $missing;
    }

    public function getUsageIntegrationId(): ?string
    {
        if (!$this->reportUsage) {
            return null;
        }
        $id = trim((string)App::parseEnv($this->usageIntegrationId));

        return $id !== '' && !str_starts_with($id, '$') ? $id : null;
    }

    /**
     * Changed filters bring the volume's assets in step on their own.
     */
    public function afterSave(bool $isNew): void
    {
        parent::afterSave($isNew);
        try {
            Plugin::getInstance()->getSync()->syncChangedVolumes($this);
        } catch (\Throwable $e) {
            Craft::warning("Couldn’t queue a Bynder sync: {$e->getMessage()}", __METHOD__);
        }
    }

    public static function displayName(): string
    {
        return 'Bynder';
    }

    public function __construct($config = [])
    {
        if (array_key_exists('assetTypes', $config)) {
            $config['assetTypes'] = array_values(array_intersect(BynderMedia::TYPES, is_array($config['assetTypes']) ? $config['assetTypes'] : []));
        }
        // Filesystems saved before OAuth support had only a token.
        if (!isset($config['authMethod']) && !empty($config['token']) && empty($config['clientId'])) {
            $config['authMethod'] = self::AUTH_TOKEN;
        }
        // An editable table posts '' when empty.
        if (array_key_exists('metaproperties', $config) && !is_array($config['metaproperties'])) {
            $config['metaproperties'] = [];
        }
        if (isset($config['metaproperties'])) {
            // Options come as text (`a, b`) or, from the option checkboxes, as a list.
            $config['metaproperties'] = array_values(array_filter(array_map(fn($row) => [
                'metaproperty' => trim((string)($row['metaproperty'] ?? '')),
                'values' => is_array($row['values'] ?? null)
                    ? implode(', ', array_filter(array_map(fn($v) => trim((string)$v), $row['values']), fn($v) => $v !== ''))
                    : trim((string)($row['values'] ?? '')),
            ], array_filter($config['metaproperties'], 'is_array')), fn($row) => $row['metaproperty'] !== '' || $row['values'] !== ''));
        }
        // Files always have URLs: Bynder's CDN.
        $config['hasUrls'] = true;

        parent::__construct($config);
    }

    /**
     * @return array<int,mixed>
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['portalUrl'], 'required'];
        $rules[] = [['authMethod'], 'in', 'range' => [self::AUTH_OAUTH, self::AUTH_TOKEN]];
        $rules[] = [['clientId', 'clientSecret'], 'required', 'when' => fn(self $fs) => $fs->authMethod === self::AUTH_OAUTH];
        $rules[] = [['token'], 'required', 'when' => fn(self $fs) => $fs->authMethod === self::AUTH_TOKEN];
        $rules[] = [['assetTypes'], 'required'];
        $rules[] = [['imageUrls'], 'in', 'range' => [self::IMAGES_DAT, self::IMAGES_DERIVATIVES, self::IMAGES_CRAFT]];
        $rules[] = [['imageDerivative'], 'required', 'when' => fn(self $fs) => $fs->imageUrls !== self::IMAGES_DAT];
        $rules[] = [['metaproperties'], function(string $attribute) {
            foreach ($this->metaproperties as $row) {
                $name = trim((string)($row['metaproperty'] ?? ''));
                $values = trim((string)($row['values'] ?? ''));
                if (($name === '') !== ($values === '')) {
                    $this->addError($attribute, Craft::t('bynder-assets', 'Each metaproperty filter needs a metaproperty and at least one option.'));
                    return;
                }
            }
        }];
        $rules[] = [['altOwner'], 'in', 'range' => [self::ALT_BYNDER, self::ALT_CRAFT, self::ALT_CRAFT_ONLY]];
        $rules[] = [['altSource'], 'in', 'range' => [self::ALT_FROM_DESCRIPTION, self::ALT_FROM_METAPROPERTY]];
        $rules[] = [['altMetaproperty'], 'required', 'when' => fn(self $fs) => $fs->altSource === self::ALT_FROM_METAPROPERTY && $fs->altOwner !== self::ALT_CRAFT_ONLY];
        $rules[] = [['usageIntegrationId'], 'required', 'when' => fn(self $fs) => $fs->reportUsage];
        $rules[] = [['usageIntegrationId'], function(string $attribute) {
            $id = trim((string)App::parseEnv($this->usageIntegrationId));
            // Leave unset environment variables alone, so the config can be deployed before the ID exists.
            if ($id === '' || str_starts_with($id, '$')) {
                return;
            }
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
                $this->addError($attribute, Craft::t('bynder-assets', 'Bynder integration IDs are UUIDs, like 3fa85f64-5717-4562-b3fc-2c963f66afa6. Ask Bynder for the ID of your Craft CMS integration.'));
            }
        }, 'when' => fn(self $fs) => $fs->reportUsage];

        return $rules;
    }

    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('bynder-assets/_fs/settings', [
            'fs' => $this,
            'scopes' => self::SCOPES,
            'metapropertyChoices' => $this->getMetapropertyChoices(),
            'typeOptions' => [
                ['value' => 'image', 'label' => Craft::t('app', 'Image')],
                ['value' => 'video', 'label' => Craft::t('app', 'Video')],
                ['value' => 'document', 'label' => Craft::t('bynder-assets', 'Document')],
                ['value' => 'audio', 'label' => Craft::t('app', 'Audio')],
                ['value' => '3d', 'label' => '3D'],
            ],
        ]);
    }

    // Bynder access
    // -------------------------------------------------------------------------

    public function getPortalDomain(): string
    {
        $value = trim((string)App::parseEnv($this->portalUrl));
        if ($value === '' || str_starts_with($value, '$')) {
            return '';
        }
        $host = parse_url(str_contains($value, '://') ? $value : 'https://' . $value, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    public function getApi(): BynderApi
    {
        return new BynderApi($this->getPortalDomain(), $this->getAccessToken());
    }

    /**
     * The token for API calls: the permanent token, or an OAuth access token
     * fetched with the app's credentials and cached until shortly before it expires.
     */
    public function getAccessToken(): string
    {
        if ($this->authMethod === self::AUTH_TOKEN) {
            return trim((string)App::parseEnv($this->token));
        }

        $domain = $this->getPortalDomain();
        $clientId = trim((string)App::parseEnv($this->clientId));
        $clientSecret = trim((string)App::parseEnv($this->clientSecret));
        $cache = Craft::$app->getCache();
        $key = 'bynder-assets:token:' . sha1($domain . '|' . $clientId . '|' . $clientSecret);

        $token = $cache->get($key);
        if (is_string($token) && $token !== '') {
            return $token;
        }

        $result = BynderApi::clientCredentialsToken($domain, $clientId, $clientSecret, self::SCOPES);
        $cache->set($key, $result['token'], max(30, $result['expiresIn'] - 120));

        return $result['token'];
    }

    /**
     * The Bynder query that selects this volume's assets.
     *
     * @return array<string,string>
     */
    public function getMediaQuery(): array
    {
        return array_filter([
            'type' => implode(',', $this->assetTypes),
            'collectionId' => trim((string)App::parseEnv($this->collectionId)),
            'tags' => implode(',', array_filter(array_map('trim', explode(',', (string)App::parseEnv($this->tags))))),
        ], fn($v) => $v !== '') + $this->metapropertyQuery();
    }

    /**
     * Bynder filters by metaproperty option with `property_<name>=<option>`;
     * several options of one metaproperty are comma-separated.
     *
     * @return array<string,string>
     */
    private function metapropertyQuery(): array
    {
        $query = [];
        foreach ($this->getMetapropertyFilters() as $name => $values) {
            $query['property_' . $name] = implode(',', $values);
        }

        return $query;
    }

    public function getRootUrl(): ?string
    {
        $domain = $this->getPortalDomain();

        return $domain !== '' ? "https://$domain/" : null;
    }

    // Reading: answered from the synced records
    // -------------------------------------------------------------------------

    public function getFileList(string $directory = '', bool $recursive = true): Generator
    {
        foreach (Plugin::getInstance()->getRecords()->listForFs($this) as $row) {
            yield new FsListing([
                'dirname' => '',
                'basename' => $row['filename'],
                'type' => 'file',
                'fileSize' => $row['size'] !== null ? (int)$row['size'] : null,
                'dateModified' => $row['dateModified'] !== null ? (int)$row['dateModified'] : null,
            ]);
        }
    }

    public function fileExists(string $path): bool
    {
        return $this->recordFor($path) !== null;
    }

    public function getFileSize(string $uri): int
    {
        return (int)($this->recordFor($uri)['size'] ?? 0);
    }

    public function getDateModified(string $uri): int
    {
        return (int)($this->recordFor($uri)['dateModified'] ?? 0);
    }

    public function directoryExists(string $path): bool
    {
        return $path === '' || $path === '/';
    }

    /**
     * Streams the file from Bynder, for downloads from the control panel.
     *
     * @return resource
     */
    public function getFileStream(string $uriPath)
    {
        $row = $this->recordFor($uriPath);
        $url = $row !== null ? $this->sourceUrl($row) : null;
        if (!is_string($url) || $url === '') {
            throw new FsException("“{$uriPath}” isn’t available from Bynder.");
        }

        $response = Craft::createGuzzleClient(['timeout' => 120])->get($url, ['stream' => true]);
        $stream = $response->getBody()->detach();
        if (!is_resource($stream)) {
            throw new FsException("Couldn’t read “{$uriPath}” from Bynder.");
        }

        return $stream;
    }

    /**
     * The URL of the file itself: for images the original (what Craft makes
     * its own transforms from), via Bynder's download endpoint when it isn't
     * public; else the URL the site uses.
     *
     * @param array<string,mixed> $row
     */
    public function sourceUrl(array $row): ?string
    {
        if (($row['type'] ?? null) === 'image') {
            $original = \b10k\bynderassets\services\Records::dataOf($row)['original'] ?? null;
            if (is_string($original) && $original !== '') {
                return $original;
            }
            try {
                $url = $this->getApi()->downloadUrl((string)$row['bynderId']);
                if ($url !== null) {
                    return $url;
                }
            } catch (\Throwable $e) {
                Craft::warning("Couldn’t get the download URL of {$row['bynderId']}: {$e->getMessage()}", __METHOD__);
            }
        }

        $url = $row['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    public function read(string $path): string
    {
        $stream = $this->getFileStream($path);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return $contents === false ? '' : $contents;
    }

    // Writing: not here. Files are managed in Bynder.
    // -------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $config
     */
    public function write(string $path, string $contents, array $config = []): void
    {
        $this->readOnly();
    }

    /**
     * @param array<string,mixed> $config
     */
    public function writeFileFromStream(string $path, $stream, array $config = []): void
    {
        $this->readOnly();
    }

    public function deleteFile(string $path): void
    {
        $this->readOnly();
    }

    /**
     * @param array<string,mixed> $config
     */
    public function renameFile(string $path, string $newPath, array $config = []): void
    {
        $this->readOnly();
    }

    /**
     * @param array<string,mixed> $config
     */
    public function copyFile(string $path, string $newPath, array $config = []): void
    {
        $this->readOnly();
    }

    /**
     * @param array<string,mixed> $config
     */
    public function createDirectory(string $path, array $config = []): void
    {
        $this->readOnly();
    }

    public function deleteDirectory(string $path): void
    {
        $this->readOnly();
    }

    public function renameDirectory(string $path, string $newName): void
    {
        $this->readOnly();
    }

    /**
     * @return array<string,mixed>|null
     */
    private function recordFor(string $path): ?array
    {
        return Plugin::getInstance()->getRecords()->findByFilename($this, basename($path));
    }

    private function readOnly(): never
    {
        throw new FsException(Craft::t('bynder-assets', 'Files in a Bynder volume are managed in Bynder.'));
    }
}
