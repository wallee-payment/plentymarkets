<?php
require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$refundService = WalleePluginCoreBootstrap::createRefundService(
    SdkRestApi::getParam('gatewayBasePath'),
    SdkRestApi::getParam('apiUserId'),
    SdkRestApi::getParam('apiUserKey'),
    SdkRestApi::getParam('spaceId')
);

$spaceId = (int) SdkRestApi::getParam('spaceId');

// No parent-transaction fetch here — this script's only caller (WebhookCronHandler's
// refund branch, via PaymentHelper::updateRefund()) only reads state/id, matching the
// legacy script, which never joined the transaction either.
$refund = $refundService->findById($spaceId, (int) SdkRestApi::getParam('id'));

return WalleePluginCoreBootstrap::refundToArray($refund);
