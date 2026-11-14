<?php

namespace b10k\bynderassets\tests\Unit;

use b10k\bynderassets\models\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function portals(): array
    {
        return [
            'bare host' => ['acme.bynder.com', 'acme.bynder.com'],
            'with scheme' => ['https://acme.bynder.com', 'acme.bynder.com'],
            'with path' => ['https://Acme.Bynder.com/media/', 'acme.bynder.com'],
            'custom domain' => ['dam.acme.nl', 'dam.acme.nl'],
            'empty' => ['', ''],
            'unset env var' => ['$B10K_TEST_UNSET_PORTAL', ''],
        ];
    }

    /**
     * @dataProvider portals
     */
    public function testPortalDomain(string $input, string $expected): void
    {
        $settings = new Settings();
        $settings->portalUrl = $input;

        $this->assertSame($expected, $settings->getPortalDomain());
    }

    public function testPortalFromEnv(): void
    {
        putenv('B10K_TEST_PORTAL=https://env.bynder.com');
        $settings = new Settings();
        $settings->portalUrl = '$B10K_TEST_PORTAL';

        $this->assertSame('env.bynder.com', $settings->getPortalDomain());
        putenv('B10K_TEST_PORTAL');
    }

    public function testLanguage(): void
    {
        $settings = new Settings();

        $this->assertSame('nl_NL', $settings->getUcvLanguage('nl'));
        $this->assertSame('de_DE', $settings->getUcvLanguage('de-CH'));
        $this->assertSame('en_US', $settings->getUcvLanguage('uk'));

        $settings->language = 'fr_FR';
        $this->assertSame('fr_FR', $settings->getUcvLanguage('nl'));
    }

    public function testScriptUrlDefault(): void
    {
        $settings = new Settings();
        $settings->ucvScriptUrl = '';

        $this->assertSame(Settings::DEFAULT_UCV_SCRIPT, $settings->getUcvScriptUrl());
    }
}
