<?php

namespace b10k\bynderassets\api;

use Craft;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * A small client for Bynder's REST API v4, authenticated with a permanent
 * token (or any OAuth access token) as a Bearer header.
 */
class BynderApi
{
    /** Bynder's maximum page size for `/api/v4/media/`. */
    public const MAX_LIMIT = 1000;

    private Client $client;

    public function __construct(private readonly string $portalDomain, string $token, ?Client $client = null)
    {
        if ($portalDomain === '' || $token === '') {
            throw new RuntimeException('The Bynder portal and access token are required.');
        }

        $this->client = $client ?? Craft::createGuzzleClient([
            'base_uri' => 'https://' . $portalDomain . '/',
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
            'timeout' => 60,
        ]);
    }

    /**
     * Gets an access token for an OAuth app with the client-credentials grant.
     *
     * @param string[] $scopes
     * @return array{token:string, expiresIn:int}
     * @see https://api.bynder.com/reference/post_v6-authentication-oauth2-token-client-credentials
     */
    public static function clientCredentialsToken(string $portalDomain, string $clientId, string $clientSecret, array $scopes, ?Client $client = null): array
    {
        if ($portalDomain === '' || $clientId === '' || $clientSecret === '') {
            throw new RuntimeException('The Bynder portal, client ID and client secret are required.');
        }

        $client ??= Craft::createGuzzleClient(['timeout' => 30]);

        try {
            $response = $client->post('https://' . $portalDomain . '/v6/authentication/oauth2/token', [
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'scope' => implode(' ', $scopes),
                ],
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Bynder refused the OAuth app credentials: ' . $e->getMessage(), 0, $e);
        }

        $data = json_decode((string)$response->getBody(), true);
        $token = is_array($data) ? ($data['access_token'] ?? null) : null;
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('Bynder returned no access token.');
        }

        return [
            'token' => $token,
            'expiresIn' => max(60, (int)($data['expires_in'] ?? 3600)),
        ];
    }

    public function getPortalDomain(): string
    {
        return $this->portalDomain;
    }

    /**
     * The user the token belongs to: a cheap way to test the connection.
     *
     * @return array<string,mixed>
     */
    public function currentUser(): array
    {
        return $this->get('api/v4/currentUser/');
    }

    /**
     * The portal's account, as Bynder returns it.
     *
     * @see https://api.bynder.com/reference/get_api-v4-account
     * @return array<mixed>
     */
    public function account(): array
    {
        return $this->get('api/v4/account/');
    }

    /**
     * The account's ID, wherever this API version puts it.
     *
     * @param array<mixed> $account
     */
    public static function accountIdOf(array $account): ?string
    {
        foreach (['id', 'accountId', 'account_id'] as $key) {
            $id = $account[$key] ?? null;
            if (is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
                return strtolower($id);
            }
        }

        return null;
    }

    /**
     * One page of assets.
     *
     * @param array<string,scalar> $query Bynder filters: type, collectionId, tags, propertyOptionId, …
     * @return BynderMedia[]
     */
    public function media(array $query = [], int $page = 1, int $limit = 200): array
    {
        $items = $this->get('api/v4/media/', array_filter([
            ...$query,
            'page' => $page,
            'limit' => min(self::MAX_LIMIT, max(1, $limit)),
        ], fn($v) => $v !== ''));

        return array_values(array_filter(array_map(
            fn($item) => is_array($item) ? BynderMedia::fromApi($item) : null,
            array_is_list($items) ? $items : ($items['media'] ?? []),
        )));
    }

    /**
     * Tells Bynder an asset is used at a URL (Bynder's Asset Tracker).
     *
     * @see https://api.bynder.com/reference/post_api-media-usage
     */
    public function addUsage(string $integrationId, string $assetId, string $uri, string $additional = ''): void
    {
        $this->send('POST', 'api/media/usage', ['form_params' => array_filter([
            'integration_id' => $integrationId,
            'asset_id' => $assetId,
            'uri' => $uri,
            'timestamp' => gmdate('Y-m-d\\TH:i:s\\Z'),
            'additional' => $additional,
        ], fn($v) => $v !== '')]);
    }

    /**
     * Tells Bynder an asset is no longer used at a URL.
     *
     * @see https://api.bynder.com/reference/delete_api-media-usage
     */
    public function deleteUsage(string $integrationId, string $assetId, string $uri): void
    {
        $this->send('DELETE', 'api/media/usage', ['query' => [
            'integration_id' => $integrationId,
            'asset_id' => $assetId,
            'uri' => $uri,
        ]]);
    }

