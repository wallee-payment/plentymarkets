<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping\Exception;

use Wallee\PluginCore\SharedKernel\AbstractDomainException;

/**
 * Raised by a shipping engine that cannot produce an answer at all.
 *
 * Not a decline: "we do not ship there" is an ordinary
 * {@see \Wallee\PluginCore\Shipping\ShippingOptionsResult}. This is the technical
 * failure — the rules engine crashed, its data is unreadable — that leaves no answer to give.
 */
class ShippingException extends AbstractDomainException
{
}
