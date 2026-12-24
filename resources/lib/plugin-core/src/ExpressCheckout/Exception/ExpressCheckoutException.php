<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout\Exception;

use Wallee\PluginCore\SharedKernel\AbstractDomainException;

/**
 * Thrown when an Express Checkout operation fails at the API, transport or shop level.
 *
 * This is the domain's single technical failure type, and the boundary the anti-corruption layer
 * enforces: no API exception, and no API type of any kind, travels past the gateway. Everything
 * above it — the services, the callback handler, the shop plugin — deals with this exception and
 * its subclasses only, which is what allows the API surface to change without those layers
 * noticing.
 *
 * **A business decline is not one of these.** A shop that does not ship to a country answers with
 * a {@see \Wallee\PluginCore\Shipping\ShippingOptionsResult}
 * carrying an error code, and the wallet shows the customer a graceful message. Throwing here
 * instead produces an HTTP 5xx that breaks the wallet sheet outright. Reserve exceptions for
 * failures the customer cannot resolve by editing their input.
 *
 * Being an {@see AbstractDomainException}, it carries two messages: a technical one for logs, rich
 * with interpolated context, and a {@see \Wallee\PluginCore\Localization\LocalizedString}
 * safe to translate and show.
 */
class ExpressCheckoutException extends AbstractDomainException
{
}
