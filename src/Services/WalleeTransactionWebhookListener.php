<?php
namespace Wallee\Services;

use Wallee\Helper\PaymentHelper;
use WhitelabelMachineName\PluginCore\Transaction\TransactionService;
use WhitelabelMachineName\PluginCore\Webhook\Command\WebhookCommandInterface;
use WhitelabelMachineName\PluginCore\Webhook\Listener\WebhookListenerInterface;
use WhitelabelMachineName\PluginCore\Webhook\WebhookContext;

class WalleeTransactionWebhookListener implements WebhookListenerInterface
{

    /**
     *
     * @var TransactionService
     */
    private $transactionService;

    /**
     *
     * @var PaymentHelper
     */
    private $paymentHelper;

    /**
     *
     * @param TransactionService $transactionService
     * @param PaymentHelper $paymentHelper
     */
    public function __construct(TransactionService $transactionService, PaymentHelper $paymentHelper)
    {
        $this->transactionService = $transactionService;
        $this->paymentHelper = $paymentHelper;
    }

    public function getCommand(WebhookContext $context): WebhookCommandInterface
    {
        return new WalleeTransactionWebhookCommand($this->transactionService, $this->paymentHelper, $context->spaceId, $context->entityId);
    }
}
