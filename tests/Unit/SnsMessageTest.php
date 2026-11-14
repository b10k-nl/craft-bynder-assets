<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\api\SnsMessage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SnsMessageTest extends TestCase
{
    private const CERT_URL = 'https://sns.eu-west-1.amazonaws.com/SimpleNotificationService-abc.pem';

    /** @var array{0:\OpenSSLAsymmetricKey,1:string} */
    private static array $keys;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $pem);
        self::$keys = [$key, $pem];
    }

    /**
     * @param array<string,mixed> $data
     */
    private function signed(array $data, string $version = '2'): string
    {
        $data += [
            'MessageId' => 'm-1',
            'TopicArn' => 'arn:aws:sns:eu-west-1:123:bynder',
            'Timestamp' => '2026-11-14T10:00:00.000Z',
            'SignatureVersion' => $version,
            'SigningCertURL' => self::CERT_URL,
        ];
        $string = SnsMessage::fromJson(json_encode($data))->stringToSign();
        openssl_sign($string, $signature, self::$keys[0], $version === '1' ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256);
        $data['Signature'] = base64_encode($signature);

        return json_encode($data);
    }

    private function fetch(): callable
    {
        return function(string $url): string {
            $this->assertSame(self::CERT_URL, $url);
            return self::$keys[1];
        };
    }

    private function notification(array $message): array
    {
        return ['Type' => 'Notification', 'Message' => json_encode($message)];
    }

    public function testValidNotification(): void
    {
        $message = SnsMessage::fromJson($this->signed($this->notification([
            'media_id' => '856F5C29-A9DB-421B-A132CC2E581B48F9',
            'media' => ['id' => '856F5C29-A9DB-421B-A132CC2E581B48F9', 'name' => 'Bottle'],
        ])));
        $message->verify($this->fetch());

        $this->assertSame(SnsMessage::TYPE_NOTIFICATION, $message->type());
        $this->assertSame('arn:aws:sns:eu-west-1:123:bynder', $message->topicArn());
        $this->assertSame(['856F5C29-A9DB-421B-A132CC2E581B48F9'], $message->mediaIds());
    }

    public function testSignatureVersion1(): void
    {
        SnsMessage::fromJson($this->signed($this->notification(['media_id' => 'A1']), '1'))->verify($this->fetch());
        $this->addToAssertionCount(1);
    }

    public function testDatEvent(): void
    {
        $message = SnsMessage::fromJson($this->signed($this->notification(['asset_id' => 'A2', 'prefix' => 'DAT'])));

        $this->assertSame(['A2'], $message->mediaIds());
    }

    public function testTamperedMessageIsRejected(): void
    {
        $data = json_decode($this->signed($this->notification(['media_id' => 'A1'])), true);
        $data['Message'] = json_encode(['media_id' => 'A2']);

        $this->expectException(RuntimeException::class);
        SnsMessage::fromJson(json_encode($data))->verify($this->fetch());
    }

    public function testCertificateMustComeFromAws(): void
    {
        $data = json_decode($this->signed($this->notification(['media_id' => 'A1'])), true);
        $data['SigningCertURL'] = 'https://sns.eu-west-1.amazonaws.com.evil.example/cert.pem';

        $this->expectException(RuntimeException::class);
        SnsMessage::fromJson(json_encode($data))->verify(fn() => self::$keys[1]);
    }

    public function testSubscriptionConfirmation(): void
    {
        $message = SnsMessage::fromJson($this->signed([
            'Type' => 'SubscriptionConfirmation',
            'Message' => 'You have chosen to subscribe…',
            'Token' => 't-1',
            'SubscribeURL' => 'https://sns.eu-west-1.amazonaws.com/?Action=ConfirmSubscription&Token=t-1',
        ]));
        $message->verify($this->fetch());

        $this->assertSame('https://sns.eu-west-1.amazonaws.com/?Action=ConfirmSubscription&Token=t-1', $message->subscribeUrl());
    }

    public function testSubscribeUrlMustBeAws(): void
    {
        $message = SnsMessage::fromJson(json_encode([
            'Type' => 'SubscriptionConfirmation',
            'SubscribeURL' => 'https://attacker.example/?Action=ConfirmSubscription',
        ]));

        $this->assertNull($message->subscribeUrl());
    }

    public function testNotSns(): void
    {
        $this->expectException(RuntimeException::class);
        SnsMessage::fromJson('{"hello":"world"}');
    }

    public function testOddIdsAreIgnored(): void
    {
        $message = SnsMessage::fromJson(json_encode($this->notification(['media_id' => '../../etc', 'mediaId' => ['x']])));

        $this->assertSame([], $message->mediaIds());
    }

    public function testModifiedAt(): void
    {
        $message = SnsMessage::fromJson(json_encode($this->notification([
            'media_id' => 'A1',
            'media' => ['id' => 'A1', 'dateModified' => '2026-11-14T10:41:14Z'],
        ])));

        $this->assertSame(strtotime('2026-11-14T10:41:14Z'), $message->modifiedAt());
        $this->assertNull(SnsMessage::fromJson(json_encode($this->notification(['media_id' => 'A1'])))->modifiedAt());
    }
}
