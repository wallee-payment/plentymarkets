<?php

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();
$paymentMethods = $pluginCore->getTransactionService()->getAvailablePaymentMethods($pluginCore->getSpaceId(), (int) SdkRestApi::getParam('transactionId'));

return count($paymentMethods) > 0;
