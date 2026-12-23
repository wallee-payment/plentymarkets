<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping;

/**
 * The wallet-neutral codes a shipping callback may decline with.
 *
 * A decline here is **not** a failure. It is a normal answer to a normal question — "can you ship
 * to this address?" — and it travels back inside an HTTP 200 response. The
 * Wallee Portal translates the code into the wallet's own error, so the customer
 * can correct the address where the wallet supports it. Only technical failures (a malformed
 * payload, an unknown session, a crashed shipping engine) produce a 4xx or 5xx.
 *
 * These are the codes the Express Checkout documentation lists. Choose the most specific one: it
 * tells the wallet which part of the address to point the customer at.
 */
enum ErrorCode: string
{
    /**
     * The shipping address cannot be used, and no more specific code applies.
     */
    case ADDRESS_UNAVAILABLE = 'ADDRESS_UNAVAILABLE';

    /**
     * The shop does not ship to the selected country.
     */
    case COUNTRY_UNAVAILABLE = 'COUNTRY_UNAVAILABLE';

    /**
     * The state or province is invalid or not served.
     */
    case STATE_UNAVAILABLE = 'STATE_UNAVAILABLE';

    /**
     * The postcode is invalid or not served.
     */
    case POSTCODE_UNAVAILABLE = 'POSTCODE_UNAVAILABLE';

    /**
     * No shipping method is available for this address — for example, the cart exceeds every
     * method's weight limit.
     */
    case SHIPPING_METHOD_UNAVAILABLE = 'SHIPPING_METHOD_UNAVAILABLE';

    /**
     * Pickup or store fulfilment is not available for this address.
     */
    case STORE_UNAVAILABLE = 'STORE_UNAVAILABLE';
}
