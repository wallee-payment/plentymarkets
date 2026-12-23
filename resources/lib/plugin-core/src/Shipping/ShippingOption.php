<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Tax\Tax;

/**
 * One delivery option offered to the customer inside the wallet sheet.
 *
 * Options are quoted by the shop plugin's shipping engine during the shipping callback, and the
 * customer picks one without ever leaving the wallet. That choice is consequential well beyond this
 * DTO: selecting an option makes the Portal rewrite the session's line items to include a
 * **shipping line that never existed in the original cart**, which is why reconciliation compares
 * against a rebuilt expected context rather than the context the session was created with.
 */
final readonly class ShippingOption implements \JsonSerializable
{
    /**
     * @param string $id The shop's own identifier for this option (e.g. 'dhl_express'). It is
     *        echoed back on the approved session as the selected option, so it must be stable
     *        enough for the shop to re-derive the option's cost from it later, during
     *        reconciliation.
     * @param string $label The short name shown in the wallet sheet (e.g. 'Express, next day').
     * @param float $amountIncludingTax The total cost of this option, tax included, in the
     *        session's currency.
     * @param CurrencyCode $currencyCode The currency the amount is expressed in. It must match the
     *        session's currency; quoting an option in another currency is a mismatch
     *        reconciliation will reject.
     * @param string|null $description An optional longer description (e.g. 'Delivered before
     *        12:00 on the next working day').
     * @param list<Tax> $taxes The taxes included in $amountIncludingTax, by title and rate (e.g.
     *        VAT at 19.0). May be empty.
     * @param bool $selected Whether this is the option chosen in the wallet. Read from an approved
     *        session; not part of the callback response.
     * @throws \InvalidArgumentException If $taxes holds anything but {@see Tax} objects.
     */
    public function __construct(
        public string $id,
        public string $label,
        public float $amountIncludingTax,
        public CurrencyCode $currencyCode,
        public ?string $description = null,
        public array $taxes = [],
        public bool $selected = false,
    ) {
        foreach ($taxes as $tax) {
            if (!$tax instanceof Tax) {
                throw new \InvalidArgumentException('Shipping option taxes must be Tax objects.');
            }
        }
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     description?: string,
     *     amountIncludingTax: float,
     *     taxes: list<array{title: string, rate: float}>,
     *     currency: string
     * } The option as it is serialized into the callback response. The description is omitted
     *   when there is none.
     */
    public function jsonSerialize(): array
    {
        $payload = [
            'id' => $this->id,
            'label' => $this->label,
        ];

        if ($this->description !== null) {
            $payload['description'] = $this->description;
        }

        $payload['amountIncludingTax'] = $this->amountIncludingTax;
        $payload['taxes'] = array_map(
            static fn (Tax $tax): array => ['title' => $tax->title, 'rate' => $tax->rate],
            $this->taxes,
        );
        $payload['currency'] = $this->currencyCode->value;

        return $payload;
    }
}