    /**
     * @param array<string,mixed> $options
     */
    private function send(string $method, string $path, array $options): void
    {
        try {
            $this->client->request($method, $path, $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException("Bynder API $method $path failed: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * One page of collections, by name.
     *
     * @see https://api.bynder.com/reference/get_api-v4-collections
     * @return array<int,array{id:string, name:string, count:int}>
     */
    public function collections(int $page = 1, int $limit = 200): array
    {
        $items = $this->get('api/v4/collections/', [
            'page' => $page,
            'limit' => min(self::MAX_LIMIT, max(1, $limit)),
            'orderBy' => 'name asc',
        ]);

        $collections = [];
        foreach (array_is_list($items) ? $items : ($items['collections'] ?? []) as $item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            $name = $item['name'] ?? null;
            $collections[] = [
                'id' => $id,
                'name' => is_scalar($name) && (string)$name !== '' ? (string)$name : $id,
                'count' => (int)($item['collectionCount'] ?? 0),
            ];
        }

        return $collections;
    }

    /**
     * The portal's metaproperties that have options, with their options:
     * what an asset can be filtered by.
     *
     * @see https://api.bynder.com/reference/get_api-v4-metaproperties
     * @return array<int,array{name:string, label:string, options:array<int,array{name:string, label:string}>}>
     */
    public function metaproperties(): array
    {
        return self::parseMetaproperties($this->get('api/v4/metaproperties/', ['options' => 1]));
    }

    /**
     * @param array<mixed> $items `/api/v4/metaproperties/`: metaproperties by name.
     * @return array<int,array{name:string, label:string, options:array<int,array{name:string, label:string}>}>
     */
    public static function parseMetaproperties(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null) || $item['name'] === '') {
                continue;
            }
            $options = [];
            foreach ((array)($item['options'] ?? []) as $option) {
                if (is_array($option) && is_string($option['name'] ?? null) && $option['name'] !== '') {
                    $options[] = ['name' => $option['name'], 'label' => self::label($option, $option['name'])];
                }
            }
            if ($options === []) {
                continue;
            }
            usort($options, fn($a, $b) => strnatcasecmp($a['label'], $b['label']));
            $result[] = ['name' => $item['name'], 'label' => self::label($item, $item['name']), 'options' => $options];
        }
        usort($result, fn($a, $b) => strnatcasecmp($a['label'], $b['label']));

        return $result;
    }

    /**
     * @param array<mixed> $item
     */
    private static function label(array $item, string $fallback): string
    {
        foreach (['label', 'displayLabel'] as $key) {
            if (is_string($item[$key] ?? null) && trim($item[$key]) !== '') {
                return trim($item[$key]);
            }
        }

        return $fallback;
    }

    /**
     * The IDs of the assets in a collection.
     *
     * @see https://api.bynder.com/reference/get_api-v4-collections-id-media
     * @return string[]
     */
    public function collectionMediaIds(string $collectionId): array
    {
        $items = $this->get('api/v4/collections/' . rawurlencode($collectionId) . '/media/');

        return array_values(array_filter(
            array_map(fn($id) => is_scalar($id) ? (string)$id : (is_array($id) && is_string($id['id'] ?? null) ? $id['id'] : ''), $items),
            fn(string $id) => $id !== '',
        ));
    }

    /**
     * One asset as `/api/v4/media/{id}/` returns it, for diagnostics.
     *
     * @return array<mixed>
     */
    public function rawMedia(string $id): array
    {
        return $this->get('api/v4/media/' . rawurlencode($id) . '/');
    }

    /**
     * What the list endpoint returns for `ids` (what sync and webhooks use), for diagnostics.
     *
     * @param array<string,scalar> $query
     * @return array<mixed>
     */
    public function rawList(array $query): array
    {
        return $this->get('api/v4/media/', $query);
    }

    /**
     * The raw first item, for diagnostics.
     *
     * @param array<string,scalar> $query
     * @return array<string,mixed>|null
     */
    public function rawFirstMedia(array $query = []): ?array
    {
        $items = $this->get('api/v4/media/', [...$query, 'limit' => 1]);
        $first = array_is_list($items) ? ($items[0] ?? null) : null;

        return is_array($first) ? $first : null;
    }

    /**
     * An image's focus point, as fractions; null when it has none. Only the
     * single-asset endpoint returns it (`activeOriginalFocusPoint`).
     *
     * @return array{x:float,y:float}|null
     */
    public function focalPoint(string $id, ?int $width, ?int $height): ?array
    {
        $item = $this->get('api/v4/media/' . rawurlencode($id) . '/');

        return BynderMedia::focalPoint($item, $width, $height);
    }

    /**
     * A short-lived URL to download an asset's original file, public or not.
     */
    public function downloadUrl(string $id): ?string
    {
        $data = $this->get('api/v4/media/' . rawurlencode($id) . '/download/');
        $url = $data['s3_file'] ?? null;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * @param array<string,scalar> $query
     * @return array<mixed>
     */
    private function get(string $path, array $query = []): array
    {
        try {
            $response = $this->client->get($path, ['query' => $query]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Bynder API request failed: ' . $e->getMessage(), 0, $e);
        }

        $data = json_decode((string)$response->getBody(), true);
        if (!is_array($data)) {
            throw new RuntimeException("Bynder returned an unexpected response for $path.");
        }

        return $data;
    }
}
