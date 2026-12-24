<?php
namespace Wallee\Services;

use Plenty\Modules\Cron\Contracts\CronHandler;
use Plenty\Plugin\ConfigRepository;
use Plenty\Plugin\Log\Loggable;
use Wallee\Contracts\WebhookRepositoryContract;
use Wallee\Helper\PaymentHelper;
use Wallee\Models\Webhook;
use Wallee\Repositories\ExpressCheckoutSessionRepository;

class WebhookCronHandler extends CronHandler
{

    use Loggable;

    /**
     *
     * @var ConfigRepository
     */
    private $config;

    /**
     *
     * @var PaymentHelper
     */
    private $paymentHelper;

    /**
     *
     * @var PaymentService
     */
    private $paymentService;

    /**
     *
     * @var PluginCoreService
     */
    private $pluginCoreService;

    /**
     *
     * @var WebhookRepositoryContract
     */
    private $webhookRepository;

    /**
     * PaymentController constructor.
     *
     * @param ConfigRepository $config
     * @param PaymentHelper $paymentHelper
     * @param PaymentService $paymentService
     * @param PluginCoreService $pluginCoreService
     * @param WebhookRepositoryContract $webhookRepository
     */
    public function __construct(ConfigRepository $config, PaymentHelper $paymentHelper, PaymentService $paymentService, PluginCoreService $pluginCoreService, WebhookRepositoryContract $webhookRepository)
    {
        $this->config = $config;
        $this->paymentHelper = $paymentHelper;
        $this->paymentService = $paymentService;
        $this->pluginCoreService = $pluginCoreService;
        $this->webhookRepository = $webhookRepository;
    }

    public function handle()
    {
        // Ensure the Wallee-side webhook listeners exist. We cannot do it when saving the configuration, so this is the next best place.
        // This is a no-op if the listeners already exist, so it is safe to call on every cron run.
        try {
            $this->paymentService->createWebhook();
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::CronWebhookEnsureFailed', [
                'message' => $e->getMessage(),
            ]);
        }

        try {
            pluginApp(ExpressCheckoutSessionRepository::class)->deleteOlderThan(time() - (7 * 24 * 60 * 60));
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressSessionCleanupFailed', [
                'message' => $e->getMessage(),
            ]);
        }

        $twoDaysAgo = time() - (2 * 24 * 60 * 60);

        foreach ($this->webhookRepository->getWebhookList() as $webhook) {
            try {
                // If a webhook has been in the queue for more than 2 days, it is considered stale
                // (e.g. from an old or inactive developer space) and is removed to prevent queue bloat.
                if ($webhook->createdAt < $twoDaysAgo) {
                    $this->getLogger(__METHOD__)->info(
                        'Wallee::DeletingStaleWebhook',
                        [
                            'webhookId' => $webhook->id,
                            'createdAt' => $webhook->createdAt,
                        ],
                    );
                    $this->webhookRepository->deleteWebhook($webhook->id);
                    continue;
                }

                $this->getLogger(__METHOD__)->info(
                    'Wallee::processWebhook',
                    [
                        'id' => $webhook->id,
                        'listenerEntityTechnicalName' => $webhook->listenerEntityTechnicalName,
                        'entityId' => $webhook->entityId,
                        'spaceId' => $webhook->spaceId,
                    ],
                );
                $result = $this->processWebhook($webhook);
                if ($result) {
                    $this->webhookRepository->deleteWebhook($webhook->id);
                }
            } catch (\Throwable $e) {
                // Errors are caught too, so one broken webhook does not keep the others waiting.
                $this->getLogger(__METHOD__)->error('The webhook processing failed.', [
                    'webhookId' => $webhook->id,
                    'listenerEntityTechnicalName' => $webhook->listenerEntityTechnicalName,
                    'entityId' => $webhook->entityId,
                    'spaceId' => $webhook->spaceId,
                    'exceptionClass' => get_class($e),
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }
    }

    protected function processWebhook(Webhook $webhook)
    {
        if (strtolower($webhook->listenerEntityTechnicalName) == 'transaction') {
            $transactionId = $webhook->entityId;
            $transaction = $this->pluginCoreService->call('getTransaction', [
                'id' => $transactionId,
                'spaceId' => $webhook->spaceId
            ]);
            if (empty($transaction)) {
                $this->getLogger(__METHOD__)->error('The transaction was not found.', $transactionId);
                return true;
            }
            if (is_array($transaction) && isset($transaction['error'])) {
                throw new \Exception($transaction['error_msg']);
            }
            return $this->paymentHelper->updatePlentyPayment($transaction);
        } elseif (strtolower($webhook->listenerEntityTechnicalName) == 'transactioninvoice') {
            $transactionInvoiceId = $webhook->entityId;
            $transactionInvoice = $this->pluginCoreService->call('getTransactionInvoice', [
                'id' => $transactionInvoiceId,
                'spaceId' => $webhook->spaceId
            ]);
            if (empty($transactionInvoice)) {
                $this->getLogger(__METHOD__)->error('The transaction invoice was not found.', $transactionInvoiceId);
                return true;
            }
            if (is_array($transactionInvoice) && isset($transactionInvoice['error'])) {
                throw new \Exception($transactionInvoice['error_msg']);
            }
            return $this->paymentHelper->updateInvoice($transactionInvoice);
        } elseif (strtolower($webhook->listenerEntityTechnicalName) == 'refund') {
            $refundId = $webhook->entityId;
            $refund = $this->pluginCoreService->call('getRefund', [
                'id' => $refundId,
                'spaceId' => $webhook->spaceId
            ]);
            if (empty($refund)) {
                $this->getLogger(__METHOD__)->error('The refund was not found.', $refundId);
                return true;
            }
            if (is_array($refund) && isset($refund['error'])) {
                throw new \Exception($refund['error_msg']);
            }
            return $this->paymentHelper->updateRefund($refund);
        }
    }
}