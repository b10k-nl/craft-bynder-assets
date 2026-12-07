<?php

namespace b10k\bynderassets\services;

use Craft;
use yii\base\Component;

/**
 * Remembers which assets changed from Bynder, and when, so an open control
 * panel can catch up: the Assets index refreshes, an open asset says it
 * changed. The control panel asks every 15 seconds, the way Craft's element
 * editor asks for recent activity.
 */
class Changes extends Component
{
    private const KEY = 'bynder-assets:changes';

    /** Changes older than this are forgotten; a page asks far more often. */
    private const KEEP = 3600;

    /** At most this many remembered changes. */
    private const LIMIT = 500;

    public function note(int $assetId): void
    {
        $now = time();
        $changes = array_filter(
            $this->all(),
            fn(int $time) => $time > $now - self::KEEP,
        );
        $changes[$assetId] = $now;
        arsort($changes);

        Craft::$app->getCache()->set(self::KEY, array_slice($changes, 0, self::LIMIT, true), self::KEEP);
    }

    /**
     * Assets changed after a moment.
     *
     * @return int[]
     */
    public function since(int $time): array
    {
        return array_keys(array_filter($this->all(), fn(int $changed) => $changed > $time));
    }

    /**
     * @return array<int,int> Asset ID → when it changed.
     */
    private function all(): array
    {
        $changes = Craft::$app->getCache()->get(self::KEY);

        return is_array($changes) ? $changes : [];
    }
}
