<?php

use Wallee\PluginCore\Transaction\Invoice\State as InvoiceState;
use Wallee\PluginCore\Refund\State as RefundState;
use Wallee\PluginCore\Transaction\State as TransactionState;
use Wallee\PluginCore\Webhook\Command\WebhookCommandInterface;
use Wallee\PluginCore\Webhook\Enum\WebhookListener;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerInterface;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerRegistry;
use Wallee\PluginCore\Webhook\WebhookContext;

require_once __DIR__ . '/WalleePluginCore.php';

/**
 * Stands in for the handlers of the listener registry: webhooks are processed by the plugin's
 * cron, the registry only tells PluginCore which entities and states to listen to.
 */
class WalleeUnhandledWebhook implements WebhookListenerInterface
{
    public function getCommand(WebhookContext $context): WebhookCommandInterface
    {
        throw new \LogicException('Webhooks are processed by the plugin, not in lib scripts.');
    }
}

$pluginCore = WalleePluginCore::fromParams();
$spaceId = $pluginCore->getSpaceId();
$webhookService = $pluginCore->getWebhookService();
$name = 'plentymarkets ' . SdkRestApi::getParam('storeId');
$notificationUrl = (string) SdkRestApi::getParam('notificationUrl');

$registry = new WebhookListenerRegistry();
$listen = static function (WebhookListener $entity, array $states) use ($registry): void {
    foreach ($states as $state) {
        $registry->addListener($entity, $state->value, new WalleeUnhandledWebhook());
    }
};
$listen(WebhookListener::TRANSACTION, [
    TransactionState::AUTHORIZED, TransactionState::DECLINE, TransactionState::FAILED,
    TransactionState::FULFILL, TransactionState::VOIDED, TransactionState::COMPLETED,
]);
$listen(WebhookListener::TRANSACTION_INVOICE, [InvoiceState::NOT_APPLICABLE, InvoiceState::PAID, InvoiceState::DERECOGNIZED]);
$listen(WebhookListener::REFUND, [RefundState::SUCCESSFUL, RefundState::FAILED]);

// The name is unique per store, so a store whose notification URL moved (e.g. to /rest/v1/ in
// a plugin update) has its URL updated in place and keeps its listeners. Listeners created
// here send signed payloads, PluginCore's default; existing ones keep their portal setting.
$webhookService->synchronizeWebhooks($spaceId, $notificationUrl, $name, $registry, matchUrlByName: true);

return true;
