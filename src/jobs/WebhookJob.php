<?php

namespace b10k\bynderassets\jobs;

use b10k\bynderassets\Plugin;
use Craft;
use craft\helpers\Queue;
use craft\queue\BaseJob;

/**
 * Brings one Bynder asset up to date in every Bynder volume, after Bynder
 * announced a change to it. Volumes on another portal don't have the asset
 * and are left as they are.
 *
 * Bynder's API can lag a few seconds behind its webhooks. When it still
 * serves the asset as it was before the change, the job tries again a
 * little later.
 */
class WebhookJob extends BaseJob
{
    public const RETRIES = 6;
    public const RETRY_DELAY = 10;

    public string $bynderId;

    /** When Bynder says the asset changed (from the webhook), if it said. */
    public ?int $modifiedAt = null;

    public int $attempt = 0;

    public function execute($queue): void
    {
        $sync = Plugin::getInstance()->getSync();
        $stale = false;

        foreach ($sync->getBynderVolumes() as $volume) {
            try {
                $outcome = $sync->syncOne($volume, $this->bynderId, $this->modifiedAt);
                $stale = $stale || $outcome === 'stale';
                Craft::info("Bynder webhook: {$this->bynderId} in “{$volume->name}”: $outcome", __METHOD__);
            } catch (\Throwable $e) {
                Craft::warning("Bynder webhook: {$this->bynderId} in “{$volume->name}”: {$e->getMessage()}", __METHOD__);
            }
        }

        if ($stale) {
            if ($this->attempt < self::RETRIES) {
                Queue::push(new self([
                    'bynderId' => $this->bynderId,
                    'modifiedAt' => $this->modifiedAt,
                    'attempt' => $this->attempt + 1,
                ]), null, self::RETRY_DELAY);
            } else {
                // Asked often enough: take what Bynder serves now.
                Queue::push(new self(['bynderId' => $this->bynderId]));
            }
        }
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('bynder-assets', 'Updating an asset from Bynder');
    }
}
