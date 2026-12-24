<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout\Exception;

use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\Localization\LocalizedString;

/**
 * Thrown when an inbound request names a session UUID that resolves to nothing.
 *
 * Both inbound surfaces can raise this — the shipping callback and the post-approval redirect —
 * and on both it means the same thing: the caller supplied an identifier this shop has never
 * issued.
 *
 * **The shop plugin's controller must answer this with an HTTP 4xx, never a 5xx.** The distinction
 * is operational, not cosmetic. A 5xx tells the Portal that the shop broke and should be retried,
 * and it wakes up whoever is on call — for traffic that is, overwhelmingly, bots walking the
 * callback route. A 4xx says the request was wrong, which is exactly what happened.
 *
 * Nothing else runs before this is thrown. The session is resolved first, so an unrecognised UUID
 * never reaches the shipping engine: an endpoint that quoted rates before checking would be a
 * free, unauthenticated pricing oracle.
 */
class SessionNotFoundException extends ExpressCheckoutException
{
    /**
     * @param SessionUuid $sessionUuid The UUID that could not be resolved. Kept on the exception
     *        and out of both messages: it is the only thing protecting the shop's inbound routes,
     *        and a shop plugin that logs exception messages would otherwise write it to its logs.
     * @param LocalizedString|null $localizedMessage An optional replacement for the default
     *        customer-safe message.
     * @param \Throwable|null $previous The underlying failure, when the lookup itself failed
     *        rather than simply finding nothing.
     */
    public function __construct(
        public readonly SessionUuid $sessionUuid,
        ?LocalizedString $localizedMessage = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            'No Express Checkout session is known for the UUID in the request.',
            $localizedMessage ?? new LocalizedString('This checkout session is no longer available.'),
            $previous,
        );
    }
}
