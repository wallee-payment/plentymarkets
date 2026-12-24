<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout\Exception;

use Wallee\PluginCore\Localization\LocalizedString;

/**
 * Thrown when an approved session does not match what the shop expects it to cost.
 *
 * This is the approval-race defence firing. Between the wallet asking for shipping rates and the
 * merchant's answer arriving, a customer can approve a total that is already stale; comparing an
 * independently rebuilt expectation against the approved session is what catches that.
 *
 * It is thrown **before** the session is processed, so the failure mode is a lost sale rather than
 * a wrong charge. Nothing has been charged when a shop plugin catches this: abandon the local
 * order, restore the cart, and send the customer back with a message.
 *
 * The structured detail matters as much as the throw. A bare failure tells a shop *that*
 * reconciliation failed, not *what* failed, leaving it unable to tell "the shipping cost moved"
 * apart from "the currency is wrong" — two situations with different messages and different fixes.
 * By far the most common cause is an expected context rebuilt without a shipping line for the
 * option the customer chose in the wallet.
 */
class ReconciliationFailedException extends ExpressCheckoutException
{
    /**
     * @param string $check What was being compared when the mismatch was found (for example
     *        'grandTotal' or 'currency'). The reconciliation service owns these names; they are
     *        for logs and for a shop plugin deciding what to show, not a closed vocabulary to
     *        switch on.
     * @param string $expected What the shop expected, rendered for a human reader.
     * @param string $actual What the approved session reported, rendered the same way.
     * @param LocalizedString|null $localizedMessage An optional replacement for the default
     *        customer-safe message. Keep amounts out of it unless the shop intends to show them.
     * @param \Throwable|null $previous The underlying failure, if any.
     */
    public function __construct(
        public readonly string $check,
        public readonly string $expected,
        public readonly string $actual,
        ?LocalizedString $localizedMessage = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                'Express Checkout reconciliation failed on %s: expected %s, session reported %s.',
                $check,
                $expected,
                $actual,
            ),
            $localizedMessage ?? new LocalizedString('The order total changed while the payment was being approved.'),
            $previous,
        );
    }
}
