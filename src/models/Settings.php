<?php

namespace b10k\bynderassets\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Plugin settings. String settings accept environment variables
 * (`$BYNDER_PORTAL_URL`), so each environment can point at its own portal.
 */
class Settings extends Model
{
    /** The Universal Compact View script on Bynder's CDN (latest v6). */
    public const DEFAULT_UCV_SCRIPT = 'https://ucv.bynder.com/5.0.5/modules/compactview/bynder-compactview-6-latest.js';

    /** UCV interface languages; anything else falls back to English. */
    public const UCV_LANGUAGES = ['en_US', 'nl_NL', 'de_DE', 'fr_FR', 'es_ES'];

    /**
     * @var string The Bynder portal, e.g. `acme.bynder.com` or `$BYNDER_PORTAL_URL`.
     */
    public string $portalUrl = '';

    /**
     * @var string UCV language (en_US, nl_NL, de_DE, fr_FR, es_ES); empty
     * follows the editor's control-panel language.
     */
    public string $language = '';

    /**
     * @var bool Hide external DAM assets and collections in the picker.
     */
    public bool $hideExternalAccess = false;

    /**
     * @var string Derivative whose URL accepts Dynamic Asset Transformation
     * parameters. Bynder exposes it as `transformBaseUrl` once DAT is enabled.
     */
    public string $transformDerivative = 'transformBaseUrl';

    /**
     * @var string Derivative used as the asset's plain URL.
     */
    public string $urlDerivative = 'webImage';

    /**
     * @var string Derivative used for control-panel thumbnails.
     */
    public string $thumbnailDerivative = 'thumbnail';

    /**
     * @var string The UCV script URL. Change only to pin a specific version.
     */
    public string $ucvScriptUrl = self::DEFAULT_UCV_SCRIPT;

    /**
     * The portal's host name, as UCV expects it (`acme.bynder.com`).
     */
    public function getPortalDomain(): string
    {
        $value = trim((string)App::parseEnv($this->portalUrl));
        if ($value === '' || str_starts_with($value, '$')) {
            return '';
        }

        $host = parse_url(str_contains($value, '://') ? $value : 'https://' . $value, PHP_URL_HOST);

        return is_string($host) ? strtolower($host) : '';
    }

    /**
     * The UCV language: the configured one, or the editor's CP language when
     * UCV supports it.
     */
    public function getUcvLanguage(?string $craftLanguage = null): string
    {
        $configured = trim((string)App::parseEnv($this->language));
        if (in_array($configured, self::UCV_LANGUAGES, true)) {
            return $configured;
        }

        $craftLanguage ??= Craft::$app->language;
        $prefix = strtolower(substr((string)$craftLanguage, 0, 2));

        foreach (self::UCV_LANGUAGES as $language) {
            if (str_starts_with(strtolower($language), $prefix . '_')) {
                return $language;
            }
        }

        return 'en_US';
    }

    public function getUcvScriptUrl(): string
    {
        $url = trim((string)App::parseEnv($this->ucvScriptUrl));

        return $url !== '' ? $url : self::DEFAULT_UCV_SCRIPT;
    }

    /**
     * @return array<int,mixed>
     */
    protected function defineRules(): array
    {
        return [
            [['portalUrl'], 'required'],
            [['portalUrl', 'language', 'transformDerivative', 'urlDerivative', 'thumbnailDerivative', 'ucvScriptUrl'], 'string'],
            [['transformDerivative', 'urlDerivative', 'thumbnailDerivative'], 'match', 'pattern' => '/^[A-Za-z0-9_\-]+$/'],
            [['language'], 'in', 'range' => ['', ...self::UCV_LANGUAGES]],
            [['hideExternalAccess'], 'boolean'],
            [['portalUrl'], function(string $attribute): void {
                if ($this->getPortalDomain() === '' && !str_starts_with(trim($this->portalUrl), '$')) {
                    $this->addError($attribute, Craft::t('bynder-assets', 'Enter the portal’s address, e.g. acme.bynder.com.'));
                }
            }],
        ];
    }
}
