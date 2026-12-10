<?php
namespace Wallee\Services;

use Wallee\Helper\PaymentHelper;
use Wallee\Helper\WalleePluginCoreArrayConverter;
use WhitelabelMachineName\PluginCore\Transaction\Invoice\InvoiceService;
use WhitelabelMachineName\PluginCore\Transaction\Invoice\State as InvoiceState;
use WhitelabelMachineName\PluginCore\Transaction\TransactionService;
use WhitelabelMachineName\PluginCore\Webhook\Command\WebhookCommandInterface;

/**
 * Re-fetches the transaction invoice and applies PaymentHelper::updateInvoice() — the same
 * logic WebhookCronHandler's "transactioninvoice" branch always ran. Mirrors
 * resources/lib/getTransactionInvoice.php's conditional linked-transaction fetch: the extra
 * round trip only happens when the invoice itself is NOT_APPLICABLE, which is the only state
 * updateInvoice() reads the linked transaction's own state for.
 */
class WalleeTransactionInvoiceWebhookCommand implements WebhookCommandInterface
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
     * @var int
     */
    private $spaceId;

    /**
     *
     * @var int
     */
    private $entityId;

    /**
     *
     * @param InvoiceService $invoiceService
     * @param TransactionService $transactionService
     * @param PaymentHelper $paymentHelper
     * @param int $spaceId
     * @param int $entityId
     */
    public function __construct(InvoiceService $invoiceService, TransactionService $transactionService, PaymentHelper $paymentHelper, int $spaceId, int $entityId)
    {
        $this->invoiceService = $invoiceService;
        $this->transactionService = $transactionService;
        $this->paymentHelper = $paymentHelper;
        $this->spaceId = $spaceId;
        $this->entityId = $entityId;
    }

    public function execute(): mixed
    {
        $invoice = $this->invoiceService->get($this->spaceId, $this->entityId);

        $linkedTransactionState = null;
        if ($invoice->state === InvoiceState::NOT_APPLICABLE && $invoice->linkedTransactionId !== null) {
            $transaction = $this->transactionService->getTransaction($this->spaceId, $invoice->linkedTransactionId);
            $linkedTransactionState = $transaction->state->value;
        }

        $invoiceArray = WalleePluginCoreArrayConverter::transactionInvoiceToArray($invoice, $linkedTransactionState);

        return $this->paymentHelper->updateInvoice($invoiceArray);
    }
}
