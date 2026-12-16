<?php

require_once __DIR__ . '/WalleeTransactionContextBuilder.php';

$pluginCore = WalleePluginCore::fromParams();
$builder = new WalleeTransactionContextBuilder($pluginCore);

$context = $builder->fromOrder();
$transaction = $builder->upsert($context);
$transaction = $pluginCore->getTransactionService()->confirmTransaction($pluginCore->getSpaceId(), $transaction->id);

return WalleeResultMapper::transaction($transaction);
