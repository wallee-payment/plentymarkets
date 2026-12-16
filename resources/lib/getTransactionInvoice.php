<?php

use Wallee\PluginCore\Transaction\Invoice\State;

require_once __DIR__ . '/WalleePluginCore.php';

$pluginCore = WalleePluginCore::fromParams();
$spaceId = $pluginCore->getSpaceId();
$invoice = $pluginCore->getInvoiceService()->get($spaceId, (int) SdkRestApi::getParam('id'));

// The plugin needs the transaction's state only to decide what an invoice that is not
// applicable means for the payment.
$transaction = null;
if ($invoice->state === State::NOT_APPLICABLE && $invoice->linkedTransactionId !== null) {
    $transaction = $pluginCore->getTransactionService()->getTransaction($spaceId, $invoice->linkedTransactionId);
}

return WalleeResultMapper::invoice($invoice, $transaction);
