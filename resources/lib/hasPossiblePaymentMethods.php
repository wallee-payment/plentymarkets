<?php
require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$transactionService = WalleePluginCoreBootstrap::createTransactionService(
    SdkRestApi::getParam('gatewayBasePath'),
    SdkRestApi::getParam('apiUserId'),
    SdkRestApi::getParam('apiUserKey'),
    SdkRestApi::getParam('spaceId')
);

$spaceId = (int) SdkRestApi::getParam('spaceId');
$transactionId = (int) SdkRestApi::getParam('transactionId');

// The lib-script settings provider always reports IntegrationMode::PAYMENT_PAGE (this
// plugin's only supported mode), matching the 'payment_page' string the legacy SDK call
// hardcoded here.
$possiblePaymentMethods = $transactionService->getAvailablePaymentMethods($spaceId, $transactionId);

return count($possiblePaymentMethods) > 0;
