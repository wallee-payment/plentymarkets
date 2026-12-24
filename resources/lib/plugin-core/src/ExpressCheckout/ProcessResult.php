<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * What processing an approved session yields: somewhere to send the customer's browser, and
 * deliberately nothing else.
 *
 * **There is no `transactionId` here, and its absence is the point.** The Portal's process response
 * does not reliably carry a transaction reference; the transaction is read back from the session
 * afterwards, and {@see ExpressCheckoutSession::$transactionId} is its single source. A nullable field on this
 * result would look authoritative, be read as authoritative, and silently hand back `null` on the
 * exact path where a shop most needs the value — so the field does not exist to be misread.
 *
 * The redirect is not a success signal either. It may point at a 3D Secure challenge, at the
 * shop's success page, or at its failure page after a declined card — a decline is an ordinary
 * outcome that produces a redirect, not an exception. What actually happened arrives asynchronously
 * through the standard transaction webhooks, which remain authoritative.
 */
final readonly class ProcessResult
{
    use JsonStringableTrait;

    /**
     * @param Url $redirectUrl Where to send the customer's browser next. Redirect to it unchanged:
     *        it may carry a challenge flow the shop has no way to reconstruct.
     */
    public function __construct(
        public Url $redirectUrl,
    ) {
    }
}
