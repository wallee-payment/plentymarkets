<?php
namespace Wallee\Services;

use Wallee\Helper\PaymentHelper;
use WhitelabelMachineName\PluginCore\Refund\RefundService;
use WhitelabelMachineName\PluginCore\Refund\State as RefundState;
use WhitelabelMachineName\PluginCore\Transaction\Invoice\InvoiceService;
use WhitelabelMachineName\PluginCore\Transaction\Invoice\State as InvoiceState;
use WhitelabelMachineName\PluginCore\Transaction\State as TransactionState;
use WhitelabelMachineName\PluginCore\Transaction\TransactionService;
use WhitelabelMachineName\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use WhitelabelMachineName\PluginCore\Webhook\Listener\WebhookListenerRegistry;

/**
 * Builds the webhook-processing registry for WebhookProcessor — the DI-bound counterpart to
 * resources/lib/WalleePluginCoreBootstrap::buildWebhookListenerRegistry()
 * (Phase 4, webhook management). The two can't share code (sandboxed lib scripts and this
 * plugin's PSR-4-autoloaded src/ classes are different autoloading worlds — see
 * WalleePluginCoreArrayConverter's docblock for the same constraint), so the
 * same three entities and state lists are declared twice, deliberately, once per side.
 * Unlike Phase 4's registry, every listener here is real: WebhookProcessor actually calls
 * getCommand() and executes the result.
 */
class WalleeWebhookListenerRegistryBuilder
{

    /**
     *
     * @var TransactionService
     */
    private $transactionService;

    /**
     *
     * @var RefundService
     */
    private $refundService;

    /**
     *
     * @var InvoiceService
     */
    private $invoiceService;

    /**
     *
     * @var PaymentHelper
     */
    private $paymentHelper;

    /**
     *
     * @param TransactionService $transactionService
     * @param RefundService $refundService
     * @param InvoiceService $invoiceService
     * @param PaymentHelper $paymentHelper
     */
    public function __construct(TransactionService $transactionService, RefundService $refundService, InvoiceService $invoiceService, PaymentHelper $paymentHelper)
    {
        $this->transactionService = $transactionService;
        $this->refundService = $refundService;
        $this->invoiceService = $invoiceService;
        $this->paymentHelper = $paymentHelper;
    }

    public function build(): WebhookListenerRegistry
    {
        // pluginApp(), not new, throughout this method — Plenty's plugin validator
        // forbids direct object construction outside the sandboxed resources/lib/*.php
        // scripts.
        $registry = pluginApp(WebhookListenerRegistry::class);

        $transactionListener = pluginApp(WalleeTransactionWebhookListener::class, [
            'transactionService' => $this->transactionService,
            'paymentHelper' => $this->paymentHelper,
        ]);
        foreach ([
            TransactionState::AUTHORIZED,
            TransactionState::DECLINE,
            TransactionState::FAILED,
            TransactionState::FULFILL,
            TransactionState::VOIDED,
            TransactionState::COMPLETED,
        ] as $state) {
            $registry->addListener(WebhookListenerEnum::TRANSACTION, $state->value, $transactionListener);
        }

        $invoiceListener = pluginApp(WalleeTransactionInvoiceWebhookListener::class, [
            'invoiceService' => $this->invoiceService,
            'transactionService' => $this->transactionService,
            'paymentHelper' => $this->paymentHelper,
        ]);
        foreach ([
            InvoiceState::NOT_APPLICABLE,
            InvoiceState::PAID,
            InvoiceState::DERECOGNIZED,
        ] as $state) {
            $registry->addListener(WebhookListenerEnum::TRANSACTION_INVOICE, $state->value, $invoiceListener);
        }

        $refundListener = pluginApp(WalleeRefundWebhookListener::class, [
            'refundService' => $this->refundService,
            'paymentHelper' => $this->paymentHelper,
        ]);
        foreach ([
            RefundState::SUCCESSFUL,
            RefundState::FAILED,
        ] as $state) {
            $registry->addListener(WebhookListenerEnum::REFUND, $state->value, $refundListener);
        }

        return $registry;
    }
}
