<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;

/**
 * What the shop plugin's shipping engine is asked, once an address change has been resolved to a
 * checkout the shop knows.
 *
 * The request reaches a shop plugin's implementation only after the checkout has been validated
 * and looked up, so an implementation never has to defend against unknown or malformed checkouts —
 * that happens before any shipping logic runs.
 *
 * It speaks domain vocabulary rather than wire vocabulary: `countryCode` is the address's country,
 * and the checkout is identified by an opaque reference. Shop plugins therefore never parse a raw
 * callback payload.
 */
final readonly class ShippingOptionsRequest
{
    /**
     * @param string $checkoutReference Identifies the checkout this request belongs to, so the
     *        shop plugin can find the cart to quote for. For Express Checkout it is the session
     *        UUID's string value. Never empty.
     * @param string $currencyCode The ISO 4217 currency to quote in (e.g. 'EUR'). Every option
     *        must be in this currency.
     * @param string|null $language The ISO 639 language the customer uses (e.g. 'de'), for the
     *        option labels and a decline message. Null when the Wallee Portal sent
     *        none.
     * @param Address|null $shippingAddress The delivery address as the wallet currently has it.
     *        Wallets deliberately withhold detail until payment is approved, so expect a partial
     *        address — typically country, postcode and city, with no street and no name — and quote
     *        from what is present rather than requiring a complete address.
     * @param Address|null $billingAddress The billing address, when the wallet supplies one. It is
     *        usually absent at this stage and is rarely what shipping rules should key on.
     */
    public function __construct(
        public string $checkoutReference,
        public CurrencyCode $currencyCode,
        public ?string $language = null,
        public ?Address $shippingAddress = null,
        public ?Address $billingAddress = null,
    ) {
        if (trim($checkoutReference) === '') {
            throw new \InvalidArgumentException('The checkout reference must not be empty.');
        }
    }
}
