<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping;

use Wallee\PluginCore\Shipping\Exception\ShippingException;

/**
 * Quotes delivery options for the address a customer currently has in their wallet.
 *
 * Implemented by the shop plugin against its own shipping-rules engine. PluginCore never computes
 * shipping; it owns the contract, the session lookup and the wire format, and nothing else.
 *
 * Everything below describes a single method, and every rule in it comes from the same fact: this
 * runs inside a synchronous callback from a wallet sheet that a customer is looking at.
 *
 * ## It must be free of side effects
 *
 * The callback fires **many times per checkout** — every address edit, every retry, every wallet
 * that re-asks after a network hiccup. Implementations calculate and return. They must not:
 *
 * - reserve stock,
 * - create or mutate a draft order,
 * - write to the cart or session,
 * - record the quote for later reuse.
 *
 * The last one is the tempting mistake, because reconciliation later needs the cost of the chosen
 * option. It re-derives that cost instead, precisely so this method can stay read-only. An
 * implementation that writes will corrupt carts of customers who never complete a checkout, and
 * will do it invisibly.
 *
 * ## It must be fast, and bounded
 *
 * The wallet is waiting. Bound every external call with a strict timeout and prefer a conservative
 * fallback rate to a slow answer. If nothing usable can be produced in time, decline with
 * {@see ErrorCode::SHIPPING_METHOD_UNAVAILABLE}.
 *
 * ## Its route must be rate limited
 *
 * The shop plugin owns the HTTP route this is reached through, and must throttle it by IP or
 * payload before delegating. Unthrottled, it is a public pricing oracle: anyone can enumerate
 * addresses and read the shop's shipping matrix, or simply exhaust the shipping engine. The session
 * UUID makes the route hard to find; it does nothing to limit how often a found route is called.
 *
 * ## Declines are answers, exceptions are failures
 *
 * "We do not ship there" is a normal result: return {@see ShippingOptionsResult::declined()} with
 * a message for the customer, in the request's language, and the callback answers HTTP 200. Throw only when the shop
 * cannot answer at all — the rules engine crashed, its data is unreadable — which becomes a 5xx.
 * That is customer-visible and unrecoverable, so prefer a fallback rate wherever one exists.
 */
interface ShippingOptionsProviderInterface
{
    /**
     * Returns the delivery options available for the address in the request.
     *
     * @param ShippingOptionsRequest $request The checkout the request belongs to and the wallet's addresses.
     *        Expect the address to be **partial** — wallets withhold street and name until payment
     *        is approved — so quote from country, postcode and city, and do not require more.
     * @return ShippingOptionsResult The offered options, or a business decline explaining why none
     *         are available. Never an empty option list: the wallet reads that as "nothing to
     *         choose" without knowing why.
     * @throws ShippingException If the shipping engine cannot produce an answer at all.
     *         This is a technical failure and reaches the customer as a broken wallet sheet — use
     *         a decline instead wherever the shop can honestly give one.
     */
    public function provide(ShippingOptionsRequest $request): ShippingOptionsResult;
}
