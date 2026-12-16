<?php

require_once __DIR__ . '/WalleeTransactionContextBuilder.php';

$pluginCore = WalleePluginCore::fromParams();
$builder = new WalleeTransactionContextBuilder($pluginCore);

$context = $builder->fromBasket();
$transaction = $builder->upsert($context);

return WalleeResultMapper::transaction($transaction);
