<?php

use Wallee\PluginCore\ExpressCheckout\AuthorizationEnvironment;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\SharedKernel\Url;

require_once __DIR__ . '/WalleeExpressCheckout.php';

$pluginCore = WalleePluginCore::fromParams();
$basket = SdkRestApi::getParam('basket');

$context = new ExpressCheckoutContext();
$context->spaceId = $pluginCore->getSpaceId();
$context->currencyCode = new CurrencyCode((string) $basket['currency']);
$context->authorizationEnvironment = SdkRestApi::getParam('testEnvironment') ? AuthorizationEnvironment::TEST : AuthorizationEnvironment::PRODUCTION;
$context->merchantRedirectBaseUrl = new Url((string) SdkRestApi::getParam('returnUrl'));
$context->shippingCallbackBaseUrl = new Url((string) SdkRestApi::getParam('shippingCallbackUrl'));
$context->lineItems = WalleeTransactionContextBuilder::expressCart($basket, SdkRestApi::getParam('basketItems'));

$session = $pluginCore
    ->getExpressCheckoutService(new WalleeExpressSessionMemory(), new WalleeNoOrder())
    ->createSession($context);

// The storefront requests its session through the PWA's middleware, so only the script is used.
$widget = $pluginCore->getExpressCheckoutRenderService()->getMetadata($context->merchantRedirectBaseUrl);

return [
    'sessionId' => $session->sessionId,
    'sessionUuid' => $session->sessionUuid->value,
    'sessionToken' => $session->sessionToken->value,
    'scriptUrl' => $widget?->scriptUrl->value,
];
