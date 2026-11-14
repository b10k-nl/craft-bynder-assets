<?php

namespace b10k\bynderassets\console\controllers;

use b10k\bynderassets\fs\BynderFs;
use b10k\bynderassets\Plugin;
use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\Json;
use craft\models\Volume;
use Throwable;
use yii\console\ExitCode;

/**
 * Syncs Bynder volumes with their Bynder portal.
 *
 *     php craft bynder-assets/sync              # every Bynder volume
 *     php craft bynder-assets/sync bynder       # one volume, by handle
 *     php craft bynder-assets/sync/check        # test the connection and show one asset
 */
class SyncController extends Controller
{
    public $defaultAction = 'index';

    public function actionIndex(?string $volume = null): int
    {
        $volumes = $this->volumes($volume);
        if ($volumes === null) {
            return ExitCode::USAGE;
        }

        $exit = ExitCode::OK;
        foreach ($volumes as $v) {
            $this->stdout("Syncing “{$v->name}”…\n", Console::FG_CYAN);
            try {
                $result = Plugin::getInstance()->getSync()->syncVolume($v, function(string $m): void {
                    $this->stdout("  $m\n");
                });
            } catch (Throwable $e) {
                $this->stderr("  {$e->getMessage()}\n", Console::FG_RED);
                $exit = ExitCode::UNSPECIFIED_ERROR;
                continue;
            }

            $this->stdout('  ' . $result->summary() . "\n", $result->errors ? Console::FG_YELLOW : Console::FG_GREEN);
            foreach ($result->errors as $error) {
                $this->stderr("  - $error\n", Console::FG_YELLOW);
            }
        }

        return $exit;
    }

    /**
     * Tests the connection and prints what Bynder returns for one asset
     * (the token is never printed).
     */
    public function actionCheck(?string $volume = null): int
    {
        $volumes = $this->volumes($volume);
        if ($volumes === null) {
            return ExitCode::USAGE;
        }

        foreach ($volumes as $v) {
            /** @var BynderFs $fs */
            $fs = $v->getFs();
            $this->stdout("“{$v->name}” → {$fs->getPortalDomain()}\n", Console::FG_CYAN);
            $this->stdout('  Filters: ' . Json::encode($fs->getMediaQuery()) . "\n");

            try {
                $check = Plugin::getInstance()->getSync()->check($v);
                $this->stdout('  Connected as: ' . $check['user'] . "\n", Console::FG_GREEN);
                $this->stdout("  First asset, as Bynder returns it:\n");
                $this->stdout(Json::encode($check['sample'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            } catch (Throwable $e) {
                $this->stderr("  {$e->getMessage()}\n", Console::FG_RED);
                return ExitCode::UNSPECIFIED_ERROR;
            }
        }

        return ExitCode::OK;
    }

    /**
     * @return Volume[]|null
     */
    private function volumes(?string $handle): ?array
    {
        $all = Plugin::getInstance()->getSync()->getBynderVolumes();

        if ($handle !== null) {
            $all = array_values(array_filter($all, fn(Volume $v) => $v->handle === $handle));
        }

        if ($all === []) {
            $this->stderr(($handle ? "No Bynder volume “{$handle}”." : 'No volumes use a Bynder filesystem yet.') . "\n", Console::FG_RED);
            $this->stderr("Create a filesystem of type Bynder in Settings → Filesystems, then a volume that uses it.\n");
            return null;
        }

        return $all;
    }
}
