<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;

/**
 * Compares an approved session against what the shop expects it to cost, and refuses the checkout
 * when the two disagree.
 *
 * This is the approval-race defence. A customer can approve a payment while the shop is still
 * answering the wallet's request for delivery rates, which leaves the approved total stale; every
 * call in that sequence succeeds, so nothing else in the flow can tell. Rebuilding the expectation
 * independently and comparing it against the session is the only thing that catches it.
 *
 * ## It is enforced, not offered
 *
 * Reconciliation runs inside processing, before anything is charged. It is deliberately not a
 * helper a shop is supposed to remember to call: a forgotten check fails silently, authorising a
 * wrong amount while reporting success, which is the worst available outcome. Three properties
 * keep it that way, and each is asserted by the test suite rather than merely documented:
 *
 * - The constructor takes a logger and nothing else, so there is no setting that turns it off.
 * - {@see reconcile()} takes no flag, so a caller cannot ask for it to be skipped.
 * - The class is final, so a shop plugin cannot subclass it and override the comparison with a
 *   no-op.
 *
 * ## Failing is safe
 *
 * A mismatch throws before the session is ever processed, so the failure mode is a lost sale and
 * never a phantom charge. Nothing has been charged when a shop plugin catches
 * {@see ReconciliationFailedException}: abandon the local order, restore the cart, and return the
 * customer to checkout.
 *
 * ## Why the failure says which check failed
 *
 * Every comparison names itself in the exception it throws. A bare failure would leave a shop
 * unable to tell "the delivery cost moved" apart from "the currency is wrong" — two situations
 * with different customer-facing messages and completely different fixes. By far the most common
 * cause is an expectation rebuilt without a line for the delivery option chosen in the wallet, and
 * that one has to be reported as itself rather than as an unexplained amount difference.
 */
#[LogContext(domain: 'express_checkout', subdomain: 'reconciliation')]
final class ReconciliationService
{
    use DomainLoggerTrait;

    /**
     * How the absence of a delivery option is rendered in a failure.
     *
     * A null would read as an empty string in the message and leave a shop unable to tell "no
     * option was chosen" from "the identifier was blank", so the two sides of the comparison are
     * always something a human can read.
     */
    private const NO_OPTION = 'none';

    /**
     * @param LoggerInterface $logger The system logger. The only dependency on purpose — a service
     *        that cannot be configured is a service that cannot be configured off.
     */
    public function __construct(LoggerInterface $logger)
    {
        $this->initializeLogger($logger);
    }

    /**
     * Reconciles an approved session against the shop's rebuilt expectation.
     *
     * Returns nothing: agreement is the unremarkable case, and the only other outcome is a refused
     * checkout. A boolean would invite a caller to ignore it, which is precisely the failure this
     * service exists to make impossible.
     *
     * @param ExpressCheckoutSession $session The approved session as the Portal reported it moments ago.
     *        Re-read it immediately before reconciling; a session carried forward from an earlier
     *        read is the stale value the race produces, so reconciling against it proves nothing.
     * @param ExpectedContext $expected What the shop expects that session to cost, rebuilt from
     *        current cart state for the wallet's address. Read {@see ExpectedContext} before
     *        building it.
     * @throws ReconciliationFailedException If any comparison disagrees. Thrown before the session
     *         is processed, so no charge has occurred.
     */
    public function reconcile(ExpressCheckoutSession $session, ExpectedContext $expected): void
    {
        $this->reconcileCurrency($session, $expected);
        $this->reconcileShippingLine($session, $expected);
        $this->reconcileSelectedShippingOption($session, $expected);
        $this->reconcileGrandTotal($session, $expected);

        $this->logger->debug('Express Checkout session reconciled against the shop expectation.', [
            'sessionId' => $session->sessionId,
            'spaceId' => $session->spaceId,
        ]);
    }

    /**
     * Rejects a session denominated in a currency the shop did not expect.
     *
     * A differing currency is a mismatch in its own right, not a detail to convert around: the
     * amounts that follow would be compared across two units and agree or disagree by accident.
     * Checking it first means every later comparison is known to be like-for-like.
     *
     * @throws ReconciliationFailedException If the currencies differ.
     */
    private function reconcileCurrency(ExpressCheckoutSession $session, ExpectedContext $expected): void
    {
        if ($session->currencyCode->equals($expected->currencyCode)) {
            return;
        }

        $this->fail($session, 'currency', $expected->currencyCode->value, $session->currencyCode->value);
    }

