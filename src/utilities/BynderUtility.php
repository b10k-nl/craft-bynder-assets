<?php

namespace b10k\bynderassets\utilities;

use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\Plugin;
use Craft;
use craft\base\Utility;
use craft\helpers\UrlHelper;
use craft\models\Volume;

/**
 * Utilities → Bynder: connection status and “Sync now” for each Bynder volume,
 * for sites where nobody can run console commands.
 */
class BynderUtility extends Utility
{
    public static function displayName(): string
    {
        return 'Bynder';
    }

    public static function id(): string
    {
        return 'bynder-assets';
    }

    public static function icon(): ?string
    {
        return 'arrows-rotate';
    }

    public static function contentHtml(): string
    {
        $plugin = Plugin::getInstance();
        $session = Craft::$app->getSession();

        $volumes = array_map(function(Volume $volume) use ($plugin) {
            /** @var BynderFs $fs */
            $fs = $volume->getFs();

            return [
                'volume' => $volume,
                'fsUrl' => UrlHelper::cpUrl('settings/filesystems/' . $fs->handle),
                'portal' => $fs->getPortalDomain(),
                'missingEnv' => $fs->missingEnvVars(),
                'filters' => $fs->getMediaQuery(),
                'count' => $plugin->getRecords()->countForVolume((int)$volume->id),
                'last' => $plugin->getSync()->lastResult($volume),
                'status' => $plugin->getSync()->connectionStatus($volume),
            ];
        }, $plugin->getSync()->getBynderVolumes());

        return Craft::$app->getView()->renderTemplate('bynder-assets/_utility', [
            'volumes' => $volumes,
            'usageEnabled' => $plugin->getUsage()->isEnabled(),
            'webhookUrl' => $plugin->getWebhooks()->url(),
            'webhooks' => $plugin->getWebhooks(),
            'trustedTopics' => $plugin->getWebhooks()->trustedTopics(),
            'webhookLog' => $plugin->getWebhooks()->recent(),
            'check' => $session->getFlash('bynderAssetsCheck', null, true),
            'inspect' => $session->getFlash('bynderAssetsInspect', null, true),
        ]);
    }
}
