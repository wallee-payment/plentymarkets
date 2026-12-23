<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping;

/**
 * The shop plugin's answer to a shipping callback: either the options it can offer, or one business
 * decline explaining why it can offer none.
 *
 * **This DTO is the data-privacy boundary of the callback surface.** The callback response leaves
 * the shop for the Portal and is relayed into a wallet sheet rendered on the customer's device, so
 * anything reachable from here is effectively public. It therefore has no order fields, no
 * customer fields and no cart fields, and it never gains any: the endpoint cannot leak what the
 * response type is incapable of carrying. Adding such a field is not a small convenience — it is
 * the leak itself.
 *
 * The two outcomes are constructed through named factories rather than a public constructor, so a
 * result is always exactly one of them. A response that carried options *and* a decline would
 * leave the wallet to guess which the merchant meant.
 *
 * A decline is an ordinary answer that the shop plugin's controller emits with **HTTP 200**,
 * letting the wallet show a graceful message; only technical failures produce 4xx or 5xx.
 */
final readonly class ShippingOptionsResult implements \JsonSerializable
{
    /**
     * @param ShippingOptionCollection $shippingOptions The offered options; empty on a decline.
     * @param ShippingError|null $error The decline, or null when options were offered.
     */
    private function __construct(
        public ShippingOptionCollection $shippingOptions,
        public ?ShippingError $error = null,
    ) {
    }

    /**
     * Answers with the options the shop can offer for the address in the request.
     *
     * Passing no options at all is rejected: a successful answer must offer at least one, and an
     * empty list without an error tells the customer nothing. Use {@see declined()} with the
     * appropriate {@see ErrorCode} instead.
     *
     * @param ShippingOption ...$options The options to offer, in the order they should appear in
     *        the wallet sheet. At most one may be flagged as selected.
     * @return self A result carrying the offered options.
     * @throws \InvalidArgumentException If no options are given, or if more than one is flagged as
     *         selected.
     */
    public static function withOptions(ShippingOption ...$options): self
    {
        if ($options === []) {
            throw new \InvalidArgumentException(
                'A shipping options result must offer at least one option; use declined() to report that none are available.',
            );
        }

        $selectedCount = 0;

        foreach ($options as $option) {
            if ($option->selected) {
                ++$selectedCount;
            }
        }

        if ($selectedCount > 1) {
            throw new \InvalidArgumentException('At most one shipping option may be flagged as selected.');
        }

        return new self(new ShippingOptionCollection(...$options));
    }

    /**
     * Answers that the shop cannot offer any option, and says why in wallet-neutral terms.
     *
     * @param ErrorCode $code The decline code. Choose the most specific one.
     * @param string $message The explanation shown to the customer in the wallet, where the
     *        wallet supports it. Keep order identifiers and internal rule names out of it.
     * @return self A result carrying the decline and no options.
     * @throws \InvalidArgumentException If the message is blank.
     */
    public static function declined(ErrorCode $code, string $message): self
    {
        return new self(new ShippingOptionCollection(), new ShippingError($code, $message));
    }

    /**
     * Whether this result is a business decline rather than a set of options.
     *
     * @return bool True when the shop declined to quote.
     */
    public function isDeclined(): bool
    {
        return $this->error !== null;
    }

    /**
     * @return array{shippingOptions: list<ShippingOption>, error: ShippingError|null} The payload
     *         the callback responds with: the options and a null error, or an empty option list
     *         and the decline.
     */
    public function jsonSerialize(): array
    {
        return [
            'shippingOptions' => $this->shippingOptions->all(),
            'error' => $this->error,
        ];
    }
}
