<?php

require_once __DIR__ . '/WalleeExpressCheckout.php';

$session = WalleePluginCore::fromParams()
    ->getExpressCheckoutGateway()
    ->readSession((int) SdkRestApi::getParam('sessionId'));

return WalleeExpressSessionMapper::toArray($session);
