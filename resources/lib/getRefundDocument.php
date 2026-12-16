<?php

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();
$document = $pluginCore->getDocumentService()->getRefundDocument($pluginCore->getSpaceId(), (int) SdkRestApi::getParam('id'));

return WalleeResultMapper::document($document);
