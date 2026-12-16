<?php

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();

return $pluginCore->getTransactionService()->getPaymentUrl($pluginCore->getSpaceId(), (int) SdkRestApi::getParam('id'))->value;
