<?php

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();
$refund = $pluginCore->getRefundService()->findById($pluginCore->getSpaceId(), (int) SdkRestApi::getParam('id'));

return WalleeResultMapper::refund($refund);
