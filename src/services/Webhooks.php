<?php

namespace b10k\bynderassets\services;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use yii\base\Component;

/**
 * The webhook endpoint's address, and a short log of what arrived there —
 * so you can see what Bynder actually sends.
 */
class Webhooks extends Component
{
    private const LOG_KEY = 'bynder-assets:webhook-log';
    private const LOG_SIZE = 20;
    private const BODY_LIMIT = 20000;

    /** Overrides the address Bynder calls, e.g. a `ddev share` tunnel. */
    public const BASE_URL_ENV = 'BYNDER_WEBHOOK_BASE_URL';

    /** Hosts the internet can't reach. */
    private const LOCAL_HOST = '/(^localhost$|^127\.|\.ddev\.site$|\.lndo\.site$|\.test$|\.local$|\.localhost$)/';

    /**
     * The address to paste into Bynder: one per site, no parameters.
     * Built on `BYNDER_WEBHOOK_BASE_URL` when set, else the site URL.
     */
    public function url(): string
    {
        $path = Craft::$app->getConfig()->getGeneral()->actionTrigger . '/bynder-assets/webhook';
        $base = $this->baseUrl();

        return $base !== null ? "$base/$path" : UrlHelper::siteUrl($path);
    }

    public function baseUrl(): ?string
    {
        $base = trim((string)App::env(self::BASE_URL_ENV));

        return $base !== '' ? rtrim($base, '/') : null;
    }

    /**
     * Whether Bynder can't reach the URL: a local development host.
     */
    public function isLocal(): bool
    {
        return self::isLocalUrl($this->url());
    }

    public static function isLocalUrl(string $url): bool
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));

        return $host === '' || preg_match(self::LOCAL_HOST, $host) === 1;
    }

    /**
     * Remembers one incoming request.
     *
     * @param array<string,string> $headers
     * @param array<string,mixed> $outcome
     */
    public function log(array $headers, string $body, array $outcome): void
    {
        $entries = $this->recent();
        array_unshift($entries, [
            'time' => time(),
            'headers' => $headers,
            'body' => mb_strlen($body) > self::BODY_LIMIT ? mb_substr($body, 0, self::BODY_LIMIT) . '…' : $body,
        ] + $outcome);

        Craft::$app->getCache()->set(self::LOG_KEY, array_slice($entries, 0, self::LOG_SIZE), 0);
    }

    /**
     * @return array<int,array<string,mixed>> Newest first.
     */
    public function recent(): array
    {
        $entries = Craft::$app->getCache()->get(self::LOG_KEY);

        return is_array($entries) ? $entries : [];
    }

    public function clear(): void
    {
        Craft::$app->getCache()->delete(self::LOG_KEY);
    }
}
