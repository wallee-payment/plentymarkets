<?php

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();

return $pluginCore->getWebhookSignatureGateway()->validate((string) SdkRestApi::getParam('signature'), (string) SdkRestApi::getParam('payload'));
