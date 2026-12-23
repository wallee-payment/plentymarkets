<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;

/**
 * Stores the correlation between a session UUID and the session it identifies, and later the
 * transaction that session produced.
 *
 * Implemented by the shop plugin against whatever storage it already has — a table, an existing
 * order record, a key/value store. PluginCore never touches shop storage itself.
 *
 * ## The shop plugin stores the UUID; it never generates one
 *
 * The value arriving at {@see persist()} is minted inside PluginCore from a cryptographically
 * secure source, and {@see SessionUuid}'s private constructor makes that the only way one can
 * exist. This is not ceremony: the shipping callback carries no signature, so an unguessable UUID
 * is the only thing standing between the shop's shipping engine and anyone who can reach the
 * route. A shop-supplied identifier would sooner or later be an order ID, and order IDs are
 * sequential.
 *
 * ## Why this port is richer than its sibling
 *
 * {@see \Wallee\PluginCore\Transaction\TransactionPersistenceInterface} only
 * writes. Express Checkout genuinely needs lookup, because two inbound entry points — the shipping
 * callback and the post-approval redirect — arrive knowing only the UUID and must resolve it
 * before anything else can happen.
 *
 * ## Ordering guarantee to preserve
 *
 * {@see persist()} is called before session creation returns, so the mapping exists before the
 * widget can possibly load. An implementation that defers the write — queuing it, or flushing it
 * at the end of a request — breaks that: a callback firing in the gap would be indistinguishable
 * from an attack, and would be rejected. Write it synchronously.
 */
interface SessionPersistenceInterface
{
    /**
     * Stores the correlation between a freshly created session and its UUID.
     *
     * Called once per session, before session creation returns. Must be durable and immediate —
     * see the ordering note above.
     *
     * @param SessionUuid $sessionUuid The UUID PluginCore generated for this session. Store it as
     *        the string it wraps; it is what inbound requests will arrive with.
     * @param int $sessionId The Portal's session identifier.
     * @return void
     * @throws ExpressCheckoutException If the correlation cannot be stored. Failing loudly is
     *         correct: a session whose mapping was silently lost can never be processed, and the
     *         customer would discover that only after approving a payment.
     */
    public function persist(SessionUuid $sessionUuid, int $sessionId): void;

    /**
     * Resolves a UUID from an inbound request back to its session.
     *
     * Called on every shipping callback and on the post-approval redirect, so it sits on a
     * latency-sensitive path — index the column it looks up.
     *
     * An unknown UUID is an ordinary outcome, not a failure: the callback route is public, and
     * unrecognised traffic reaching it is expected. Report it as null and let the caller decide;
     * PluginCore turns it into a {@see \Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException},
     * which the shop plugin's controller answers with an HTTP 4xx.
     *
     * @param SessionUuid $sessionUuid The UUID the request arrived with, already validated as
     *        well-formed.
     * @return int|null The Portal session ID, or null when this shop never issued that UUID.
     * @throws ExpressCheckoutException If the lookup itself fails — storage unreachable, for
     *         example. Do not use this for "not found"; that is what null is for.
     */
    public function findSessionId(SessionUuid $sessionUuid): ?int;

    /**
     * Records the transaction a session produced, once processing has minted one.
     *
     * This link is a convenience for support and reconciliation, not the mechanism the order
     * depends on: the order is resolved from the merchant reference the transaction carries. So a
     * failure here should be logged rather than allowed to abort a checkout that has already been
     * paid for — by the time it is called, the customer has approved and the transaction exists.
     *
     * It may also never be called for a given session, or be called with a transaction the shop
     * already knows about. Make it idempotent, and do not treat its absence as an error.
     *
     * @param int $sessionId The Portal session identifier.
     * @param int $transactionId The transaction minted from that session.
     * @return void
     * @throws ExpressCheckoutException If the link cannot be stored. Callers are expected to log
     *         this rather than fail the checkout.
     */
    public function linkTransaction(int $sessionId, int $transactionId): void;
}
