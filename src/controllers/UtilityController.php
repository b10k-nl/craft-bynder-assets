<?php

namespace b10k\bynderassets\controllers;

use b10k\bynderassets\jobs\SyncJob;
use b10k\bynderassets\Plugin;
use b10k\bynderassets\utilities\BynderUtility;
use Craft;
use craft\helpers\Queue;
use craft\models\Volume;
use craft\web\Controller;
use Throwable;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * The actions behind Utilities → Bynder.
 */
class UtilityController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePostRequest();
        $this->requirePermission('utility:' . BynderUtility::id());

        return true;
    }

    public function actionCheck(): ?Response
    {
        $volume = $this->volume();

        try {
            $check = Plugin::getInstance()->getSync()->check($volume);
        } catch (Throwable $e) {
            Plugin::getInstance()->getSync()->rememberStatus($volume, false, $e->getMessage());

            return $this->asFailure(Craft::t('bynder-assets', 'Couldn’t reach Bynder: {message}', ['message' => $e->getMessage()]));
        }

        Craft::$app->getSession()->setFlash('bynderAssetsCheck', ['volume' => $volume->name] + $check);

        return $this->asSuccess(Craft::t('bynder-assets', 'Connected to Bynder as {user}.', ['user' => $check['user']]));
    }

    public function actionSync(): ?Response
    {
        $volume = $this->volume();
        Queue::push(new SyncJob(['volumeId' => (int)$volume->id]));

        return $this->asSuccess(
            Craft::t('bynder-assets', 'Sync of “{volume}” queued.', ['volume' => $volume->name]),
            ['queuedAt' => time()],
        );
    }

    /**
     * When the volume last finished syncing, for the Assets index to wait on.
     */
    public function actionSyncStatus(): Response
    {
        $volume = $this->volume();
        $sync = Plugin::getInstance()->getSync();
        $last = $sync->lastResult($volume);
        $status = $sync->connectionStatus($volume);

        return $this->asJson([
            'time' => $last['time'] ?? null,
            'summary' => $last['summary'] ?? null,
            'errors' => $last['errors'] ?? [],
            // A sync that failed outright leaves no result, only a failed status.
            'failedAt' => $status && !$status['ok'] ? ($status['time'] ?? null) : null,
            'failure' => $status['message'] ?? null,
        ]);
    }

    public function actionSyncAll(): ?Response
    {
        $volumes = Plugin::getInstance()->getSync()->getBynderVolumes();
        foreach ($volumes as $volume) {
            Queue::push(new SyncJob(['volumeId' => (int)$volume->id]));
        }

        return $this->asSuccess(Craft::t('bynder-assets', '{count, plural, one{# sync} other{# syncs}} queued.', ['count' => count($volumes)]));
    }

    public function actionReportUsage(): ?Response
    {
        $usage = Plugin::getInstance()->getUsage();
        if (!$usage->isEnabled()) {
            return $this->asFailure(Craft::t('bynder-assets', 'Turn on “Report usage to Bynder” in a Bynder filesystem first.'));
        }

        $count = $usage->queueAll();

        return $this->asSuccess(Craft::t('bynder-assets', 'Usage report queued for {count, plural, one{# page} other{# pages}}.', ['count' => $count]));
    }

    public function actionClearWebhookLog(): ?Response
    {
        Plugin::getInstance()->getWebhooks()->clear();

        return $this->asSuccess(Craft::t('bynder-assets', 'Webhook log cleared.'));
    }

    private function volume(): Volume
    {
        $id = (int)$this->request->getBodyParam('volumeId');
        $uid = (string)$this->request->getBodyParam('volumeUid');
        foreach (Plugin::getInstance()->getSync()->getBynderVolumes() as $volume) {
            if (($id && (int)$volume->id === $id) || ($uid !== '' && $volume->uid === $uid)) {
                return $volume;
            }
        }

        throw new BadRequestHttpException('Not a Bynder volume.');
    }
}
