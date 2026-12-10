<?php
use WhitelabelMachineName\PluginCore\Transaction\Invoice\State as InvoiceState;

require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

$gatewayBasePath = SdkRestApi::getParam('gatewayBasePath');
$apiUserId = SdkRestApi::getParam('apiUserId');
$apiUserKey = SdkRestApi::getParam('apiUserKey');
$spaceId = (int) SdkRestApi::getParam('spaceId');

$invoiceService = WalleePluginCoreBootstrap::createInvoiceService($gatewayBasePath, $apiUserId, $apiUserKey, $spaceId);

$invoice = $invoiceService->get($spaceId, (int) SdkRestApi::getParam('id'));

// PaymentHelper::updateInvoice() only needs the linked transaction's own state when the
// invoice itself is NOT_APPLICABLE — skip the extra round trip otherwise.
$linkedTransactionState = null;
if ($invoice->state === InvoiceState::NOT_APPLICABLE && $invoice->linkedTransactionId !== null) {
    $transactionService = WalleePluginCoreBootstrap::createTransactionService($gatewayBasePath, $apiUserId, $apiUserKey, $spaceId);
    $transaction = $transactionService->getTransaction($spaceId, $invoice->linkedTransactionId);
    $linkedTransactionState = $transaction->state->value;
}

return WalleePluginCoreBootstrap::transactionInvoiceToArray($invoice, $linkedTransactionState);
