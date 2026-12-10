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
        // pluginApp(), not new — Plenty's plugin validator forbids direct object
        // construction outside the sandboxed resources/lib/*.php scripts.
        return pluginApp(WalleeRefundWebhookCommand::class, [
            'refundService' => $this->refundService,
            'paymentHelper' => $this->paymentHelper,
            'spaceId' => $context->spaceId,
            'entityId' => $context->entityId,
        ]);
    }
}
