<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * What creating a session produces: a session that exists on the Portal, and the credentials needed
 * to put a wallet widget on the page.
 *
 * This is data, not markup. Rendering is a separate call, so a shop can create the session in one
 * place and decide how and where to render it in another.
 *
 * By the time a shop plugin holds one of these, the `sessionUuid → sessionId` correlation has
 * already been persisted. That ordering is not incidental: the widget can trigger a shipping
 * callback the moment it loads, and a callback that arrived before the mapping existed would be
 * indistinguishable from an attack.
 */
final readonly class SessionCreation
{
    use JsonStringableTrait;

    /**
     * @param int $sessionId The Portal's own session identifier. Internal to the shop's backend —
     *        it is what the persistence port stores and what later reads and processing use.
     * @param SessionUuid $sessionUuid The unguessable correlation UUID PluginCore minted for this
     *        session and embedded in the shipping-callback and merchant-redirect URLs. It
     *        identifies the session on the shop's own inbound routes and **must not** be rendered
     *        into the page.
     * @param SessionToken $sessionToken The widget credential issued by the Portal. This is the
     *        one value that belongs in the browser: the frontend handler script is bootstrapped
     *        with it.
     */
    public function __construct(
        public int $sessionId,
        public SessionUuid $sessionUuid,
        public SessionToken $sessionToken,
    ) {
    }
}
