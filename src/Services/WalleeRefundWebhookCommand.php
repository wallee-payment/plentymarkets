<?php
namespace Wallee\Services;

use Wallee\Helper\PaymentHelper;
use Wallee\Helper\WalleePluginCoreArrayConverter;
use WhitelabelMachineName\PluginCore\Refund\RefundService;
use WhitelabelMachineName\PluginCore\Transaction\TransactionService;
use WhitelabelMachineName\PluginCore\Webhook\Command\WebhookCommandInterface;

/**
 * Re-fetches the refund and applies PaymentHelper::updateRefund() — the same logic
 * WebhookCronHandler's "refund" branch always ran. updateRefund() itself only reads
 * state/id (confirmed in Phase 2), so unlike createRefundPlentyPayment() this doesn't need
 * the parent transaction at all.
 */
class WalleeRefundWebhookCommand implements WebhookCommandInterface
{

    /**
     *
     * @var RefundService
     */
    private $refundService;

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
     * @param RefundService $refundService
     * @param PaymentHelper $paymentHelper
     * @param int $spaceId
     * @param int $entityId
     */
    public function __construct(RefundService $refundService, PaymentHelper $paymentHelper, int $spaceId, int $entityId)
    {
        $this->refundService = $refundService;
        $this->paymentHelper = $paymentHelper;
        $this->spaceId = $spaceId;
        $this->entityId = $entityId;
    }

    public function execute(): mixed
    {
        $refund = $this->refundService->findById($this->spaceId, $this->entityId);
        $refundArray = WalleePluginCoreArrayConverter::refundToArray($refund);

        return $this->paymentHelper->updateRefund($refundArray);
    }
}
