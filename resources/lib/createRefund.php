<?php

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\Type;

require_once __DIR__ . '/WalleeTransactionContextBuilder.php';

/**
 * The refund lines of a credit note: the returned units at the price paid, or the credit note's
 * own amount when its item is cheaper than the ordered one.
 *
 * @return list<RefundLineItem>
 */
function creditNoteReductions(array $refundOrder, array $orderItems, bool $isNet): array
{
    $uniqueIds = [
        1 => null, // variation: its variation ID
        4 => 'coupon-discount',
        6 => 'shipping',
        7 => 'payment-fee',
    ];

    $reductions = [];
    foreach ($refundOrder['orderItems'] as $item) {
        if (! array_key_exists($item['typeId'], $uniqueIds)) {
            continue; // bundles, gift cards, gift wrap, ... are not sent as reductions
        }

        $amount = null; // PluginCore refunds the returned units at the price paid
        $orderItemId = $item['references'][0]['referenceOrderItemId'] ?? null;
        if ($orderItemId && $item['quantity'] != 0 && isset($orderItems[$orderItemId]) && $orderItems[$orderItemId]['quantity'] != 0) {
            $orderItem = $orderItems[$orderItemId];
            $price = $isNet ? 'priceNet' : 'priceGross';
            $orderItemUnitPrice = round(WalleeTransactionContextBuilder::foreignCurrencyAmount($orderItem['amounts'])[$price] / $orderItem['quantity'], 2);
            $itemUnitPrice = round(WalleeTransactionContextBuilder::foreignCurrencyAmount($item['amounts'])[$price] / $item['quantity'], 2);
            if ($orderItemUnitPrice > $itemUnitPrice) {
                $amount = $itemUnitPrice * $item['quantity'];
            }
        }

        $reductions[] = new RefundLineItem(
            (string) ($uniqueIds[$item['typeId']] ?? $item['itemVariationId']),
            (float) $item['quantity'],
            $amount,
        );
    }
    return $reductions;
}

$pluginCore = WalleePluginCore::fromParams();
$transactionId = (int) SdkRestApi::getParam('transactionId');
$order = SdkRestApi::getParam('order');
$refundOrder = SdkRestApi::getParam('refundOrder');

$orderItems = [];
foreach ($order['orderItems'] as $orderItem) {
    $orderItems[$orderItem['id']] = $orderItem;
}
// The transaction was made in the order's currency, which need not be the system currency.
$orderAmount = WalleeTransactionContextBuilder::foreignCurrencyAmount($order['amounts']);
$refundAmount = WalleeTransactionContextBuilder::foreignCurrencyAmount($refundOrder['amounts']);
$isNet = (bool) ($orderAmount['isNet'] ?? false);
$currency = new CurrencyCode((string) ($orderAmount['currency'] ?? ''));
$amount = $currency->round((float) ($isNet ? $refundAmount['netTotal'] : $refundAmount['grossTotal']));

// The credit note's total is what the customer gets back, so the amount wins: when the credit
// note's items do not add up to it (a changed price, a refunded fee that is not an item, ...),
// the refund is sent without them and the API spreads the amount over the line items itself
// (WAL-475308).
$context = new RefundContext(
    $transactionId,
    $amount,
    (string) $refundOrder['id'],
    Type::MERCHANT_INITIATED_ONLINE,
    (string) $refundOrder['id'],
    new RefundLineItemCollection(...creditNoteReductions($refundOrder, $orderItems, $isNet)),
    allowAmountOnlyFallback: true,
);

try {
    $refund = $pluginCore->getRefundService()->createRefund($pluginCore->getSpaceId(), $context);
} catch (InvalidRefundException $e) {
    if ($context->lineItems->isEmpty()) {
        throw $e;
    }
    // The credit note's items cannot be refunded as they are (an item the transaction does not
    // have, more units than are left, ...): refund the amount alone. Its checks still apply.
    $refund = $pluginCore->getRefundService()->createRefund($pluginCore->getSpaceId(), $context->withoutLineItems());
}

// PaymentHelper::createRefundPlentyPayment() books the refund in the currency it was made in,
// falling back to the order's when the API does not report it.
$result = WalleeResultMapper::refund($refund);
$result['transaction'] += ['currency' => $currency->value];

return $result;
