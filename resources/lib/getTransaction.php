<?php

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();
$transaction = $pluginCore->getTransactionService()->getTransaction($pluginCore->getSpaceId(), (int) SdkRestApi::getParam('id'));

return WalleeResultMapper::transaction($transaction);
