<?php

declare(strict_types=1);

namespace Wallee\PluginCore\LineItem;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\Exception\LineItemConsistencyException;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Settings\Settings;

/**
 * Ensures the line items add up to the shop's order total.
 *
 * Each line item is rounded to the currency, and any small difference between the
 * shop's own rounding and those rounded line items is reconciled, so the customer is
 * charged exactly the order total. It also handles edge cases like negative transaction totals caused by
 * aggressive discounting.
 */
#[LogContext(domain: 'transaction', subdomain: 'checkout')]
class LineItemConsistencyService
{
    use DomainLoggerTrait;
    private const ADJUSTMENT_NAME = 'Rounding Adjustment';
    private const ADJUSTMENT_SKU = 'rounding-adjustment';

    /**
     * @param Settings $settings Configuration for line item consistency and its threshold.
     * @param LoggerInterface $logger The system logger.
     */
    public function __construct(
        private readonly Settings $settings,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Reconciles the sum of line items with the expected grand total.
     *
     * Each line item is first rounded to the currency, since the customer is charged
     * the sum of those rounded line items. If a minor discrepancy is found (typically
     * due to rounding), it adds a
     * "Rounding Adjustment" line item, so the customer is charged exactly the
     * order total.
     *
     * @param LineItem[] $lineItems The original line items from the shop.
     * @param float $expectedTotal The grand total calculated by the shop.
     * @param CurrencyCode $currencyCode The currency of the transaction, used to round to its correct number of decimal places.
     * @param int|null $spaceId The unique space identifier for log tracing.
     * @param int|null $transactionId The unique transaction identifier for log tracing.
     * @return LineItemCollection The rounded line items, potentially including an adjustment.
     * @throws LineItemConsistencyException If the discrepancy is too large to fix safely.
     */
    public function ensureConsistency(
        array $lineItems,
        float $expectedTotal,
        CurrencyCode $currencyCode,
        ?int $spaceId = null,
        ?int $transactionId = null,
    ): LineItemCollection {
        $lineItems = $this->roundToCurrency($lineItems, $currencyCode);
        $expectedTotal = $currencyCode->round($expectedTotal);
        $calculatedTotal = $currencyCode->round(
            array_sum(array_map(fn (LineItem $item) => $item->amountIncludingTax, $lineItems)),
        );
        $difference = $expectedTotal - $calculatedTotal;

        // Exact Match Handling
        // If the difference is below the float epsilon, we consider it a perfect match.
        if (abs($difference) < 0.000001) {
            return new LineItemCollection(...$lineItems);
        }

        // Feature Toggle Check
        // Some integrations may prefer a hard failure over automatic adjustments.
        if (!$this->settings->isLineItemConsistencyEnabled()) {
            $this->logger->warning(
                "Line item discrepancy detected but consistency enforcement is DISABLED. Aborting: the customer would be charged a different amount than the order total.",
                [
                    'expectedAmount' => $expectedTotal,
                    'calculatedAmount' => $calculatedTotal,
                    'difference' => $currencyCode->round($difference),
                    'spaceId' => $spaceId,
                    'transactionId' => $transactionId,
                ],
            );
            throw new LineItemConsistencyException(
                "Mismatch found ($difference) but auto-correction is DISABLED.",
                new LocalizedString('Line item discrepancy detected but auto-correction is disabled.'),
            );
        }

        // Safety Threshold Validation
        // We limit automatic adjustments to a few minor units of the currency (10 by
        // default: 0.10 EUR, 10 JPY, 0.010 BHD). A larger difference usually indicates a
        // genuine calculation bug rather than a rounding issue. Both sides are compared as
        // whole minor units, so a gap exactly at the cap is allowed.
        $decimals = $currencyCode->decimals();
        $maxMinorUnits = $this->settings->getLineItemConsistencyMaxMinorUnits();
        $differenceMinorUnits = (int) round(abs($difference) * (10 ** $decimals));
        if ($differenceMinorUnits > $maxMinorUnits) {
            $threshold = number_format($maxMinorUnits / (10 ** $decimals), $decimals, '.', '');
            $roundedDifference = number_format($currencyCode->round($difference), $decimals, '.', '');
            $this->logger->error("Rounding difference exceeds safety threshold; aborting.", [
                'difference' => $currencyCode->round($difference),
                'threshold' => (float) $threshold,
                'currency' => $currencyCode->value,
            ]);
            throw new LineItemConsistencyException(
                "Rounding difference ({$roundedDifference} {$currencyCode}) exceeds safety threshold ({$threshold} {$currencyCode}). Aborting.",
                new LocalizedString('Rounding difference exceeds safety threshold.'),
            );
        }

        // Rounding Correction
        // We append a technical fee/discount item to bridge the gap.
        $this->logger->info(
            "Line item discrepancy detected; appending 'Rounding Adjustment' line item so the charged amount matches the order total.",
            [
                'expectedAmount' => $expectedTotal,
                'calculatedAmount' => $calculatedTotal,
                'difference' => $currencyCode->round($difference),
                'spaceId' => $spaceId,
                'transactionId' => $transactionId,
            ],
        );

        // Intentionally no tax on the adjustment item. Tax on a penny-level
        // discrepancy (e.g. $0.01) mathematically rounds to zero anyway, so
        // there is nothing meaningful to charge. What matters is that the
        // line items sum to the order total, so the customer is charged
        // exactly that. Reverse-engineering a tax rate for this adjustment
        // (especially on mixed-tax-rate orders) is fragile; sending it
        // tax-free is the safest, industry-standard approach.
        $adjustmentItem = new LineItem();
        $adjustmentItem->uniqueId = self::ADJUSTMENT_SKU;
        $adjustmentItem->sku = self::ADJUSTMENT_SKU;
        $adjustmentItem->name = self::ADJUSTMENT_NAME;
        $adjustmentItem->quantity = 1;
        $adjustmentItem->amountIncludingTax = $currencyCode->round($difference);
        $adjustmentItem->unitPriceIncludingTax = $currencyCode->round($difference);
        $adjustmentItem->type = $difference < 0 ? LineItem::TYPE_DISCOUNT : LineItem::TYPE_FEE;
        $adjustmentItem->shippingRequired = false;

        $lineItems[] = $adjustmentItem;

        return new LineItemCollection(...$lineItems);
    }

    /**
     * Sanitizes discounts to prevent negative transaction totals.
     *
     * Most payment gateways reject transactions with a total < 0. If a shop applies
     * discounts that exceed the product value, this method proportionally caps the
     * discount amounts to bring the total exactly to zero. The capped amounts are
     * rounded to the currency, since the API rejects an amount with more decimals
     * than the currency has.
     *
     * @param LineItem[] $lineItems Original line items.
     * @param CurrencyCode $currencyCode The currency the capped amounts are rounded to.
     * @return LineItemCollection Sanitized items with capped discounts.
     */
    public function sanitizeNegativeLineItems(array $lineItems, CurrencyCode $currencyCode): LineItemCollection
    {
        $totalSum = 0.0;
        $discountSum = 0.0;

        foreach ($lineItems as $item) {
            $totalSum += $item->amountIncludingTax;
            if ($item->type === LineItem::TYPE_DISCOUNT && $item->amountIncludingTax < 0) {
                $discountSum += $item->amountIncludingTax;
            }
        }

        // Pre-condition: Is the total actually negative?
        if ($totalSum >= -0.00000001) {
            return new LineItemCollection(...$lineItems);
        }

        // Pre-condition: Are there any discounts to adjust?
        if (abs($discountSum) < 0.00000001) {
            return new LineItemCollection(...$lineItems);
        }

        $this->logger->warning("Transaction total was negative. Auto-capped discounts to equal product value.");

        // Harmonic Adjustment Factor
        // We calculate a multiplier to reduce all negative discounts proportionally
        // until the total sum reaches zero.
        // Formula: NewDiscountSum = -(TotalSum - DiscountSum)
        $targetDiscount = $currencyCode->round($discountSum - $totalSum);
        $factor = $targetDiscount / $discountSum;

        $sanitizedItems = [];
        $cappedSum = 0.0;
        $largest = null;
        foreach ($lineItems as $item) {
            $cloned = clone $item;
            if ($cloned->type === LineItem::TYPE_DISCOUNT && $cloned->amountIncludingTax < 0) {
                if ($largest === null || $item->amountIncludingTax < $largest['original']) {
                    $largest = ['item' => $cloned, 'original' => $item->amountIncludingTax];
                }
                $cloned->amountIncludingTax = $currencyCode->round($cloned->amountIncludingTax * $factor);
                $cappedSum += $cloned->amountIncludingTax;
            }
            $sanitizedItems[] = $cloned;
        }

        // Rounding each discount can leave the total a minor unit off zero. The
        // largest discount absorbs that difference.
        if ($largest !== null) {
            $largest['item']->amountIncludingTax = $currencyCode->round(
                $largest['item']->amountIncludingTax + $targetDiscount - $cappedSum,
            );
        }

        return new LineItemCollection(...$sanitizedItems);
    }

    /**
     * Rounds each line item's amount and discount to the currency's decimal places,
     * since the API rejects an amount with more decimals than the currency has.
     *
     * @param LineItem[] $lineItems
     * @param CurrencyCode $currencyCode The currency the amounts are rounded to.
     * @return LineItem[] Rounded copies, so the shop's own line items stay unchanged.
     */
    private function roundToCurrency(array $lineItems, CurrencyCode $currencyCode): array
    {
        $rounded = [];
        foreach ($lineItems as $item) {
            $copy = clone $item;
            $copy->amountIncludingTax = $currencyCode->round($item->amountIncludingTax);
            if ($item->discountIncludingTax !== null) {
                $copy->discountIncludingTax = $currencyCode->round($item->discountIncludingTax);
            }
            $rounded[] = $copy;
        }

        return $rounded;
    }
}
