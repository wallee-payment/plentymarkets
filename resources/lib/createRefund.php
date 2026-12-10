<?php
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\Type;

require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

/**
 * Builds the per-line-item reductions for this refund order, mirroring the legacy
 * SDK-based logic exactly: a refund order item that kept its full original quantity
 * but at a lower unit price is a price-only reduction (quantityReduction = 0,
 * unitPriceReduction = the new unit price); anything else is a straight quantity
 * return (quantityReduction = the refunded quantity, unitPriceReduction = 0).
 *
 * Whether the resulting reductions actually sum to the refund amount is validated —
 * and, if not, silently retried as an amount-only refund — by
 * RefundService::createRefund() itself; this function does not need to replicate
 * that math-check-then-fallback logic itself.
 *
 * @return RefundLineItem[]
 */
function walleeGetRefundReductions(array $refundOrder, array $orderItemsById, bool $isNet): array
{
    $reductions = [];

    foreach ($refundOrder['orderItems'] as $item) {
        $unitPriceReduction = 0.0;

        if (isset($item['references'][0]['referenceOrderItemId']) && $item['quantity'] != 0) {
            $orderItemId = $item['references'][0]['referenceOrderItemId'];
            if ($orderItemId && isset($orderItemsById[$orderItemId])) {
                $orderItem = $orderItemsById[$orderItemId];
                if ($orderItem['quantity'] != 0) {
                    $orderItemUnitPrice = round(($isNet ? $orderItem['amounts'][0]['priceNet'] : $orderItem['amounts'][0]['priceGross']) / $orderItem['quantity'], 2);
                    $itemUnitPrice = round(($isNet ? $item['amounts'][0]['priceNet'] : $item['amounts'][0]['priceGross']) / $item['quantity'], 2);
                    if ($orderItemUnitPrice > $itemUnitPrice) {
                        $unitPriceReduction = $itemUnitPrice;
                    }
                }
            }
        }

        $returnedQuantity = $unitPriceReduction == 0.0 ? (float) $item['quantity'] : 0.0;

        switch ($item['typeId']) {
            case 1: // Variation
                $reductions[] = new RefundLineItem((string) $item['itemVariationId'], $returnedQuantity, $unitPriceReduction);
                break;
            case 4: // Promotional Coupon
                $reductions[] = new RefundLineItem('coupon-discount', $returnedQuantity, $unitPriceReduction);
                break;
            case 6: // Shipping Costs
                $reductions[] = new RefundLineItem('shipping', $returnedQuantity, $unitPriceReduction);
                break;
            case 7: // Payment Surcharge
                $reductions[] = new RefundLineItem('payment-fee', $returnedQuantity, $unitPriceReduction);
                break;
            default:
                // TODO: Handle more cases (unhandled since the legacy code never did either):
                // ITEM_BUNDLE = 2, BUNDLE_COMPONENT = 3, GIFT_CARD = 5, GIFT_WRAP = 8,
                // UNASSIGNED_VARIATION = 9, DEPOSIT = 10, ORDER = 11
                break;
        }
    }

    return $reductions;
}

$gatewayBasePath = SdkRestApi::getParam('gatewayBasePath');
$apiUserId = SdkRestApi::getParam('apiUserId');
$apiUserKey = SdkRestApi::getParam('apiUserKey');
$spaceId = (int) SdkRestApi::getParam('spaceId');

$transactionService = WalleePluginCoreBootstrap::createTransactionService($gatewayBasePath, $apiUserId, $apiUserKey, $spaceId);
$refundService = WalleePluginCoreBootstrap::createRefundService($gatewayBasePath, $apiUserId, $apiUserKey, $spaceId);

$transactionId = (int) SdkRestApi::getParam('transactionId');
$refundOrder = SdkRestApi::getParam('refundOrder');
$order = SdkRestApi::getParam('order');

$orderItemsById = [];
foreach ($order['orderItems'] as $orderItem) {
    $orderItemsById[$orderItem['id']] = $orderItem;
}

$isNet = $order['amounts'][0]['isNet'] ?? false;

$reductions = walleeGetRefundReductions($refundOrder, $orderItemsById, $isNet);
$refundAmount = round($isNet ? $refundOrder['amounts'][0]['netTotal'] : $refundOrder['amounts'][0]['grossTotal'], 2);

$context = new RefundContext(
    transactionId: $transactionId,
    amount: $refundAmount,
    // The raw gateway API has always had a merchantReference field for refunds, but the
    // legacy code never populated it — preserving that "nothing meaningful here" behavior
    // now that plugin-core requires some value.
    merchantReference: '',
    type: Type::MERCHANT_INITIATED_ONLINE,
    lineItems: new RefundLineItemCollection(...$reductions),
    // Explicit, stable external ID (not the fallback uniqid() plugin-core would generate)
    // so a retried request is recognized by the gateway as the same refund.
    externalId: (string) $refundOrder['id'],
    // walleeGetRefundReductions() only computes reductions for a subset of
    // order item types (Variation, Coupon, Shipping, Payment Surcharge - see its own
    // `default: break;`), so the reductions can legitimately sum to less than
    // $refundAmount. Without this, RefundService::createRefund() throws a Consistency
    // Error on any such gap instead of the graceful amount-only fallback this plugin
    // relies on - confirmed by reading its validateRefund() directly, which only takes
    // that fallback path when this flag is true.
    allowAmountOnlyFallback: true,
);

$refundResult = $refundService->createRefund($spaceId, $context);
$transaction = $transactionService->getTransaction($spaceId, $transactionId);

return WalleePluginCoreBootstrap::refundToArray($refundResult, $transaction);
