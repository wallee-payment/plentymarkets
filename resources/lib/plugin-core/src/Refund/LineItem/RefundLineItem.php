<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund\LineItem;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * A line of a refund: which line item, how many units come back and what the customer gets.
 */
final class RefundLineItem
{
    use JsonStringableTrait;

    /**
     * @param string $uniqueId The unique ID of the line item, as returned by
     *        {@see \Wallee\PluginCore\Refund\RefundService::getRefundableLineItems()}.
     * @param float $returnedQuantity The number of units the customer returns; 0 when they keep them all.
     * @param float|null $amount What the customer gets back for this line in total, including tax and
     *        after discounts. Leave it null to refund the returned units at the price paid: their price
     *        less their share of the discounts. On a discount line, the amount is negative.
     */
    public function __construct(
        public readonly string $uniqueId,
        public readonly float $returnedQuantity = 0.0,
        public readonly ?float $amount = null,
    ) {
    }
}
