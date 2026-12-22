<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\LineItem\LineItemReduction;
use Wallee\PluginCore\Refund\LineItem\LineItemReductionCollection;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Tax\Tax;

/**
 * Turns the lines of a refund into the line item reductions the API expects.
 *
 * Shops use {@see RefundService::calculateRefundAmount()} and {@see RefundService::createRefund()}.
 *
 * @internal
 */
final class RefundCalculator
{
    /**
     * The decimals the API keeps of a unit price.
     */
    private const UNIT_PRICE_DECIMALS = 8;

    /**
     * @var array<string, float> What is left on each line item, by unique ID. Lowered line by
     *      line, so the discount shares of one refund add up.
     */
    private array $amountsLeft = [];

    /**
     * @param LineItemCollection $lineItems The line items left to refund.
     * @param CurrencyCode $currencyCode The transaction's currency.
     * @param int $transactionId The transaction ID, for error messages.
     */
    public function __construct(
        private readonly LineItemCollection $lineItems,
        private readonly CurrencyCode $currencyCode,
        private readonly int $transactionId,
    ) {
    }

    /**
     * Moves a rounding difference into the discount shares.
     *
     * The shop may round a discount differently. Each share can change by one smallest unit of
     * the currency, so the returned units are still recorded; a larger difference stays.
     *
     * @param array<string, float> $shares The shares, by the discount line's unique ID.
     * @param float $difference The shop's amount less the price paid for the units.
     * @return array<string, float>
     */
    private function absorbRounding(array $shares, float $difference): array
    {
        $smallestUnit = 10 ** -$this->currencyCode->decimals();
        foreach ($shares as $discountId => $share) {
            $adjusted = $this->round($share + max(-$smallestUnit, min($smallestUnit, $difference)));
            // A share gives nothing back by itself, and takes no more than is left of the discount.
            if ($adjusted <= 0.0 && $adjusted >= $this->round($this->amountsLeft[$discountId])) {
                $shares[$discountId] = $adjusted;
                $difference = $this->round($difference - ($adjusted - $share));
            }
        }

        return $shares;
    }

    /**
     * Rejects a refund line that asks for more than is left on its line item.
     *
     * @throws InvalidRefundException
     */
    private function assertFits(RefundLineItem $refundItem, LineItem $lineItem): void
    {
        $uniqueId = $lineItem->uniqueId;
        $quantity = $refundItem->returnedQuantity;
        if ($quantity < 0.0) {
            throw new InvalidRefundException(
                "Refund quantity $quantity for item '$uniqueId' in transaction {$this->transactionId} cannot be negative.",
                new LocalizedString("Refund quantity cannot be negative."),
            );
        }
        if ($quantity > $lineItem->quantity) {
            throw new InvalidRefundException(
                "Refund quantity $quantity for item '$uniqueId' exceeds remaining quantity {$lineItem->quantity} in transaction {$this->transactionId}.",
                new LocalizedString("Refund quantity exceeds remaining quantity."),
            );
        }

        $amount = $this->round($refundItem->amount ?? 0.0);
        $amountLeft = $this->round($lineItem->amountIncludingTax);
        if (abs($amount) > abs($amountLeft)) {
            throw new InvalidRefundException(
                sprintf(
                    "Refund amount %s for item '%s' exceeds remaining item amount %s in transaction %d.",
                    $this->currencyCode->format($amount),
                    $uniqueId,
                    $this->currencyCode->format($amountLeft),
                    $this->transactionId,
                ),
                new LocalizedString("Refund amount exceeds remaining item amount."),
            );
        }
        if ($amount * $amountLeft < 0.0) {
            throw new InvalidRefundException(
                sprintf(
                    "Refund amount %s for item '%s' must have the same sign as the remaining item amount %s in transaction %d.",
                    $this->currencyCode->format($amount),
                    $uniqueId,
                    $this->currencyCode->format($amountLeft),
                    $this->transactionId,
                ),
                new LocalizedString("The refund amount must have the same sign as the line item's amount."),
            );
        }
    }

    /**
     * Rejects a refund that gives nothing back, or more than is left after discounts.
     *
     * @param float $amount The total of the refund's line items.
     * @throws InvalidRefundException
     */
    public function assertRefundable(float $amount): void
    {
        if ($amount <= 0.0) {
            throw new InvalidRefundException(
                sprintf(
                    "The line item reductions add up to %s for transaction %d; a refund must be greater than zero.",
                    $this->currencyCode->format($amount),
                    $this->transactionId,
                ),
                new LocalizedString("The line item reductions must add up to more than zero."),
            );
        }

        $totalLeft = $this->round($this->lineItems->getTotalIncludingTax($this->currencyCode) - $amount);
        if ($totalLeft < 0.0) {
            throw new InvalidRefundException(
                sprintf(
                    "The refund would leave a negative total of %s on transaction %d: it gives back more than was paid after discounts.",
                    $this->currencyCode->format($totalLeft),
                    $this->transactionId,
                ),
                new LocalizedString("The refund gives back more than was paid after discounts."),
            );
        }
    }

