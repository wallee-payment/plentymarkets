<?php
namespace Wallee\Services;

use Wallee\Helper\PaymentHelper;
use WhitelabelMachineName\PluginCore\Transaction\Invoice\InvoiceService;
use WhitelabelMachineName\PluginCore\Transaction\TransactionService;
use WhitelabelMachineName\PluginCore\Webhook\Command\WebhookCommandInterface;
use WhitelabelMachineName\PluginCore\Webhook\Listener\WebhookListenerInterface;
use WhitelabelMachineName\PluginCore\Webhook\WebhookContext;

class WalleeTransactionInvoiceWebhookListener implements WebhookListenerInterface
{

    /**
     *
     * @var InvoiceService
     */
    private $invoiceService;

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
     * @param InvoiceService $invoiceService
     * @param TransactionService $transactionService
     * @param PaymentHelper $paymentHelper
     */
    public function __construct(InvoiceService $invoiceService, TransactionService $transactionService, PaymentHelper $paymentHelper)
    {
        $this->invoiceService = $invoiceService;
        $this->transactionService = $transactionService;
        $this->paymentHelper = $paymentHelper;
    }

    public function getCommand(WebhookContext $context): WebhookCommandInterface
    {
        // pluginApp(), not new — Plenty's plugin validator forbids direct object
        // construction outside the sandboxed resources/lib/*.php scripts.
        return pluginApp(WalleeTransactionInvoiceWebhookCommand::class, [
            'invoiceService' => $this->invoiceService,
            'transactionService' => $this->transactionService,
            'paymentHelper' => $this->paymentHelper,
            'spaceId' => $context->spaceId,
            'entityId' => $context->entityId,
        ]);
    }
}
