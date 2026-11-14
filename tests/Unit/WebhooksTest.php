<?php

namespace b10k\bynderassets\tests\Unit;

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
}
