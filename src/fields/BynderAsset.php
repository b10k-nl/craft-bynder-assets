<?php

namespace b10k\bynderassets\fields;

use b10k\bynderassets\Plugin;
use b10k\bynderassets\web\BynderFieldAsset;
use b10k\dam\fields\DamField;
use b10k\dam\ProviderInterface;
use Craft;
use craft\helpers\UrlHelper;
use craft\web\View;

/**
 * Bynder Asset field: editors pick files in Bynder's Universal Compact View;
 * the field stores references and templates render them through Bynder's CDN.
 */
class BynderAsset extends DamField
{
    public static function displayName(): string
    {
        return Craft::t('bynder-assets', 'Bynder Asset');
    }

    public function getProvider(): ProviderInterface
    {
        return Plugin::getInstance()->getProvider();
    }

    protected function registerPickerAssets(View $view): void
    {
        $view->registerAssetBundle(BynderFieldAsset::class);
    }

    /**
     * @return array<string,mixed>
     */
    protected function pickerConfig(): array
    {
        $settings = Plugin::getInstance()->getSettings();

        return [
            'portal' => $settings->getPortalDomain(),
            'language' => $settings->getUcvLanguage(Craft::$app->getUser()->getIdentity()?->getPreferredLanguage()),
            'scriptUrl' => $settings->getUcvScriptUrl(),
            'hideExternalAccess' => $settings->hideExternalAccess,
            'derivatives' => [
                'url' => $settings->urlDerivative,
                'thumbnail' => $settings->thumbnailDerivative,
            ],
            'loadError' => Craft::t('bynder-assets', 'Couldn’t load the Bynder picker. Check your connection and the UCV script URL in the plugin settings.'),
        ];
    }

    protected function setupWarning(): ?string
    {
        if (Plugin::getInstance()->getSettings()->getPortalDomain() !== '') {
            return null;
        }

        $message = Craft::t('bynder-assets', 'Bynder Assets isn’t connected to a portal yet.');
        if (Craft::$app->getUser()->getIsAdmin()) {
            $message .= ' ' . Craft::t('bynder-assets', 'Add your portal address in {url}.', [
                'url' => UrlHelper::cpUrl('settings/plugins/bynder-assets'),
            ]);
        }

        return $message;
    }
}
