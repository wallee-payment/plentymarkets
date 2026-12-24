<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * The domain's view of the Portal: three operations, no API types.
 *
 * Unlike the other Express Checkout ports, this one is not implemented by shop plugins. It is
 * implemented once, inside PluginCore, by the gateway that owns the SDK — and that gateway is the
 * only class in the whole domain allowed to reference an API type.
 *
 * The indirection earns its keep here more than anywhere else, because the API's Express Checkout
 * surface has moved before: models changed shape between releases, and one release removed the
 * feature outright before it returned as a session API. Confining all of it behind this interface means the
 * services, the callback handler and every shop plugin are written against a contract that holds
 * still while the implementation behind it does not.
 *
 * The space every operation runs in comes from the configured SDK provider, which is also where
 * host and credential resolution live — so no operation takes a space ID.
 */
interface ExpressCheckoutGatewayInterface extends RequestHeaderAwareInterface
{
    /**
     * Creates a session on the Portal and returns the credentials the widget needs.
     *
     * The session UUID is minted by the calling service rather than here, because that service
     * needs the value before this call returns: it decorates the context's redirect and callback
     * URLs with it, and persists the UUID-to-session-ID correlation that the inbound shipping
     * callback and post-approval redirect resolve against. Passing it in is what lets the returned
     * {@see SessionCreation} report the UUID the session was really created under, instead of the
     * gateway minting a second one that nothing else knows about.
     *
     * The context's redirect and callback URLs therefore arrive here already carrying that UUID;
     * decorating them is the calling service's job, not this port's.
     *
     * @param ExpressCheckoutContext $context The cart, its currency, and the shop's decorated URLs.
     * @param SessionUuid $sessionUuid The correlation identifier the caller minted and already
     *        embedded in those URLs.
     * @return SessionCreation The Portal session ID, the widget token, and the UUID the session was
     *         created under — the one passed in.
     * @throws ExpressCheckoutException If the session cannot be created. The shop plugin is
     *         expected to suppress the wallet widget and fall back to standard checkout; an
     *         orphaned Portal session is harmless, since nothing is charged without processing.
     */
    public function createSession(
        ExpressCheckoutContext $context,
        SessionUuid $sessionUuid,
    ): SessionCreation;

    /**
     * Reads a session as the Portal currently reports it.
     *
     * Called twice during an approval, and both calls are load-bearing. The first happens
     * immediately before processing, so the totals being reconciled are the ones that exist *now*
     * rather than the ones a callback saw earlier — that is the whole approval-race defence. The
     * second happens after processing, to pick up the transaction the session produced.
     *
     * A missing session is a failure here, not a null: the caller reached this point holding an ID
     * that its own storage vouched for, so its absence means something is genuinely wrong.
     *
     * @param int $sessionId The Portal session identifier.
     * @return ExpressCheckoutSession An immutable snapshot: state, currency, line items, the wallet's
     *         addresses, the quoted options with the customer's choice marked, and — once
     *         processed — the transaction.
     * @throws ExpressCheckoutException If the session cannot be read.
     */
    public function readSession(int $sessionId): ExpressCheckoutSession;

    /**
     * Processes an approved session, which is the moment a transaction is created.
     *
     * Everything protective happens before this call, because there is no undo after it. Reaching
     * it means the session was re-read and the shop's expectation reconciled against it.
     *
     * A declined card does **not** fail here. Processing succeeds and returns a URL pointing at
     * the failure page; the decline arrives asynchronously as a transaction webhook. Treat the
     * returned URL as "where the browser goes next", never as "the payment worked".
     *
     * The merchant reference travels with this call because this is the call that mints the
     * transaction, and the transaction is what carries the reference onward. The transaction
     * webhook arrives holding it and nothing else the shop can resolve an order by, so a reference
     * that never reached the Portal here is an order the webhook cannot find later. It is sent
     * exactly as the shop plugin supplied it — see {@see ProvisioningResult::$merchantReference}.
     *
     * @param int $sessionId The Portal session identifier.
     * @param string $merchantReference The shop's own deterministic order identifier, passed
     *        through unmodified. Not generated, prefixed or normalized anywhere in PluginCore: the
     *        shop looks its order up by this exact value.
     * @param Url $successUrl Where the customer goes after a successful payment.
     * @param Url $failureUrl Where the customer goes after a failed or declined payment. Both are
     *        required: Express Checkout has no default result page to fall back to.
     * @return Url Where to send the customer's browser: a 3-D Secure challenge, the shop's success
     *         page, or its failure page. Redirect to it unchanged — it may carry a flow the shop
     *         cannot reconstruct.
     * @throws ExpressCheckoutException If processing is rejected. An ambiguous failure — a timeout, a reset connection — is not proof
     *         that nothing was charged: the caller should leave the order pending and let the
     *         webhook decide, rather than rolling it back.
     */
    public function processSession(
        int $sessionId,
        string $merchantReference,
        Url $successUrl,
        Url $failureUrl,
    ): Url;
}
