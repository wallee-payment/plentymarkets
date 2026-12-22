<?php

declare(strict_types=1);

namespace Wallee\PluginCore\GlobalData\Currency;

/**
 * The ISO 4217 code of a currency, such as 'CHF', and how amounts in it are rounded.
 *
 * Every currency works without registering anything: pass the code your shop has on the
 * order. Most currencies use 2 decimals, but some (e.g. JPY, KRW) have none and others
 * (e.g. BHD, KWD) use 3.
 *
 * For the name and number of a currency, see {@see Currency}.
 */
final readonly class CurrencyCode implements \JsonSerializable
{
    /**
     * The number of decimals of every currency not listed below.
     */
    private const DEFAULT_DECIMALS = 2;

    private const THREE_DECIMAL_CURRENCIES = [
        'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND',
    ];

    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /**
     * @var string The code, in capitals.
     */
    public string $value;

    /**
     * @param string $value The 3-letter ISO 4217 code, in capitals or not.
     * @throws \InvalidArgumentException If it is not made of 3 letters.
     */
    public function __construct(string $value)
    {
        if (preg_match('/^[A-Za-z]{3}$/D', $value) !== 1) {
            throw new \InvalidArgumentException("A currency code must be 3 letters, such as 'CHF'. Got: '$value'.");
        }

        $this->value = strtoupper($value);
    }

    /**
     * Whether two amounts are equal at the currency's precision.
     *
     * Use it instead of `==`: it ignores differences below the currency's smallest unit,
     * such as 19.999999999998 and 20.0.
     */
    public function areAmountsEqual(float $amount1, float $amount2): bool
    {
        return abs($this->round($amount1) - $this->round($amount2)) < 0.000001;
    }

    /**
     * Returns the number of decimals the currency uses.
     */
    public function decimals(): int
    {
        return match (true) {
            in_array($this->value, self::ZERO_DECIMAL_CURRENCIES, true) => 0,
            in_array($this->value, self::THREE_DECIMAL_CURRENCIES, true) => 3,
            default => self::DEFAULT_DECIMALS,
        };
    }

    /**
     * Whether both are the same currency. Use it instead of `===`.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * Formats an amount with the currency's number of decimals, such as '1234.50'.
     *
     * Meant for logs and error messages, not for customers: the decimal separator is always
     * '.', and there is no thousands separator or currency symbol.
     */
    public function format(float $amount): string
    {
        return number_format($amount, $this->decimals(), '.', '');
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }

    /**
     * Rounds an amount to the currency's number of decimals.
     */
    public function round(float $amount): float
    {
        return round($amount, $this->decimals());
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
