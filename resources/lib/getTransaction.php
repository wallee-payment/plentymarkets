<?php
require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$transactionService = WalleePluginCoreBootstrap::createTransactionService(
    SdkRestApi::getParam('gatewayBasePath'),
    SdkRestApi::getParam('apiUserId'),
    SdkRestApi::getParam('apiUserKey'),
    SdkRestApi::getParam('spaceId')
);

$transaction = $transactionService->getTransaction((int) SdkRestApi::getParam('spaceId'), (int) SdkRestApi::getParam('id'));

return WalleePluginCoreBootstrap::transactionToArray($transaction);
