<?php
require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$webhookService = WalleePluginCoreBootstrap::createWebhookService(
    SdkRestApi::getParam('gatewayBasePath'),
    SdkRestApi::getParam('apiUserId'),
    SdkRestApi::getParam('apiUserKey'),
    SdkRestApi::getParam('spaceId')
);

$spaceId = (int) SdkRestApi::getParam('spaceId');
$namePrefix = 'plentymarkets ' . SdkRestApi::getParam('storeId');
$notificationUrl = SdkRestApi::getParam('notificationUrl');

$registry = WalleePluginCoreBootstrap::buildWebhookListenerRegistry();

// force=true unconditionally, on every call (this script runs on every cron tick): without
// it, synchronizeWebhooks() skips any entity that already has a listener, so a merchant's
// pre-existing listener (installed before payload signing existed) would never be upgraded.
// force=true instead deletes and recreates it — a brief gap, accepted as an ongoing low-risk
// cost rather than a one-time migration step (D4). payloadSignatureEnabled is plugin-core's
// own default (true); passed explicitly since this is exactly what Breaking Change #3 relies on.
$webhookService->synchronizeWebhooks($spaceId, $notificationUrl, $namePrefix, $registry, force: true, payloadSignatureEnabled: true);
