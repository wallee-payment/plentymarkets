<?php
use WhitelabelMachineName\PluginCore\Transaction\TransactionSearchCriteria;

require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$transactionService = WalleePluginCoreBootstrap::createTransactionService(
    SdkRestApi::getParam('gatewayBasePath'),
    SdkRestApi::getParam('apiUserId'),
    SdkRestApi::getParam('apiUserKey'),
    SdkRestApi::getParam('spaceId')
);

$spaceId = (int) SdkRestApi::getParam('spaceId');

$criteria = new TransactionSearchCriteria(
    1,
    'createdOn',
    'DESC',
    ['merchantReference' => SdkRestApi::getParam('merchantReference')]
);

$transaction = $transactionService->searchTransactions($spaceId, $criteria)->first();

if ($transaction === null) {
    return null;
}

// Guard against matching an old transaction left over from a reused merchant reference,
// exactly like the legacy SDK query's explicit "createdOn > -3 months" filter did (plugin-core's
// simple equality-filter search has no equivalent range filter, so the cutoff is re-applied here).
$threeMonthsAgo = new DateTimeImmutable('-3 months');
if ($transaction->createdOn !== null && $transaction->createdOn < $threeMonthsAgo) {
    return null;
}

return WalleePluginCoreBootstrap::transactionToArray($transaction);
