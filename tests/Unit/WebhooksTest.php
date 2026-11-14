<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\api\BynderApi;
use b10k\bynderassets\api\SnsMessage;
use b10k\bynderassets\services\Webhooks;
use PHPUnit\Framework\TestCase;

final class WebhooksTest extends TestCase
{
    public function testLocalHosts(): void
    {
        foreach ([
            'https://test-cycling-studio.ddev.site/actions/bynder-assets/webhook',
            'http://localhost:8080/actions/bynder-assets/webhook',
            'http://127.0.0.1/actions/x',
            'https://velo.test/actions/x',
            'https://velo.lndo.site/actions/x',
            '/actions/x',
        ] as $url) {
            $this->assertTrue(Webhooks::isLocalUrl($url), $url);
        }

        foreach ([
            'https://grape-cascade-mandatory.ngrok-free.dev/actions/bynder-assets/webhook',
            'https://www.velostudio.nl/actions/bynder-assets/webhook',
            'https://ddev.site.example.com/actions/x',
        ] as $url) {
            $this->assertFalse(Webhooks::isLocalUrl($url), $url);
        }
    }

    private const TOPIC = 'arn:aws:sns:us-east-1:831475248912:addfab2e-9d3a-4c20-a5ae-5a4e2c53b965-craft-velo-test--a92bcf97-65c8-4d58-b49c-72803a13546b';

    private function message(string $topic): SnsMessage
    {
        return SnsMessage::fromJson(json_encode(['Type' => 'Notification', 'TopicArn' => $topic, 'Message' => '{}']));
    }

    public function testTopicParts(): void
    {
        $message = $this->message(self::TOPIC);

        $this->assertSame('831475248912', $message->awsAccount());
        $this->assertStringStartsWith('addfab2e-9d3a-4c20-a5ae-5a4e2c53b965-craft-velo-test', (string)$message->topicName());
        $this->assertNull($this->message('nonsense')->awsAccount());
    }

    public function testThisPortal(): void
    {
        $result = Webhooks::assessTopic($this->message(self::TOPIC), ['ADDFAB2E-9D3A-4C20-A5AE-5A4E2C53B965']);

        $this->assertTrue($result['trusted']);
    }

    public function testAnotherPortal(): void
    {
        $result = Webhooks::assessTopic($this->message(self::TOPIC), ['11111111-2222-3333-4444-555555555555']);

        $this->assertFalse($result['trusted']);
        $this->assertSame('Another Bynder portal', $result['reason']);
    }

    public function testPortalUnknown(): void
    {
        $this->assertTrue(Webhooks::assessTopic($this->message(self::TOPIC), [])['trusted']);
    }

    public function testOtherAwsAccount(): void
    {
        $result = Webhooks::assessTopic($this->message('arn:aws:sns:us-east-1:123456789012:addfab2e-9d3a-4c20-a5ae-5a4e2c53b965-evil'), ['addfab2e-9d3a-4c20-a5ae-5a4e2c53b965']);

        $this->assertFalse($result['trusted']);
        $this->assertStringStartsWith('Unknown sender', $result['reason']);
    }

    public function testAccountId(): void
    {
        $this->assertSame('addfab2e-9d3a-4c20-a5ae-5a4e2c53b965', BynderApi::accountIdOf(['id' => 'ADDFAB2E-9D3A-4C20-A5AE-5A4E2C53B965', 'name' => 'b10k']));
        $this->assertNull(BynderApi::accountIdOf(['name' => 'b10k']));
        $this->assertNull(BynderApi::accountIdOf(['id' => 42]));
    }
}
