<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Render;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * Everything a frontend needs to boot the Express Checkout wallet widget, and nothing else.
 *
 * This is the headless counterpart of the rendered markup: a reactive frontend loads the script
 * at `scriptUrl`, POSTs to `sessionEndpointUrl` once the container is visible, and calls
 * `ExpressCheckoutHandler.load(containerId, sessionToken, layout)` with the token it receives.
 *
 * The field list is the privacy boundary. The session token is the one session value that
 * belongs in the browser; the session UUID, the Wallee Portal's session ID, the cart and the customer's
 * address do not, and this type has no field that could carry them. A shop plugin cannot leak what
 * it cannot put here.
 */
final readonly class ExpressCheckoutWidgetData
{
    use JsonStringableTrait;

    /**
     * @param Url $scriptUrl Where the handler script is served from. Follows the configured
     *        Wallee Portal base URL, so a staging shop loads a staging widget.
     * @param Url $sessionEndpointUrl The shop's session endpoint, which creates the session and
     *        answers with its token.
     * @param string $containerId The ID of the element the wallet buttons are rendered into.
     * @param int|null $maxColumns Wallet buttons per row, or null for the handler's default.
     * @param int|null $maxRows Rows of wallet buttons, or null for the handler's default.
     */
    public function __construct(
        public Url $scriptUrl,
        public Url $sessionEndpointUrl,
        public string $containerId,
        public ?int $maxColumns = null,
        public ?int $maxRows = null,
    ) {
    }
}
