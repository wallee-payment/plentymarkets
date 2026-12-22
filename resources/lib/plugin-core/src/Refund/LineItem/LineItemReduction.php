<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund\LineItem;

/**
 * What a refund takes off one line item, in the form the API expects.
 *
 * Shops describe a refund with {@see RefundLineItem}; RefundService turns it into this.
 *
 * @internal
 */
final class LineItemReduction
{
    /**
     * @param string $uniqueId The unique ID of the line item.
     * @param float $quantity The number of units taken off the line.
     * @param float $unitPrice The amount taken off the price of each unit left on the line.
     */
    public function __construct(
        public readonly string $uniqueId,
        public readonly float $quantity,
        public readonly float $unitPrice,
    ) {
    }
}
