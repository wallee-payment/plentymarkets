<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

/**
 * The state of an Express Checkout session, exactly as the Wallee Portal reports it.
 *
 * This is a **passive read model**, not a state machine. Unlike
 * {@see \Wallee\PluginCore\Transaction\State}, it carries no transition map, no
 * guards and no `canTransitionTo()`-style methods, and that omission is deliberate rather than
 * unfinished work:
 *
 * - The session phase has no asynchronous visibility. No webhook is delivered for a session, so
 *   PluginCore never observes a transition — it only ever sees whatever state a read returned.
 *   A transition map validated against states we cannot observe would encode assumptions nothing
 *   can verify.
 * - State machines in PluginCore are reserved for the transaction phase, which does have webhook
 *   visibility and where a rejected transition is a real, actionable signal.
 *
 * Consumers should treat a value here as a snapshot: true at read time, and worth re-reading
 * rather than reasoning forward from.
 *
 * The cases mirror the Portal's own session states one for one; no case is invented, renamed or
 * merged here, so a value that fails to map is an SDK/domain drift to fix rather than a state to
 * translate.
 */
enum State: string
{
    /**
     * The session exists and the customer has not yet approved payment in the wallet.
     */
    case PENDING = 'PENDING';

    /**
     * The customer approved payment in the wallet. The session is ready to be processed, but no
     * transaction exists yet and nothing has been charged.
     */
    case APPROVED = 'APPROVED';

    /**
     * The session is being processed into a transaction.
     */
    case PROCESSING = 'PROCESSING';

    /**
     * Processing produced an authorized transaction. From here the standard transaction and
     * webhook machinery owns the outcome.
     */
    case AUTHORIZED = 'AUTHORIZED';

    /**
     * The session did not result in an authorized transaction — a declined wallet payment, for
     * example.
     */
    case FAILED = 'FAILED';
}
