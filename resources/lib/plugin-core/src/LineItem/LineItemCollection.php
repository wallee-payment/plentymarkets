<?php

declare(strict_types=1);

namespace Wallee\PluginCore\LineItem;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\Exception\MissingUniqueIdException;
use Wallee\PluginCore\SharedKernel\AbstractCollection;

/**
 * Strictly typed, iterable collection of {@see LineItem} entities.
 *
 * @extends AbstractCollection<LineItem>
 */
final class LineItemCollection extends AbstractCollection
{
    /**
     * The longest unique ID the API accepts, in characters.
     */
    public const MAX_UNIQUE_ID_LENGTH = 200;

    public function __construct(LineItem ...$items)
    {
        $this->items = array_values($items);
    }

    public function first(): ?LineItem
    {
        return $this->items[0] ?? null;
    }

    /**
     * Formats a tax rate without trailing zeros, such as "8.1" or "20".
     */
    private static function formatRate(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');
    }

    /**
     * Returns the sum of the line items, discounts included, at the currency's precision.
     *
     * @param CurrencyCode $currencyCode The currency of the amounts.
     */
    public function getTotalIncludingTax(CurrencyCode $currencyCode): float
    {
        $total = 0.0;
        foreach ($this->items as $item) {
            $total += $item->amountIncludingTax;
        }

        return $currencyCode->round($total);
    }

    /**
     * Returns the first ID made of the base and a numeric suffix that no line item uses.
     *
     * @param string $base The ID used more than once.
     * @param array<string, true> $taken The IDs already in use.
     */
    private static function nextFreeId(string $base, array $taken): string
    {
        for ($number = 2; ; $number++) {
            $suffix = '-' . $number;
            $id = mb_substr($base, 0, self::MAX_UNIQUE_ID_LENGTH - mb_strlen($suffix)) . $suffix;
            if (!isset($taken[$id])) {
                return $id;
            }
        }
    }

    /**
     * Returns the discount lines for a discount on these line items, one per tax rate.
     *
     * A discount on the whole cart has no tax rate of its own. Split this way, each part
     * carries the taxes of the line items it reduces, in proportion to their amounts, so
     * the tax on the transaction stays correct. Call it on the line items the discount
     * applies to, usually the products.
     *
     * Line items with the same taxes form one part; line items without taxes form a
     * tax-free part. A part whose line items add up to zero or less, such as an earlier
     * discount, gets no share. Each part is rounded to the currency's precision and any rounding
     * difference goes to the largest part, so the discount lines always add up to the
     * discount exactly. All discount lines get the given unique ID; when they are sent,
     * the second and later ones get a suffix (see {@see withUniqueIds()}).
     *
     * @param string $uniqueId The discount's unique ID, such as the coupon code.
     * @param string $name The discount's name; with more than one part, each line's name
     *        adds its tax rates, such as "Coupon SUMMER (8.1% tax)".
     * @param float $amountIncludingTax The discount, as a positive amount.
     * @param CurrencyCode $currencyCode The currency of the amounts.
     * @return self The discount lines, with negative amounts; empty when the discount is
     *         zero or no part adds up to more than zero.
     * @throws \InvalidArgumentException If the discount is negative.
     */
    public function spreadDiscount(string $uniqueId, string $name, float $amountIncludingTax, CurrencyCode $currencyCode): self
    {
        if ($amountIncludingTax < 0) {
            throw new \InvalidArgumentException('The discount must be a positive amount.');
        }

        /** @var array<string, array{taxes: list<\Wallee\PluginCore\Tax\Tax>, base: float}> $parts */
        $parts = [];
        foreach ($this->items as $item) {
            $taxes = $item->getTaxes();
            $key = self::taxKey($taxes);
            $parts[$key] ??= ['taxes' => $taxes, 'base' => 0.0];
            $parts[$key]['base'] += $item->amountIncludingTax;
        }
        // A part whose line items add up to zero or less has nothing to discount.
        $parts = array_filter($parts, static fn (array $part): bool => $part['base'] > 0);
        $base = array_sum(array_column($parts, 'base'));
        $discount = $currencyCode->round($amountIncludingTax);
        if ($discount === 0.0 || $parts === []) {
            return new self();
        }

        $amounts = [];
        $largest = array_key_first($parts);
        foreach ($parts as $key => $part) {
            $amounts[$key] = $currencyCode->round($discount * $part['base'] / $base);
            if ($part['base'] > $parts[$largest]['base']) {
                $largest = $key;
            }
        }
        $amounts[$largest] = $currencyCode->round($amounts[$largest] + $discount - array_sum($amounts));

        $lines = [];
        foreach ($parts as $key => $part) {
            $line = new LineItem();
            $line->uniqueId = $uniqueId;
            $line->sku = $uniqueId;
            $line->name = count($parts) > 1 ? $name . ' (' . self::taxLabel($part['taxes']) . ')' : $name;
            $line->quantity = 1;
            $line->amountIncludingTax = -$amounts[$key];
            $line->unitPriceIncludingTax = -$amounts[$key];
            $line->type = LineItem::TYPE_DISCOUNT;
            $line->shippingRequired = false;
            foreach ($part['taxes'] as $tax) {
                $line->addTax($tax);
            }
            $lines[] = $line;
        }

        return new self(...$lines);
    }

