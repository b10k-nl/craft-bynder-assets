<?php

namespace b10k\bynderassets\services;

use Craft;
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

    /**
     * The address to paste into Bynder: one per site, no parameters.
     */
    public function url(): string
    {
        return UrlHelper::siteUrl(Craft::$app->getConfig()->getGeneral()->actionTrigger . '/bynder-assets/webhook');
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
