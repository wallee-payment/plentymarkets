<?php

declare(strict_types=1);

namespace Wallee\PluginCore\GlobalData\Currency;

use Wallee\PluginCore\SharedKernel\AbstractCollection;

/**
 * Strictly typed, iterable collection of {@see Currency} entities.
 *
 * @extends AbstractCollection<Currency>
 */
final class CurrencyCollection extends AbstractCollection
{
    public function __construct(Currency ...$items)
    {
        $this->items = array_values($items);
    }

    /**
     * Finds the currency with the given ISO 4217 currency code.
     *
     * @param CurrencyCode $currencyCode The currency code to look up.
     * @return Currency|null The matching currency, or null when this collection has none.
     */
    public function findByCurrencyCode(CurrencyCode $currencyCode): ?Currency
    {
        foreach ($this->items as $currency) {
            if ($currency->currencyCode->equals($currencyCode)) {
                return $currency;
            }
        }

        return null;
    }
}
