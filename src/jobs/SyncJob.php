<?php

namespace b10k\bynderassets\jobs;

use b10k\bynderassets\Plugin;
use Craft;
use craft\queue\BaseJob;

/**
 * Syncs one Bynder volume in the background.
 */
class SyncJob extends BaseJob
{
    public int $volumeId;

    public function execute($queue): void
    {
        $volume = Craft::$app->getVolumes()->getVolumeById($this->volumeId);
        if (!$volume) {
            return;
        }

        $page = 0;
        $sync = Plugin::getInstance()->getSync();
        try {
            $result = $sync->syncVolume($volume, function(string $message) use ($queue, &$page): void {
                $page++;
                // Bynder doesn't say how many pages there are; show movement, not a percentage.
                $this->setProgress($queue, min(0.95, $page / ($page + 3)), $message);
            });
        } catch (\Throwable $e) {
            $sync->rememberStatus($volume, false, $e->getMessage());
            throw $e;
        }

        if ($result->errors !== []) {
            Craft::warning("Bynder sync of “{$volume->name}”: " . $result->summary(), __METHOD__);
        }
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('bynder-assets', 'Syncing assets from Bynder');
    }
}
