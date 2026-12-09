<?php
namespace Wallee\Services;

use Wallee\Helper\PaymentHelper;
use WhitelabelMachineName\PluginCore\Refund\RefundService;
use WhitelabelMachineName\PluginCore\Webhook\Command\WebhookCommandInterface;
use WhitelabelMachineName\PluginCore\Webhook\Listener\WebhookListenerInterface;
use WhitelabelMachineName\PluginCore\Webhook\WebhookContext;

class WalleeRefundWebhookListener implements WebhookListenerInterface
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
     * @param RefundService $refundService
     * @param PaymentHelper $paymentHelper
     */
    public function __construct(RefundService $refundService, PaymentHelper $paymentHelper)
    {
        $this->refundService = $refundService;
        $this->paymentHelper = $paymentHelper;
    }

    public function getCommand(WebhookContext $context): WebhookCommandInterface
    {
        return new WalleeRefundWebhookCommand($this->refundService, $this->paymentHelper, $context->spaceId, $context->entityId);
    }
}