    /**
     * Identifies a set of taxes, whatever their order.
     *
     * @param list<\Wallee\PluginCore\Tax\Tax> $taxes
     */
    private static function taxKey(array $taxes): string
    {
        $keys = array_map(static fn ($tax): string => $tax->title . '|' . self::formatRate($tax->rate), $taxes);
        sort($keys);

        return implode(';', $keys);
    }

    /**
     * Describes a set of taxes for a discount line's name, such as "8.1% tax" or "no tax".
     *
     * @param list<\Wallee\PluginCore\Tax\Tax> $taxes
     */
    private static function taxLabel(array $taxes): string
    {
        if ($taxes === []) {
            return 'no tax';
        }

        return implode(' + ', array_map(static fn ($tax): string => self::formatRate($tax->rate) . '%', $taxes)) . ' tax';
    }

    /**
     * Returns the line items with each amount and discount rounded to the currency's precision.
     *
     * The API rejects an amount with more decimals than the currency has: CHF 10.005 is sent
     * as 10.01 and JPY 1500.4 as 1500. The customer is charged the sum of the rounded line
     * items, which can differ from the sum of the unrounded ones by a few minor units.
     *
     * Line items are copied; the line items passed in are not modified.
     *
     * @param CurrencyCode $currencyCode The currency the amounts are rounded to.
     * @return self The rounded line items, in the same order.
     */
    public function roundedTo(CurrencyCode $currencyCode): self
    {
        $rounded = [];
        foreach ($this->items as $item) {
            $copy = clone $item;
            $copy->amountIncludingTax = $currencyCode->round($item->amountIncludingTax);
            if ($item->discountIncludingTax !== null) {
                $copy->discountIncludingTax = $currencyCode->round($item->discountIncludingTax);
            }
            $rounded[] = $copy;
        }

        return new self(...$rounded);
    }

    /**
     * Returns the line items with unique IDs the API accepts.
     *
     * The API rejects a transaction in which two line items share a unique ID, and one
     * longer than {@see MAX_UNIQUE_ID_LENGTH} characters. An ID too long is shortened.
     * The first line item with an ID keeps it; each later one with the same ID gets a
     * suffix: `-2`, `-3` and so on, skipping IDs other line items already use. IDs that
     * differ only in case are different IDs to the API and are kept.
     *
     * The same line items in the same order always get the same IDs, so an update
     * matches what was created. Line items whose ID changes are copied; the line items
     * passed in are not modified.
     *
     * @return self The line items, in the same order, with unique IDs.
     * @throws MissingUniqueIdException If a line item has no unique ID.
     */
    public function withUniqueIds(): self
    {
        $ids = [];
        foreach ($this->items as $index => $item) {
            $id = isset($item->uniqueId) ? trim($item->uniqueId) : '';
            if ($id === '') {
                throw new MissingUniqueIdException($index + 1, $item->name ?? '');
            }
            $ids[$index] = mb_substr($id, 0, self::MAX_UNIQUE_ID_LENGTH);
        }

        // Every ID a line item asks for is taken up front, so a suffixed ID never
        // takes the ID of a later line item.
        $taken = array_fill_keys($ids, true);
        $claimed = [];
        $items = [];
        foreach ($this->items as $index => $item) {
            $id = $ids[$index];
            if (isset($claimed[$id])) {
                $id = self::nextFreeId($id, $taken);
                $taken[$id] = true;
            }
            $claimed[$id] = true;

            if ($id !== $item->uniqueId) {
                $item = clone $item;
                $item->uniqueId = $id;
            }
            $items[] = $item;
        }

        return new self(...$items);
    }
}
