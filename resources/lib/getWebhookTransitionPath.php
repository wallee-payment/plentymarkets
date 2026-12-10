<?php
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Webhook\StateValidator;

// Pure computation, no gateway call: StateValidator::getTransitionPath() only needs the
// listener type and two state strings. Kept as its own tiny sandboxed script (rather than
// folded into getTransaction.php/getTransactionInvoice.php/getRefund.php) because
// WebhookCronHandler (a DI-bound src/*.php class) cannot reference plugin-core's
// WebhookListener enum or StateValidator directly — plugin.json "dependencies" packages
// are only visible to resources/lib/*.php sandboxed scripts, never to the main plugin's
// DI container.
$technicalName = (string) SdkRestApi::getParam('listenerEntityTechnicalName');
$lastProcessedState = SdkRestApi::getParam('lastProcessedState');
$lastProcessedState = ($lastProcessedState === null || $lastProcessedState === '') ? null : (string) $lastProcessedState;
$remoteState = (string) SdkRestApi::getParam('remoteState');

$listener = WebhookListenerEnum::fromTechnicalName($technicalName);
$stateValidator = new StateValidator();

return [
    // string[]|null — null means an impossible/stale transition, [] means already processed,
    // non-empty means the states (in order) that still need to be applied.
    'transitionPath' => $stateValidator->getTransitionPath($listener, $lastProcessedState, $remoteState),
];
