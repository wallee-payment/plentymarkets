<?php
require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$transactionService = WalleePluginCoreBootstrap::createTransactionService(
    SdkRestApi::getParam('gatewayBasePath'),
    SdkRestApi::getParam('apiUserId'),
    SdkRestApi::getParam('apiUserKey'),
    SdkRestApi::getParam('spaceId')
);

$spaceId = (int) SdkRestApi::getParam('spaceId');
$id = (int) SdkRestApi::getParam('id');

return $transactionService->getPaymentUrl($spaceId, $id)->value;
