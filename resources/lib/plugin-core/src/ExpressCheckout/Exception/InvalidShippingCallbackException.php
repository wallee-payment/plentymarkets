<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout\Exception;

use Wallee\PluginCore\Localization\LocalizedString;

/**
 * Thrown when a shipping callback request cannot be answered because the request itself is wrong:
 * a required field is missing, or the body names a different session than its URL.
 *
 * **The shop plugin's controller must answer this with an HTTP 4xx, never a 5xx.** The shop is
 * working; the request is not one it can quote for. Nothing is asked of the shop's shipping engine
 * before this is thrown.
 */
class InvalidShippingCallbackException extends ExpressCheckoutException
{
    /**
     * @param string $message The technical reason, for the logs. Never carries the session UUID.
     * @param LocalizedString|null $localizedMessage An optional replacement for the default
     *        customer-safe message.
     */
    public function __construct(string $message, ?LocalizedString $localizedMessage = null)
    {
        parent::__construct(
            $message,
            $localizedMessage ?? new LocalizedString('Delivery options could not be determined.'),
        );
    }
}
