<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;

/**
 * Creates the shop's own order for an approved session, and reports what that order should cost.
 *
 * Implemented by the shop plugin. PluginCore calls it in the middle of processing an approval:
 * after the approved session has been re-read, and before anything is charged.
 *
 * Control is inverted here on purpose. Handing the shop a session and asking it to call back with
 * a reference and an expectation is what lets PluginCore guarantee the order of operations — read,
 * provision, reconcile, process — rather than documenting it and hoping. A shop plugin cannot
 * reorder or skip a step it does not drive.
 *
 * ## Build the order from the wallet's address
 *
 * The session carries the address the customer chose **inside the wallet**. That is the address
 * the order ships to — not whatever the shop had on file, and not the one attached to a logged-in
 * account.
 *
 * ## The expected context must include the wallet's shipping line
 *
 * This is the single most common way to break an otherwise correct integration, so it is worth
 * stating plainly: choosing a delivery option in the wallet makes the Portal add a shipping line
 * to the session that the original cart never had. An expectation rebuilt without a matching line
 * is short by exactly the shipping cost, and reconciliation then rejects **every** successful
 * checkout — failing at the precise moment it exists to protect.
 *
 * Re-derive that cost from {@see ExpressCheckoutSession::getSelectedShippingOptionId()}. Do not read back a
 * quote stored during the shipping callback: storing one would have made that callback stateful,
 * which it must never be. Re-deriving is cheap here, with no wallet waiting.
 *
 * ## Failing is safe
 *
 * Nothing has been charged when this runs. Throwing aborts the checkout before processing, which
 * costs a sale and nothing else — so validate properly and fail rather than provision an order the
 * shop cannot honour.
 */
interface OrderProvisioningProviderInterface
{
    /**
     * Creates the local order for an approved session and returns what it should cost.
     *
     * Called once per approval. A customer who refreshes the return page should not reach it a
     * second time: resolve the session UUID to an order first and, when one exists, send them to
     * it instead of processing the approval again.
     *
     * @param ExpressCheckoutSession $session The approved session as the Portal reported it moments ago,
     *        carrying the wallet's addresses, the selected delivery option and the current totals.
     * @return ProvisioningResult The shop's deterministic order reference — its own order ID, so
     *         the transaction webhook can resolve the order directly — together with the rebuilt
     *         expectation described above.
     * @throws ExpressCheckoutException If the order cannot be created: stock disappeared, the cart
     *         no longer validates, the address is unserviceable. This is a safe abort; PluginCore
     *         lets it propagate so the shop plugin can clean up its partial state.
     */
    public function provision(ExpressCheckoutSession $session): ProvisioningResult;
}
