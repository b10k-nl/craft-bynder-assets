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
 * A message has to be signed by AWS and come from a trusted topic (see
 * {@see \b10k\bynderassets\services\Webhooks}). Even then, nothing is taken
 * from it but asset IDs: each one queues a job that re-reads the asset from
 * the Bynder API with this site's own credentials. So a message can only
 * ever make Craft match Bynder.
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

        $webhooks = Plugin::getInstance()->getWebhooks();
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
            $message->verify(fn(string $url) => self::certificate($url));
            $outcome['verified'] = true;
        } catch (Throwable $e) {
            $outcome += ['verified' => false, 'result' => $e->getMessage()];
            $webhooks->log($headers, $body, $outcome);
            Craft::warning("Rejected a Bynder webhook: {$e->getMessage()}", __METHOD__);

            return $this->asRaw('Rejected')->setStatusCode(400);
        }

        $trust = $webhooks->assess($message);
        $outcome['trust'] = $trust['reason'];

        try {
            if (!$trust['trusted']) {
                // Signed by AWS, but not by a sender we know: an admin decides.
                $outcome['needsTrust'] = in_array($message->type(), [SnsMessage::TYPE_SUBSCRIPTION_CONFIRMATION, SnsMessage::TYPE_NOTIFICATION], true);
                $outcome['result'] = 'Waiting for an admin';
            } else {
                $outcome['result'] = self::handle($message);
                $webhooks->trustTopic((string)$message->topicArn(), 'auto');
            }
        } catch (Throwable $e) {
            $outcome['result'] = 'Error: ' . $e->getMessage();
            Craft::warning("Bynder webhook failed: {$e->getMessage()}", __METHOD__);
        }

        $webhooks->log($headers, $body, $outcome);

        return $this->asRaw('OK');
    }

    /**
     * Acts on a verified, trusted message.
     *
     * @return string What was done.
     */
    public static function handle(SnsMessage $message): string
    {
        switch ($message->type()) {
            case SnsMessage::TYPE_SUBSCRIPTION_CONFIRMATION:
                // Confirm right away, so nobody has to open the link within 48 hours.
                $url = $message->subscribeUrl();
                if (!$url) {
                    return 'No confirmation link';
                }
                Craft::createGuzzleClient(['timeout' => 15])->get($url);
                return 'Subscription confirmed';

            case SnsMessage::TYPE_NOTIFICATION:
                $ids = $message->mediaIds();
                foreach ($ids as $bynderId) {
                    Queue::push(new WebhookJob([
                        'bynderId' => $bynderId,
                        'modifiedAt' => $message->modifiedAt(),
                    ]), null, self::DELAY);
                }
                return $ids !== [] ? 'Queued: ' . implode(', ', $ids) : 'No asset ID found';
        }

        return 'Ignored';
    }

    public static function certificate(string $url): string
    {
        return Craft::$app->getCache()->getOrSet('bynder-assets:sns-cert:' . sha1($url), function() use ($url): string {
            return (string)Craft::createGuzzleClient(['timeout' => 15])->get($url)->getBody();
        }, 86400);
    }
}
