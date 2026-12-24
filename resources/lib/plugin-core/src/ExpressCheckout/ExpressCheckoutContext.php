<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * The standardized input required to create an Express Checkout session.
 *
 * Populated by the shop plugin from the current cart, in the same context-driven style as
 * {@see \Wallee\PluginCore\Transaction\TransactionContext}: fill in the fields, hand
 * the object over, and let PluginCore decide what the API needs.
 *
 * The two URLs here are **base** URLs — the shop's own routes, without any session identifier.
 * Session creation appends the generated `sessionUuid` to them, because the shop is not in a
 * position to supply that value: it does not exist until the session is created, and the whole
 * point of generating it inside PluginCore is that no shop plugin can substitute a guessable one.
 *
 * The cart placed here is the *starting* cart. Once the session exists the Portal owns its line
 * items, and a delivery option chosen in the wallet will add a shipping line this context never
 * had. Do not keep this object around to reconcile against later — see {@see ExpectedContext}.
 */
class ExpressCheckoutContext
{
    use JsonStringableTrait;

    public function __construct()
    {
        $this->lineItems = new LineItemCollection();
    }

    // --- Identity ---

    /**
     * The ID of the space the session is created in.
     */
    public int $spaceId;

    // --- Settings ---

    /**
     * The currency the session is denominated in. Shipping options quoted during the callback
     * must use this same currency.
     */
    public CurrencyCode $currencyCode;

    /**
     * The environment the session's payment is authorized in. Defaults to production; a space
     * configured in test mode only accepts test payments, so no real charge can result from it.
     */
    public AuthorizationEnvironment $authorizationEnvironment = AuthorizationEnvironment::PRODUCTION;

    // --- Routing ---

    /**
     * The shop's route the customer returns to after approving payment in the wallet, without a
     * session identifier — session creation appends the generated `sessionUuid` to it.
     *
     * The route it points at must be prepared for the customer to arrive twice: browsers refresh
     * and go back. Resolve the UUID to an order first and, when one already exists, send the
     * customer to it rather than processing the approval again.
     */
    public Url $merchantRedirectBaseUrl;

    /**
     * The shop's shipping-callback route, without a session identifier — session creation appends
     * the generated `sessionUuid` to it.
     *
     * The route it points at is public, unauthenticated, and called repeatedly while a customer
     * edits their address. Rate-limit it and keep everything behind it free of side effects.
     */
    public Url $shippingCallbackBaseUrl;

    // --- Data ---

    /**
     * The cart the session starts from.
     *
     * Shipping is deliberately absent at this stage: the customer has not chosen an address yet,
     * so there is nothing to quote. It arrives later, from the wallet, as a line the Portal adds.
     */
    public LineItemCollection $lineItems;
}
