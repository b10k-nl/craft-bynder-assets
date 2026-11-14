<?php

namespace b10k\bynderassets\controllers;

use b10k\bynderassets\api\SnsMessage;
use b10k\bynderassets\jobs\WebhookJob;
use b10k\bynderassets\Plugin;
use Craft;
use craft\helpers\Queue;
use craft\web\Controller;
use Throwable;
use yii\web\Response;

/**
 * Receives Bynder webhooks (Amazon SNS messages).
 *
 * Nothing is taken from the message but asset IDs: each one queues a job
 * that re-reads the asset from the Bynder API with this site's own
 * credentials. So a message can only ever make Craft match Bynder; the
 * SNS signature check keeps out messages that don't come from AWS.
 */
class WebhookController extends Controller
{
    protected array|bool|int $allowAnonymous = ['index'];
    public $enableCsrfValidation = false;

    /** Bynder advises waiting a few seconds before reading an asset it just announced. */
    private const DELAY = 5;

    public function actionIndex(): Response
    {
        $this->requirePostRequest();

        $body = $this->request->getRawBody();
        $headers = [];
        foreach ($this->request->getHeaders() as $name => $values) {
            if (str_starts_with($name, 'x-amz-') || in_array($name, ['content-type', 'user-agent'], true)) {
                $headers[$name] = implode(', ', (array)$values);
            }
        }
        $outcome = ['ip' => $this->request->getUserIP()];

        try {
            $message = SnsMessage::fromJson($body);
            $outcome += ['type' => $message->type(), 'topic' => $message->topicArn()];
            $message->verify(fn(string $url) => $this->certificate($url));
            $outcome['verified'] = true;
        } catch (Throwable $e) {
            $outcome += ['verified' => false, 'result' => $e->getMessage()];
            Plugin::getInstance()->getWebhooks()->log($headers, $body, $outcome);
            Craft::warning("Rejected a Bynder webhook: {$e->getMessage()}", __METHOD__);

            return $this->asRaw('Rejected')->setStatusCode(400);
        }

        try {
            switch ($message->type()) {
                case SnsMessage::TYPE_SUBSCRIPTION_CONFIRMATION:
                    // Confirm right away, so nobody has to open the link within 48 hours.
                    $url = $message->subscribeUrl();
                    if ($url) {
                        Craft::createGuzzleClient(['timeout' => 15])->get($url);
                        $outcome['result'] = 'Subscription confirmed';
                    }
                    break;

                case SnsMessage::TYPE_NOTIFICATION:
                    $ids = $message->mediaIds();
                    foreach ($ids as $bynderId) {
                        Queue::push(new WebhookJob(['bynderId' => $bynderId]), null, self::DELAY);
                    }
                    $outcome['result'] = $ids !== [] ? 'Queued: ' . implode(', ', $ids) : 'No asset ID found';
                    break;

                default:
                    $outcome['result'] = 'Ignored';
            }
        } catch (Throwable $e) {
            $outcome['result'] = 'Error: ' . $e->getMessage();
            Craft::warning("Bynder webhook failed: {$e->getMessage()}", __METHOD__);
        }

        Plugin::getInstance()->getWebhooks()->log($headers, $body, $outcome);

        return $this->asRaw('OK');
    }

    private function certificate(string $url): string
    {
        return Craft::$app->getCache()->getOrSet('bynder-assets:sns-cert:' . sha1($url), function() use ($url): string {
            return (string)Craft::createGuzzleClient(['timeout' => 15])->get($url)->getBody();
        }, 86400);
    }
}
