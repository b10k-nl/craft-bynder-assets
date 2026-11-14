<?php

namespace b10k\bynderassets\jobs;

use b10k\bynderassets\Plugin;
use Craft;
use craft\queue\BaseJob;

/**
 * Reports to Bynder which of its assets one page uses.
 */
class UsageJob extends BaseJob
{
    public int $elementId;

    public function execute($queue): void
    {
        Plugin::getInstance()->getUsage()->sync($this->elementId);
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('bynder-assets', 'Reporting asset usage to Bynder');
    }
}
