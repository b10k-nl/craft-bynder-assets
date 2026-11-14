<?php

namespace b10k\bynderassets\services;

use b10k\bynderassets\api\SnsMessage;
use b10k\bynderassets\fs\BynderFs;
use Craft;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use yii\base\Component;

/**
 * The webhook endpoint: its address, which senders it trusts, and a short
 * log of what arrived — so you can see what Bynder actually sends.
 *
 * Bynder documents no way to verify its webhooks, so trust is built from
 * what every message carries:
 *
 * 1. The AWS signature (checked by {@see SnsMessage::verify()}): the message
 *    came through Amazon SNS.
 * 2. The AWS account that owns the topic: Bynder's own.
 * 3. The topic name, which starts with the Bynder account ID: this site's
 *    portal, not someone else's.
 *
 * A topic that passes all three is trusted by itself. Anything else waits
 * for an admin to trust it in Utilities → Bynder.
 */
class Webhooks extends Component
{
    public const TOPICS_TABLE = '{{%bynderassets_webhook_topics}}';

    /** Overrides the address Bynder calls, e.g. a `ddev share` tunnel. */
    public const BASE_URL_ENV = 'BYNDER_WEBHOOK_BASE_URL';

    /** AWS accounts Bynder sends webhooks from, as seen in their topic ARNs. */
    public const BYNDER_AWS_ACCOUNTS = ['831475248912'];

    private const LOG_KEY = 'bynder-assets:webhook-log';
    private const LOG_SIZE = 20;
    private const BODY_LIMIT = 20000;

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

    // Trust
    // -------------------------------------------------------------------------

    /**
     * Why a verified message's topic is or isn't trusted.
     *
     * @return array{trusted:bool, reason:string}
     */
    public function assess(SnsMessage $message): array
    {
        $topic = (string)$message->topicArn();
        if ($topic !== '' && $this->isTrustedTopic($topic)) {
            return ['trusted' => true, 'reason' => 'Trusted topic'];
        }

        return self::assessTopic($message, $this->knownAccountIds());
    }

    /**
     * @param string[] $accountIds Bynder account IDs of this site's portals.
     * @return array{trusted:bool, reason:string}
     */
    public static function assessTopic(SnsMessage $message, array $accountIds): array
    {
        if (!in_array($message->awsAccount(), self::BYNDER_AWS_ACCOUNTS, true)) {
            return ['trusted' => false, 'reason' => 'Unknown sender: AWS account ' . ($message->awsAccount() ?? '?')];
        }

        if ($accountIds === []) {
            // Without the portal's account ID, Bynder's AWS account is all there is to go on.
            return ['trusted' => true, 'reason' => 'Bynder (portal not checked)'];
        }

        $name = strtolower((string)$message->topicName());
        foreach ($accountIds as $id) {
            if (str_starts_with($name, strtolower($id))) {
                return ['trusted' => true, 'reason' => 'Bynder, this portal'];
            }
        }

        return ['trusted' => false, 'reason' => 'Another Bynder portal'];
    }

    public function isTrustedTopic(string $topicArn): bool
    {
        return (new Query())->from(self::TOPICS_TABLE)->where(['topicArn' => $topicArn])->exists();
    }

    public function trustTopic(string $topicArn, string $how): void
    {
        if ($topicArn === '' || $this->isTrustedTopic($topicArn)) {
            return;
        }

        Db::insert(self::TOPICS_TABLE, [
            'topicArn' => $topicArn,
            'trustedBy' => $how,
        ]);
    }

    /**
     * @return array<int,array{topicArn:string, trustedBy:string, dateCreated:string}>
     */
    public function trustedTopics(): array
    {
        /** @var array<int,array{topicArn:string, trustedBy:string, dateCreated:string}> */
        return (new Query())
            ->select(['topicArn', 'trustedBy', 'dateCreated'])
            ->from(self::TOPICS_TABLE)
            ->orderBy(['dateCreated' => SORT_DESC])
            ->all();
    }

    public function forgetTopic(string $topicArn): void
    {
        Db::delete(self::TOPICS_TABLE, ['topicArn' => $topicArn]);
    }

    public function rememberAccountId(BynderFs $fs, ?string $accountId): void
    {
        if ($accountId !== null) {
            Craft::$app->getCache()->set('bynder-assets:account:' . $fs->handle, $accountId, 0);
        }
    }

    /**
     * Bynder account IDs of the portals this site's filesystems connect to,
     * as learned on the last sync or connection check.
     *
     * @return string[]
     */
    public function knownAccountIds(): array
    {
        $ids = [];
        foreach (Craft::$app->getFs()->getAllFilesystems() as $fs) {
            if ($fs instanceof BynderFs) {
                $id = Craft::$app->getCache()->get('bynder-assets:account:' . $fs->handle);
                if (is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    // Log
    // -------------------------------------------------------------------------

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
            'id' => StringHelper::randomString(12),
            'time' => time(),
            'headers' => $headers,
            'body' => mb_strlen($body) > self::BODY_LIMIT ? mb_substr($body, 0, self::BODY_LIMIT) . '…' : $body,
        ] + $outcome);

        $this->save($entries);
    }

    /**
     * @param array<string,mixed> $changes
     */
    public function updateEntry(string $id, array $changes): void
    {
        $entries = $this->recent();
        foreach ($entries as $i => $entry) {
            if (($entry['id'] ?? null) === $id) {
                $entries[$i] = $changes + $entry;
            }
        }
        $this->save($entries);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function entry(string $id): ?array
    {
        foreach ($this->recent() as $entry) {
            if (($entry['id'] ?? null) === $id) {
                return $entry;
            }
        }

        return null;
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

    /**
     * @param array<int,array<string,mixed>> $entries
     */
    private function save(array $entries): void
    {
        Craft::$app->getCache()->set(self::LOG_KEY, array_slice($entries, 0, self::LOG_SIZE), 0);
    }
}
