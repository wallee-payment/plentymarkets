<?php

use Wallee\PluginCore\GlobalData\Currency\CurrencyRoundingService;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\Type;

require_once __DIR__ . '/WalleePluginCore.php';

/**
 * The line item reductions of a credit note: whole units, or a unit price reduction when the
 * credit note item is cheaper than the ordered one.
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

        $unitPriceReduction = 0.0;
        $orderItemId = $item['references'][0]['referenceOrderItemId'] ?? null;
        if ($orderItemId && $item['quantity'] != 0 && isset($orderItems[$orderItemId]) && $orderItems[$orderItemId]['quantity'] != 0) {
            $orderItem = $orderItems[$orderItemId];
            $price = $isNet ? 'priceNet' : 'priceGross';
            $orderItemUnitPrice = round($orderItem['amounts'][0][$price] / $orderItem['quantity'], 2);
            $itemUnitPrice = round($item['amounts'][0][$price] / $item['quantity'], 2);
            if ($orderItemUnitPrice > $itemUnitPrice) {
                $unitPriceReduction = $itemUnitPrice;
            }
        }

        $reductions[] = new RefundLineItem(
            (string) ($uniqueIds[$item['typeId']] ?? $item['itemVariationId']),
            $unitPriceReduction == 0 ? (float) $item['quantity'] : 0.0,
            (float) $unitPriceReduction,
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
$isNet = (bool) ($order['amounts'][0]['isNet'] ?? false);
$currency = (string) ($order['amounts'][0]['currency'] ?? '');
$amount = CurrencyRoundingService::round((float) ($isNet ? $refundOrder['amounts'][0]['netTotal'] : $refundOrder['amounts'][0]['grossTotal']), $currency);

// The credit note's total is what the customer gets back, so the amount wins: when the credit
// note's items do not add up to it (a changed price, a refunded fee that is not an item, ...),
// the refund is sent without them and the API spreads the amount over the line items itself
// (WAL-475308).
$context = new RefundContext(
    $transactionId,
    $amount,
    (string) $refundOrder['id'],
    Type::MERCHANT_INITIATED_ONLINE,
    new RefundLineItemCollection(...creditNoteReductions($refundOrder, $orderItems, $isNet)),
    (string) $refundOrder['id'],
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
// falling back to the order's when the API does not report it, and on the order's payment
// method, which the refund does not carry.
$result = WalleeResultMapper::refund($refund);
$result['transaction'] += ['currency' => $currency];
$result['transaction']['metaData'] = ['plentyPaymentMethodId' => (int) ($order['methodOfPaymentId'] ?? 0)];

return $result;
