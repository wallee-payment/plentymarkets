<?php

use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\InvalidShippingCallbackException;
use Wallee\PluginCore\Http\Request;

require_once __DIR__ . '/WalleeExpressCheckout.php';

$pluginCore = WalleePluginCore::fromParams();
$rawBody = (string) SdkRestApi::getParam('body');
$body = json_decode($rawBody, true);

$handler = $pluginCore->getShippingCallbackHandler(
    $pluginCore->getExpressCheckoutService(WalleeExpressSessionMemory::fromParams(), new WalleeNoOrder()),
    new WalleeQuotedShippingOptions(
        SdkRestApi::getParam('quotes') ?: [],
        (string) SdkRestApi::getParam('currency'),
        (string) SdkRestApi::getParam('declineMessage'),
    ),
);

try {
    return [
        'status' => 200,
        'body' => $handler->handle(WalleeExpressSessionMemory::sessionUuid(), Request::create([], is_array($body) ? $body : [], $rawBody)),
    ];
} catch (InvalidShippingCallbackException $e) {
    return ['status' => 400, 'body' => '', 'message' => $e->getMessage()];
} catch (ExpressCheckoutException $e) {
    return ['status' => 500, 'body' => '', 'message' => $e->getMessage()];
}
