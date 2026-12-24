<?php

use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\Sdk\ApiException;

require_once __DIR__ . '/WalleeExpressCheckout.php';

$pluginCore = WalleePluginCore::fromParams();
$memory = WalleeExpressSessionMemory::fromParams();
$order = new WalleePlacedOrder(
    new WalleeTransactionContextBuilder($pluginCore),
    SdkRestApi::getParam('order'),
    (string) SdkRestApi::getParam('fingerprint'),
    (string) SdkRestApi::getParam('successUrl'),
    (string) SdkRestApi::getParam('failureUrl'),
);

try {
    $result = $pluginCore->getExpressCheckoutService($memory, $order)->processApproval(WalleeExpressSessionMemory::sessionUuid());
} catch (ExpressCheckoutException $e) {
    // Only these answers of the API say that it did not process the session. After a timeout or a
    // server error the customer may have been charged.
    $cause = $e->getPrevious();
    $rejected = $cause instanceof ApiException && in_array((int) $cause->getCode(), [400, 401, 403, 404, 422], true);

    return [
        'status' => match (true) {
            $e instanceof ReconciliationFailedException => 'mismatch',
            $cause instanceof WalleeExpressSessionChanged => 'changed',
            ! $order->provisioned, $rejected => 'rejected',
            default => 'unclear',
        },
        'message' => $e->getMessage(),
    ];
}

return [
    'status' => 'processed',
    'redirectUrl' => $result->redirectUrl->value,
    'transactionId' => $memory->transactionId,
];
