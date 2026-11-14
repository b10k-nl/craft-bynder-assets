<?php

namespace b10k\bynderassets\jobs;

use b10k\bynderassets\Plugin;
use Craft;
use craft\queue\BaseJob;

/**
 * Brings one Bynder asset up to date in every Bynder volume, after Bynder
 * announced a change to it. Volumes on another portal don't have the asset
 * and are left as they are.
 */
class WebhookJob extends BaseJob
{
    public string $bynderId;

    public function execute($queue): void
    {
        $sync = Plugin::getInstance()->getSync();
        foreach ($sync->getBynderVolumes() as $volume) {
            try {
                $outcome = $sync->syncOne($volume, $this->bynderId);
                Craft::info("Bynder webhook: {$this->bynderId} in “{$volume->name}”: $outcome", __METHOD__);
            } catch (\Throwable $e) {
                Craft::warning("Bynder webhook: {$this->bynderId} in “{$volume->name}”: {$e->getMessage()}", __METHOD__);
            }
        }
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('bynder-assets', 'Updating an asset from Bynder');
    }
}