    /**
     * Returns the total of the reductions, as the API calculates it.
     *
     * A unit taken off is worth its share of the line's current total, rounded once to the
     * currency; a unit price reduction applies to each unit left:
     *
     *     round(amountIncludingTax × quantity off ÷ quantity)
     *         + round(unit price off × (quantity − quantity off))
     */
    public function calculateAmount(LineItemReductionCollection $reductions): float
    {
        $total = 0.0;
        foreach ($reductions as $reduction) {
            $lineItem = $this->findLineItem($reduction->uniqueId);
            $total += $this->unitsWorth($lineItem, $reduction->quantity)
                + $this->round($reduction->unitPrice * ($lineItem->quantity - $reduction->quantity));
        }

        return $this->round($total);
    }

    /**
     * Returns the line item reductions for the lines of a refund.
     *
     * @throws InvalidRefundException If a line asks for more than is left on its line item.
     */
    public function calculateReductions(RefundLineItemCollection $refundItems): LineItemReductionCollection
    {
        $this->amountsLeft = [];
        foreach ($this->lineItems as $lineItem) {
            $this->amountsLeft[$lineItem->uniqueId] = $this->round($lineItem->amountIncludingTax);
        }
        $requestedIds = array_map(static fn (RefundLineItem $item): string => $item->uniqueId, $refundItems->all());
        if (count(array_unique($requestedIds)) < count($requestedIds)) {
            throw new InvalidRefundException(
                "A refund for transaction {$this->transactionId} names the same line item twice.",
                new LocalizedString("A refund can name each line item only once."),
            );
        }

        // A discount line the shop names itself is refunded as the shop says.
        $discounts = array_filter(
            $this->lineItems->all(),
            static fn (LineItem $item): bool => $item->type === LineItem::TYPE_DISCOUNT
                && $item->quantity != 0.0
                && !in_array($item->uniqueId, $requestedIds, true),
        );

        $reductions = [];
        foreach ($refundItems as $refundItem) {
            $lineItem = $this->findLineItem($refundItem->uniqueId);
            $this->assertFits($refundItem, $lineItem);

            $unitsWorth = $this->unitsWorth($lineItem, $refundItem->returnedQuantity);
            $shares = $this->discountShares($lineItem, $unitsWorth, $discounts);
            $unitsPaid = $this->round($unitsWorth + array_sum($shares));
            $amount = $this->round($refundItem->amount ?? $unitsPaid);
            $shares = $this->absorbRounding($shares, $amount - $unitsPaid);

            if ($refundItem->returnedQuantity > 0.0 && $amount === $this->round($unitsWorth + array_sum($shares))) {
                $reductions[] = new LineItemReduction($lineItem->uniqueId, $refundItem->returnedQuantity, 0.0);
                $this->amountsLeft[$lineItem->uniqueId] -= $unitsWorth;
                foreach ($shares as $discountId => $share) {
                    $this->amountsLeft[$discountId] -= $share;
                }
            } else {
                $reductions[] = $this->reduceByAmount($lineItem, $refundItem->returnedQuantity, $amount, $unitsWorth);
                $this->amountsLeft[$lineItem->uniqueId] -= $amount;
            }
        }
        foreach ($discounts as $discount) {
            $share = $this->round($discount->amountIncludingTax - $this->amountsLeft[$discount->uniqueId]);
            $reductions[] = $share === $this->round($discount->amountIncludingTax)
                ? new LineItemReduction($discount->uniqueId, $discount->quantity, 0.0)
                : new LineItemReduction($discount->uniqueId, 0.0, $this->perUnit($share, $discount->quantity));
        }

        return new LineItemReductionCollection(...array_filter(
            $reductions,
            static fn (LineItemReduction $reduction): bool => $reduction->quantity != 0.0 || $reduction->unitPrice != 0.0,
        ));
    }

