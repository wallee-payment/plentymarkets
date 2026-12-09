<?php
require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$documentService = WalleePluginCoreBootstrap::createDocumentService(
    SdkRestApi::getParam('gatewayBasePath'),
    SdkRestApi::getParam('apiUserId'),
    SdkRestApi::getParam('apiUserKey'),
    SdkRestApi::getParam('spaceId')
);

$document = $documentService->getRefundDocument((int) SdkRestApi::getParam('spaceId'), (int) SdkRestApi::getParam('id'));

return WalleePluginCoreBootstrap::documentToArray($document);
