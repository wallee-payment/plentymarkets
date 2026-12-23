<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * An Express Checkout session as the Portal reported it at read time.
 *
 * This is a read model: an immutable snapshot, never a live handle. Its contents change underneath
 * the shop as the customer edits an address or picks a delivery option inside the wallet, which is
 * exactly why an approved session is re-read immediately before it is processed rather than
 * carried forward from an earlier read.
 *
 * Two of its fields are the wallet's own contribution and have no equivalent in the shop's cart:
 * the addresses the customer chose inside the wallet — which is what the local order must be
 * created from, not whatever the shop had on file — and the selected shipping option, which the
 * Portal has already turned into a shipping line on this session.
 *
 * The session's line items are not part of it: the Wallee Portal does not return
 * them when a session is read. What it returns is the amount the session will charge, which
 * already includes the shipping line the wallet added.
 */
final readonly class ExpressCheckoutSession
{
    use JsonStringableTrait;

    /**
     * @param int $sessionId The Portal's session identifier.
     * @param int $spaceId The ID of the space the session belongs to.
     * @param State $state The session state at read time. A passive snapshot — see {@see State}.
     * @param CurrencyCode $currencyCode The currency the session is denominated in.
     * @param float $authorizationAmount What processing the session will charge, tax included:
     *        the cart the shop sent plus the shipping line the Wallee Portal added
     *        for the option chosen in the wallet. Recalculated by the Portal on every change, so
     *        compare it against a rebuilt expected context, never against the cart the session was
     *        created with.
     * @param ShippingOptionCollection $shippingOptions The options quoted for this session, with
     *        the customer's choice flagged as selected.
     * @param Address|null $shippingAddress The delivery address supplied by the wallet. Null before
     *        the customer has provided one. On an approved session this is the address the local
     *        order must be provisioned with.
     * @param Address|null $billingAddress The billing address supplied by the wallet, when it
     *        provides one separately.
     * @param int|null $transactionId The transaction minted from this session, once it has been
     *        processed. Null before processing — and, until the API exposes the reference, null
     *        after it too; the link then heals asynchronously when the webhook arrives carrying the
     *        merchant reference. This field is the single source for the transaction reference;
     *        {@see ProcessResult} deliberately has none.
     * @param array<string, string> $metaData Arbitrary key/value data attached to the session.
     * @param PersonalDetails|null $shippingPersonalDetails The person on the delivery address: name,
     *        email address and the other personal fields the wallet shared. Null when there is no
     *        delivery address; a field the wallet did not share is null. A guest order needs the
     *        email address, so check it before creating one.
     * @param CompanyDetails|null $shippingCompanyDetails The company on the delivery address. Null
     *        when there is no delivery address; a field the wallet did not share is null.
     * @param PersonalDetails|null $billingPersonalDetails The person on the billing address. Null
     *        when there is no billing address; a field the wallet did not share is null.
     * @param CompanyDetails|null $billingCompanyDetails The company on the billing address. Null
     *        when there is no billing address; a field the wallet did not share is null.
     */
    public function __construct(
        public int $sessionId,
        public int $spaceId,
        public State $state,
        public CurrencyCode $currencyCode,
        public float $authorizationAmount,
        public ShippingOptionCollection $shippingOptions,
        public ?Address $shippingAddress = null,
        public ?Address $billingAddress = null,
        public ?int $transactionId = null,
        public array $metaData = [],
        public ?PersonalDetails $shippingPersonalDetails = null,
        public ?CompanyDetails $shippingCompanyDetails = null,
        public ?PersonalDetails $billingPersonalDetails = null,
        public ?CompanyDetails $billingCompanyDetails = null,
    ) {
    }

    /**
     * The identifier of the delivery option the customer chose in the wallet.
     *
     * This is the value a rebuilt expected context must carry a shipping line for. Rebuilding from
     * the original cart without one is the single most common way to make reconciliation fail on
     * every otherwise successful checkout: the wallet added that line, so the shop's expectation
     * has to account for it.
     *
     * @return string|null The selected option's ID, or null when the customer has not chosen one
     *         yet (or the Portal reported no options at all).
     */
    public function getSelectedShippingOptionId(): ?string
    {
        return $this->shippingOptions->findSelected()?->id;
    }
}