    /**
     * Returns the products a discount line applies to: those with the same tax rates, as
     * {@see LineItemCollection::spreadDiscount()} makes them, or every product when none has them.
     *
     * @return LineItem[]
     */
    private function discountedProducts(LineItem $discount): array
    {
        $products = array_filter(
            $this->lineItems->all(),
            static fn (LineItem $item): bool => $item->type === LineItem::TYPE_PRODUCT,
        );
        $sameRates = array_filter(
            $products,
            static fn (LineItem $item): bool => self::taxRates($item) === self::taxRates($discount),
        );

        return $sameRates === [] ? $products : $sameRates;
    }

    /**
     * Returns the share of each discount line that belongs to the returned units of a product.
     *
     * The share is what the units are worth out of the discounted products still left, so the
     * last product refunded takes exactly what is left of the discount. All shares together
     * are never larger than the units are worth.
     *
     * @param LineItem[] $discounts
     * @return array<string, float> The shares, as negative amounts, by the discount line's unique ID.
     */
    private function discountShares(LineItem $product, float $unitsWorth, array $discounts): array
    {
        $shares = [];
        $unitsLeft = $unitsWorth;
        foreach ($discounts as $discount) {
            $products = $this->discountedProducts($discount);
            if ($unitsLeft <= 0.0 || !in_array($product, $products, true)) {
                continue;
            }

            $productsLeft = 0.0;
            foreach ($products as $item) {
                $productsLeft += max(0.0, $this->amountsLeft[$item->uniqueId]);
            }
            if ($productsLeft <= 0.0) {
                continue;
            }

            $share = $this->amountsLeft[$discount->uniqueId] * min(1.0, $unitsWorth / $productsLeft);
            $share = max(-$unitsLeft, $this->round($share));
            $shares[$discount->uniqueId] = $share;
            $unitsLeft = $this->round($unitsLeft + $share);
        }

        return $shares;
    }

    /**
     * @throws InvalidRefundException If the line item is not left on the transaction.
     */
    private function findLineItem(string $uniqueId): LineItem
    {
        foreach ($this->lineItems as $lineItem) {
            if ($lineItem->uniqueId === $uniqueId) {
                return $lineItem;
            }
        }

        throw new InvalidRefundException(
            "Line item with Unique ID '$uniqueId' not found in the remaining line items of transaction {$this->transactionId}.",
            new LocalizedString("Line item with Unique ID '$uniqueId' not found in the remaining line items."),
        );
    }

    private function perUnit(float $amount, float $quantity): float
    {
        return round($amount / $quantity, self::UNIT_PRICE_DECIMALS);
    }

    /**
     * Takes an exact amount off a line item.
     *
     * When the amount covers the returned units, they are taken off and the rest lowers the
     * price of the units kept. When it doesn't, the API has no way to record the units for
     * less than their price, so the whole amount lowers the price of every unit.
     */
    private function reduceByAmount(
        LineItem $lineItem,
        float $returnedQuantity,
        float $amount,
        float $unitsWorth,
    ): LineItemReduction {
        if ($amount == 0.0) {
            return new LineItemReduction($lineItem->uniqueId, 0.0, 0.0);
        }
        if (abs($amount) < abs($unitsWorth)) {
            $returnedQuantity = 0.0;
            $unitsWorth = 0.0;
        }

        $keptQuantity = $lineItem->quantity - $returnedQuantity;
        if ($keptQuantity == 0.0) {
            return new LineItemReduction($lineItem->uniqueId, $returnedQuantity, 0.0);
        }

        // Rounding the units can leave a fraction of a cent too much for the units kept,
        // and the API accepts no reduction above the unit price.
        $reduction = $this->perUnit($amount - $unitsWorth, $keptQuantity);
        $unitPrice = $this->perUnit($lineItem->amountIncludingTax, $lineItem->quantity);
        if (abs($reduction) > abs($unitPrice)) {
            $reduction = $unitPrice;
        }

        return new LineItemReduction($lineItem->uniqueId, $returnedQuantity, $reduction);
    }

    private function round(float $amount): float
    {
        return $this->currencyCode->round($amount);
    }

    /**
     * The tax rates of a line item. Titles are left out: shops may name the same tax differently
     * on a product and on a discount.
     *
     * @return list<string>
     */
    private static function taxRates(LineItem $lineItem): array
    {
        $rates = array_map(static fn (Tax $tax): string => number_format($tax->rate, 4, '.', ''), $lineItem->getTaxes());
        sort($rates);

        return $rates;
    }

    /**
     * Returns what units of a line item are worth: their share of its current total.
     */
    private function unitsWorth(LineItem $lineItem, float $quantity): float
    {
        return $lineItem->quantity == 0.0
            ? 0.0
            : $this->round($this->perUnit($lineItem->amountIncludingTax * $quantity, $lineItem->quantity));
    }
}
