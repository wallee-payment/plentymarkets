<?php

use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\TransactionSearchCriteria;

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();

// Order IDs are reused across shops and test systems, so a transaction older than three
// months is not taken as this order's.
$transactions = $pluginCore->getTransactionService()->searchTransactions(
    $pluginCore->getSpaceId(),
    new TransactionSearchCriteria(1, 'createdOn', 'DESC', [
        'merchantReference' => (string) SdkRestApi::getParam('merchantReference'),
        new SearchFilter('createdOn', SearchOperator::GREATER_THAN, new \DateTimeImmutable('-3 months')),
    ]),
);

foreach ($transactions as $transaction) {
    return WalleeResultMapper::transaction($transaction);
}

return false;
