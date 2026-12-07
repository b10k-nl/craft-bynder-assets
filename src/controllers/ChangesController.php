<?php

namespace b10k\bynderassets\controllers;

use b10k\bynderassets\Plugin;
use craft\web\Controller;
use yii\web\Response;

/**
 * What changed from Bynder since a moment, for the control panel to catch up.
 * Asked every 15 seconds by open pages; it reads the cache and nothing else.
 */
class ChangesController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requireCpRequest();

        $now = time();
        $since = (int)$this->request->getBodyParam('since');

        return $this->asJson([
            'now' => $now,
            // The first ask only learns the server's clock.
            'assetIds' => $since > 0 ? Plugin::getInstance()->getChanges()->since($since) : [],
        ]);
    }
}