    /**
     * Rejects an expectation that has no shipping line although the wallet reports a chosen
     * delivery option.
     *
     * This is the shipping-line trap, and it is checked before the amounts on purpose. Choosing an
     * option inside the wallet makes the Portal add a shipping line to the session that the
     * original cart never had. A shop plugin that rebuilds its expectation from the cart the
     * session was created with therefore produces one that is short by exactly the delivery cost —
     * and the amounts would then disagree, truthfully but uselessly, reporting a number instead of
     * the omission that caused it. Naming the omission is what turns the failure into something a
     * shop plugin can fix, since this is by far the most common way to break an otherwise correct
     * integration.
     *
     * A checkout with no delivery option in play — digital goods, or a customer who has not chosen
     * yet — has nothing to account for and passes.
     *
     * @throws ReconciliationFailedException If the wallet selected an option and the rebuilt
     *         expectation carries no shipping line for it.
     */
    private function reconcileShippingLine(ExpressCheckoutSession $session, ExpectedContext $expected): void
    {
        $selectedOptionId = $session->getSelectedShippingOptionId();

        if ($selectedOptionId === null || $expected->findShippingLine() !== null) {
            return;
        }

        $this->fail(
            $session,
            'shippingLine',
            'no shipping line in the rebuilt expectation',
            sprintf("a wallet-selected shipping option '%s'", $selectedOptionId),
        );
    }

    /**
     * Rejects an expectation built for a different delivery option than the one the session
     * reports as chosen.
     *
     * The previous check established that the expectation accounts for *some* delivery; this one
     * establishes it is the delivery the customer actually chose. The two are genuinely different
     * failures: the first is a shop plugin that forgot the wallet adds a line, this one is a shop
     * plugin whose answer is simply out of date — the customer changed their mind in the wallet
     * after the shop rebuilt its cart, which is the approval race in its most literal form.
     *
     * Identifiers are compared **exactly**, with no case folding. They are opaque strings the shop
     * itself defines, and 'DHL' and 'dhl' may legitimately be two different delivery methods with
     * two different prices — the same reasoning
     * {@see \Wallee\PluginCore\Shipping\ShippingOptionCollection::findById()}
     * applies. This is the opposite call from the currency comparison, and deliberately so: there
     * the alternative reading does not exist, here it does.
     *
     * @throws ReconciliationFailedException If the identifiers differ, in either direction.
     */
    private function reconcileSelectedShippingOption(ExpressCheckoutSession $session, ExpectedContext $expected): void
    {
        $selectedOptionId = $session->getSelectedShippingOptionId();

        if ($selectedOptionId === $expected->selectedShippingOptionId) {
            return;
        }

        $this->fail(
            $session,
            'selectedShippingOption',
            $expected->selectedShippingOptionId ?? self::NO_OPTION,
            $selectedOptionId ?? self::NO_OPTION,
        );
    }

    /**
     * Rejects a session whose total is not the total the shop expects.
     *
     * This is the check the whole service exists for. The three before it establish that the two
     * sides are comparable and explain the common ways they are not; this one is what actually
     * catches a stale amount being approved. It runs last so that a failure reported here really
     * is an amount disagreement, and not a currency or a delivery option difference showing up as
     * one.
     *
     * The session's side is its authorization amount: what processing will charge, which already
     * includes the shipping line the wallet added. The Wallee Portal does not return
     * the session's line items, so this is also the only check that sees the cart's contents — as
     * an amount. A cart changed between creation and approval to other items at the same total
     * passes; detecting that is the shop's, against its own record of what it sent.
     *
     * Amounts are never compared with `==`: the expectation reaches this service as the result of
     * ordinary floating-point arithmetic in the shop plugin. {@see CurrencyCode} decides how much
     * precision a currency has — two decimals for most, none for JPY, three for KWD — so a
     * comparison is never performed against minor units the currency does not have.
     *
     * @throws ReconciliationFailedException If the totals differ at the currency's precision.
     */
    private function reconcileGrandTotal(ExpressCheckoutSession $session, ExpectedContext $expected): void
    {
        $sessionTotal = $session->authorizationAmount;
        $currency = $session->currencyCode;

        if ($currency->areAmountsEqual($sessionTotal, $expected->expectedGrandTotal)) {
            return;
        }

        $this->fail(
            $session,
            'grandTotal',
            $currency->format($currency->round($expected->expectedGrandTotal)),
            $currency->format($currency->round($sessionTotal)),
        );
    }

    /**
     * Logs the mismatch and throws.
     *
     * Logged at warning rather than error: nothing is broken here, a checkout was correctly
     * refused. It still has to be visible, because a check that fires routinely means a shop is
     * losing sales to its own integration bug rather than to an actual race.
     *
     * @param ExpressCheckoutSession $session The session being reconciled, for log correlation.
     * @param string $check The comparison that disagreed.
     * @param string $expected What the shop expected, rendered for a human reader.
     * @param string $actual What the session reported, rendered the same way.
     * @throws ReconciliationFailedException Always.
     */
    private function fail(ExpressCheckoutSession $session, string $check, string $expected, string $actual): never
    {
        $this->logger->warning('Express Checkout reconciliation refused an approved session.', [
            'sessionId' => $session->sessionId,
            'spaceId' => $session->spaceId,
            'check' => $check,
            'expected' => $expected,
            'actual' => $actual,
        ]);

        throw new ReconciliationFailedException($check, $expected, $actual);
    }
}
