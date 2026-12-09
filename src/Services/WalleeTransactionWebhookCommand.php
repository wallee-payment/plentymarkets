<?php
namespace Wallee\Services;

use Wallee\Helper\PaymentHelper;
use Wallee\Helper\WalleePluginCoreArrayConverter;
use WhitelabelMachineName\PluginCore\Transaction\TransactionService;
use WhitelabelMachineName\PluginCore\Webhook\Command\WebhookCommandInterface;

/**
 * Re-fetches the transaction and applies PaymentHelper::updatePlentyPayment() — the same
 * logic WebhookCronHandler's "transaction" branch always ran, now driven by WebhookProcessor's
 * state-transition loop instead of a single if/elseif branch.
 */
class WalleeTransactionWebhookCommand implements WebhookCommandInterface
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
     * @param TransactionService $transactionService
     * @param PaymentHelper $paymentHelper
     * @param int $spaceId
     * @param int $entityId
     */
    public function __construct(TransactionService $transactionService, PaymentHelper $paymentHelper, int $spaceId, int $entityId)
    {
        $this->transactionService = $transactionService;
        $this->paymentHelper = $paymentHelper;
        $this->spaceId = $spaceId;
        $this->entityId = $entityId;
    }

    public function execute(): mixed
    {
        $transaction = $this->transactionService->getTransaction($this->spaceId, $this->entityId);
        $transactionArray = WalleePluginCoreArrayConverter::transactionToArray($transaction);

        return $this->paymentHelper->updatePlentyPayment($transactionArray);
    }
}
