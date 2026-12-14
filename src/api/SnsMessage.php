<?php

namespace b10k\bynderassets\api;

use RuntimeException;

/**
 * A message from Amazon SNS, which is what Bynder sends webhooks through.
 *
 * Every message is signed by AWS; {@see verify()} checks the signature
 * against AWS's certificate before anything acts on the message.
 *
 * @see https://docs.aws.amazon.com/sns/latest/dg/sns-verify-signature-of-message.html
 */
final class SnsMessage
{
    public const TYPE_NOTIFICATION = 'Notification';
    public const TYPE_SUBSCRIPTION_CONFIRMATION = 'SubscriptionConfirmation';
    public const TYPE_UNSUBSCRIBE_CONFIRMATION = 'UnsubscribeConfirmation';

    /** Fields signed, in order, per message type. */
    private const SIGNED_FIELDS = [
        self::TYPE_NOTIFICATION => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
        self::TYPE_SUBSCRIPTION_CONFIRMATION => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
        self::TYPE_UNSUBSCRIBE_CONFIRMATION => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
    ];

    /** AWS's own hosts — the only places certificates and confirmations may come from. */
    private const AWS_HOST = '/^sns\.[a-z0-9\-]+\.amazonaws\.com(\.cn)?$/';

    /**
     * @param array<string,mixed> $data
     */
    private function __construct(public readonly array $data)
    {
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !isset(self::SIGNED_FIELDS[$data['Type'] ?? ''])) {
            throw new RuntimeException('Not an Amazon SNS message.');
        }

        return new self($data);
    }

    public function type(): string
    {
        return (string)$this->data['Type'];
    }

    /**
     * The SNS topic the message came from — Bynder's, for real webhooks.
     */
    public function topicArn(): ?string
    {
        $arn = $this->data['TopicArn'] ?? null;

        return is_string($arn) && $arn !== '' ? $arn : null;
    }

    /**
     * The AWS account that owns the topic: `arn:aws:sns:region:ACCOUNT:topic`.
     */
    public function awsAccount(): ?string
    {
        $parts = explode(':', (string)$this->topicArn());

        return count($parts) >= 6 && preg_match('/^\d{12}$/', $parts[4]) ? $parts[4] : null;
    }

    public function topicName(): ?string
    {
        $parts = explode(':', (string)$this->topicArn());

        return count($parts) >= 6 ? $parts[5] : null;
    }

    /**
     * What AWS signed: “key\nvalue\n” for each signed field that is present.
     */
    public function stringToSign(): string
    {
        $string = '';
        foreach (self::SIGNED_FIELDS[$this->type()] as $key) {
            if (isset($this->data[$key])) {
                $string .= $key . "\n" . $this->data[$key] . "\n";
            }
        }

        return $string;
    }

    /**
     * @param callable(string):string $fetchCertificate Returns the PEM at a URL.
     * @throws RuntimeException when the message isn't from AWS.
     */
    public function verify(callable $fetchCertificate): void
    {
        $certUrl = (string)($this->data['SigningCertURL'] ?? '');
        if (!self::isAwsUrl($certUrl) || !str_ends_with((string)parse_url($certUrl, PHP_URL_PATH), '.pem')) {
            throw new RuntimeException('The signing certificate isn’t from Amazon SNS.');
        }

        $algorithm = match ((string)($this->data['SignatureVersion'] ?? '')) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => throw new RuntimeException('Unknown SNS signature version.'),
        };

        $signature = base64_decode((string)($this->data['Signature'] ?? ''), true);
        $key = openssl_pkey_get_public($fetchCertificate($certUrl));
        if ($signature === false || $key === false || openssl_verify($this->stringToSign(), $signature, $key, $algorithm) !== 1) {
            throw new RuntimeException('The SNS signature doesn’t match.');
        }
    }

    /**
     * Where to confirm the subscription (only AWS hosts).
     */
    public function subscribeUrl(): ?string
    {
        $url = (string)($this->data['SubscribeURL'] ?? '');

        return self::isAwsUrl($url) ? $url : null;
    }

    /**
     * The Bynder asset IDs a notification is about.
     *
     * @return string[]
     */
    public function mediaIds(): array
    {
        $message = json_decode((string)($this->data['Message'] ?? ''), true);
        if (!is_array($message)) {
            return [];
        }

        $ids = [
            $message['media_id'] ?? null,
            $message['mediaId'] ?? null,
            $message['asset_id'] ?? null,
            // dat.focal_point.changed names the asset rather than the media.
            $message['assetId'] ?? null,
            is_array($message['media'] ?? null) ? ($message['media']['id'] ?? null) : null,
            is_array($message['asset'] ?? null) ? ($message['asset']['id'] ?? null) : null,
        ];

        return array_values(array_unique(array_filter(
            array_map(fn($id) => is_string($id) ? trim($id) : '', $ids),
            fn(string $id) => $id !== '' && preg_match('/^[A-Za-z0-9\-]+$/', $id) === 1,
        )));
    }

    /**
     * When Bynder says the asset was modified, from the copy of the asset
     * it sends along — so a job can tell when the API has caught up.
     */
    public function modifiedAt(): ?int
    {
        $message = json_decode((string)($this->data['Message'] ?? ''), true);
        $date = is_array($message) && is_array($message['media'] ?? null) ? ($message['media']['dateModified'] ?? null) : null;
        $time = is_string($date) ? strtotime($date) : false;

        return $time !== false ? $time : null;
    }

    public static function isAwsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https' && preg_match(self::AWS_HOST, strtolower($parts['host'] ?? '')) === 1;
    }
}
