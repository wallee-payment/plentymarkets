<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * The shop plugin's single entry point into Express Checkout.
 *
 * Every other class in this namespace is a part: a DTO, a port, a comparison. This is the one that
 * calls them, and in Express Checkout the *order* of those calls is the feature. The session phase
 * has no state machine to fall back on (§11.5 of the architecture), so nothing downstream will
 * catch a step performed too early or skipped entirely — a wrong order produces a successful
 * charge for the wrong amount, with every call returning success.
 *
 * ## Why this class is final
 *
 * The guarantees this service exists to provide are all orderings: a session UUID that comes from a
 * CSPRNG, a correlation persisted before the widget can load, a read immediately before processing,
 * a reconciliation between provisioning and dispatch. Each one is a single overridable method away
 * from being silently removed, and each removal fails quietly. So there is no extension seam here
 * for the same reason {@see ReconciliationService} has none: a shop plugin that can replace one
 * step can replace the only protection the flow has.
 *
 * Shop plugins compose rather than subclass — the ports are the extension points, and there are
 * four of them.
 *
 * ## What the shop plugin still owns
 *
 * Three things PluginCore cannot know, and each arrives through a port rather than a subclass:
 * where sessions are stored, what delivery costs, and how a local order is created.
 */
#[LogContext(domain: 'express_checkout', subdomain: 'session')]
final class ExpressCheckoutService implements RequestHeaderAwareInterface
{
    use RequestHeaderAwareTrait;
    use DomainLoggerTrait;

    /**
     * The query parameter the session UUID is appended to the shop's base URLs as.
     *
     * Both inbound surfaces read it back under this name — the shipping callback and the
     * post-approval redirect — so it is published rather than inlined: a shop plugin writing the
     * route that receives it should not have to copy a string literal out of this file.
     */
    public const SESSION_UUID_PARAMETER = 'sessionUuid';

    /**
     * @param ExpressCheckoutGatewayInterface $gateway The Portal, behind the domain's contract.
     *        Implemented inside PluginCore, not by shop plugins — it is the only place API types
     *        exist.
     * @param ReconciliationService $reconciliation The approval-race defence. A constructor
     *        dependency rather than something {@see processApproval()} accepts, so that no call
     *        site can arrive without one.
     * @param SessionPersistenceInterface $persistence The shop's storage for the
     *        `sessionUuid → sessionId` correlation and the transaction link.
     * @param OrderProvisioningProviderInterface $provisioner The shop's order creation, which also
     *        supplies what the order should cost and where the customer goes afterwards.
     * @param LoggerInterface $logger The system logger.
     */
    public function __construct(
        private ExpressCheckoutGatewayInterface $gateway,
        private readonly ReconciliationService $reconciliation,
        private readonly SessionPersistenceInterface $persistence,
        private readonly OrderProvisioningProviderInterface $provisioner,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Creates a session on the Portal and returns what the wallet widget needs to render.
     *
     * Three things happen here, and the third one's position is load-bearing:
     *
     * 1. A session UUID is minted from a CSPRNG. It is never a parameter — see
     *    {@see SessionUuid} for why a shop-supplied value would remove the only protection the
     *    shipping callback has.
     * 2. The context's **base** redirect and callback URLs are decorated with it, so the shop's own
     *    routes can identify the session when the customer or the wallet arrives on them. The
     *    line items are sent rounded to the currency, which the API requires; the customer is
     *    charged the sum of the rounded lines, with no adjustment line. Each line gets a unique
     *    ID, as for a transaction: a repeated ID gets a suffix.
     * 3. The `sessionUuid → sessionId` correlation is persisted **before this method returns**. The
     *    widget can fire a shipping callback the moment it loads, and a callback that arrived
     *    before the mapping existed would be indistinguishable from a probe.
     *
     * @param ExpressCheckoutContext $context The cart, its currency, and the shop's base URLs. Not
     *        modified — see the clone below.
     * @return SessionCreation The Portal session ID, the widget token, and the minted UUID.
     * @throws \InvalidArgumentException If the cart carries a shipping line while any of its items
     *         requires shipping. The Wallee Portal adds its own shipping line for the
     *         option the customer picks in the wallet, so the customer would pay for delivery
     *         twice. Leave delivery out of the creation cart; a shop that charges a flat delivery
     *         fee as a line of its own marks its items as not requiring shipping instead.
     * @throws ExpressCheckoutException If a line item has no unique ID, if the session cannot be
     *         created, or if the correlation cannot be stored. Either way nothing is charged — a session only costs money once
     *         it is processed — so the shop plugin's correct response is to suppress the wallet
     *         widget and leave standard checkout in place. An orphaned Portal session is harmless.
     */
    public function createSession(ExpressCheckoutContext $context): SessionCreation
    {
        // Refused before anything is created: this is a cart that charges delivery twice, not a
        // failure of the Portal, so it must not be reported as one.
        $this->assertNoShippingLineAlongsideShippedItems($context);

        try {
            $sessionUuid = SessionUuid::generate();

            $this->logger->debug("Creating Express Checkout session.", [
                'spaceId' => $context->spaceId,
                'currencyCode' => $context->currencyCode->value,
            ]);

            // The context is cloned rather than decorated in place. A shop plugin that reused its
            // own object for a second session would otherwise hand us a URL that already carries a
            // UUID, and get one carrying two — the second of which no route reads.
            //
            // The clone is shallow, which is enough: only the line items and the two URL properties
            // are replaced, and each replacement is a new object, so nothing the caller holds is
            // written to.
            $decorated = clone $context;

            // Rounded to the currency because the API rejects an amount with more decimals than the
            // currency has. No adjustment line balances the rounding: the Portal charges the sum of
            // these lines, and the provisioner's expected total is built from the same rounded lines.
            //
            // Then given unique IDs, which the API identifies every line by: a repeated ID, such as
            // the one spreadDiscount() gives all its lines, gets a suffix, and a missing one is
            // refused here, before anything is created on the Portal.
            $decorated->lineItems = $context->lineItems
                ->roundedTo($context->currencyCode)
                ->withUniqueIds();
            $decorated->merchantRedirectBaseUrl = $this->decorate($context->merchantRedirectBaseUrl, $sessionUuid);
            $decorated->shippingCallbackBaseUrl = $this->decorate($context->shippingCallbackBaseUrl, $sessionUuid);

            $creation = $this->gateway->createSession($decorated, $sessionUuid);

            // Persisted under the UUID that went into the URLs, not under whatever the creation
            // reports. The two agree by contract, and if they ever did not, the inbound request
            // would arrive carrying this one — so this is the value a lookup has to succeed on.
            $this->persistence->persist($sessionUuid, $creation->sessionId);

            $this->logger->debug("Express Checkout session created and correlated.", [
                'sessionId' => $creation->sessionId,
                'spaceId' => $context->spaceId,
            ]);

            return $creation;
        } catch (\Throwable $e) {
            // The session UUID is deliberately absent from this context. It identifies an
            // unauthenticated route, and a log line is the wrong place for it (§6.4).
            $this->logger->error("Express Checkout session creation failed.", [
                'spaceId' => $context->spaceId,
                'exception' => $e,
            ]);

            if ($e instanceof ExpressCheckoutException) {
                throw $e;
            }

            throw new ExpressCheckoutException(
                "Unable to create an Express Checkout session in space {$context->spaceId}: " . $e->getMessage(),
                new LocalizedString("Unable to start express checkout."),
                $e,
            );
        }
    }

    /**
     * Resolves a UUID from an inbound request back to the session it was issued for.
     *
     * Both inbound surfaces start here — the shipping callback through
     * {@see Shipping\ShippingCallbackHandler} and the post-approval redirect through
     * {@see processApproval()} — and both arrive knowing nothing but this value. The shop plugin
     * has already turned the raw request parameter into a {@see SessionUuid}, which rejects
     * anything malformed; this is the second gate, and it answers a different question: whether
     * this shop ever issued that UUID.
     *
     * The conversion the persistence port leaves to PluginCore happens here. A null from
     * {@see SessionPersistenceInterface::findSessionId()} means unrecognised, not broken, so it
     * becomes {@see SessionNotFoundException} — which a shop plugin's controller answers with a
     * **4xx**. The distinction matters operationally: a 5xx would tell the Portal the shop is
     * broken and should be retried, and would page whoever is on call, for traffic that is
     * overwhelmingly bots walking a public route.
     *
     * Resolve before doing anything else. On the callback route in particular, quoting delivery
     * rates for an unrecognised UUID would turn the endpoint into a free, unauthenticated pricing
     * oracle.
     *
     * Public for the shipping callback handler, and for a shop plugin that has to recognise a
     * duplicate return before calling {@see processApproval()}.
     *
     * @param SessionUuid $sessionUuid The UUID the request arrived with.
     * @return int The Portal session identifier the UUID was issued for.
     * @throws SessionNotFoundException If this shop never issued that UUID. Answer with a 4xx.
     * @throws ExpressCheckoutException If the lookup itself failed — storage unreachable, for
     *         example. That one is a genuine 5xx.
     */
    public function resolveSessionId(SessionUuid $sessionUuid): int
    {
        $sessionId = $this->persistence->findSessionId($sessionUuid);

        if ($sessionId === null) {
            // Logged at warning rather than error: on a public route this is the expected shape of
            // unrecognised traffic, and an error level here would make the noise indistinguishable
            // from a real fault. The UUID stays out of the context for the usual reason (§6.4).
            $this->logger->warning("Express Checkout session UUID resolved to nothing.");

            throw new SessionNotFoundException($sessionUuid);
        }

        return $sessionId;
    }

    /**
     * Processes a session the customer has approved in the wallet: the moment money moves.
     *
     * Seven steps, in one order, performed here rather than offered to the caller:
     *
     * 0. **Resolve** the UUID the customer returned with. An unknown one is refused as
     *    {@see SessionNotFoundException} before anything else runs, so PluginCore — not the shop
     *    plugin — enforces that a browser can only process the session its UUID was issued for.
     * 1. **Read** the session. Not the shop plugin's earlier read — this one, now. It supplies the
     *    wallet address the order needs and the totals the comparison in step 3 is against, and its
     *    position immediately before step 4 is the entire approval-race defence (§7).
     * 2. **Provision** the local order through the shop plugin's port, which answers with the
     *    reference the order can be found by and what the shop expects it to cost. Before any
     *    charge, so a cart that cannot be fulfilled costs the customer nothing.
     * 3. **Reconcile** that expectation against the session. Between provisioning and dispatch,
     *    never after: afterwards there is nothing left to protect.
     * 4. **Process**. There is no undo past this line.
     * 5. **Read again**, because the process response carries a redirect and nothing else, and
     *    {@see ExpressCheckoutSession::$transactionId} is the only source for the transaction.
     * 6. **Link** the session to that transaction.
     *
     * ## The failure line runs through step 4
     *
     * Before it, every failure aborts and nothing is charged — a lost sale, which is the correct
     * way for this flow to fail (§11.7). After it, the customer has been charged, so a failure in
     * step 5 or 6 is logged and the redirect is still returned: throwing would strand a paid-for
     * order behind an error page, and the link is a convenience for support rather than the
     * mechanism the order depends on. The transaction webhook resolves the order by the merchant
     * reference the transaction carries, so the correlation heals when the webhook arrives.
     *
     * A failure in step 4 itself is deliberately *not* interpreted here. A timeout or a reset
     * connection is not evidence that nothing was charged, and this service is not in a position to
     * find out — so it reports and leaves the decision to the shop plugin, which the architecture
     * tells to leave the order pending rather than roll it back.
     *
     * ## What this method does not do
     *
     * It does not check the session's state, and it does not detect a duplicate return. A customer
     * who refreshes after approving must be recognised before this is called — by resolving the
     * UUID to an order that already exists — because by the time the flow reaches here, a second
     * call is a second charge. The session phase has no state machine to lean on (§11.5), and the
     * shop's deterministic merchant reference is what makes a repeat safe.
     *
     * @param SessionUuid $sessionUuid The UUID the customer's browser returned with, from the
     *        merchant redirect URL.
     * @return ProcessResult Where to send the customer's browser, and nothing else. Redirect to it
     *         unchanged — it may be a 3-D Secure challenge, and a declined card arrives here as an
     *         ordinary redirect rather than as a failure.
     * @throws SessionNotFoundException If this shop never issued that UUID. Answer with a 4xx.
     * @throws Exception\ReconciliationFailedException If the approved session does not match what
     *         the shop expects. Nothing has been charged: abandon the order and return the customer
     *         to the cart.
     * @throws ExpressCheckoutException If any step up to and including processing fails. Only a
     *         definitive rejection means nothing was charged; an ambiguous one does not.
     */
    public function processApproval(SessionUuid $sessionUuid): ProcessResult
    {
        // 0 — Resolve. Outside the block below: an unknown UUID is a 4xx, already logged at
        //     warning level, and must not be reported as a failed charge.
        $sessionId = $this->resolveSessionId($sessionUuid);
        $spaceId = null;

        try {
            // 1 — Read #1. Immediately before processing, by construction: there is no parameter
            //     through which a caller could hand in a session it read earlier.
            $session = $this->gateway->readSession($sessionId);
            $spaceId = $session->spaceId;

            $this->logger->debug("Express Checkout approval read before processing.", [
                'sessionId' => $sessionId,
                'spaceId' => $spaceId,
                'state' => $session->state->value,
            ]);

            // 2 — Provision. The shop plugin creates its order from the session the Portal just
            //     reported, and tells us both how to find that order and what it should cost.
            $provisioning = $this->provisioner->provision($session);

            // 3 — Reconcile. Between provisioning and dispatch. The expectation comes from the
            //     provisioning result rather than from a parameter, so there is no way to process
            //     while holding an expectation nobody built.
            $this->reconciliation->reconcile($session, $provisioning->expectedContext);

            $this->logger->debug("Express Checkout approval reconciled, dispatching for processing.", [
                'sessionId' => $sessionId,
                'spaceId' => $spaceId,
                'merchantReference' => $provisioning->merchantReference,
            ]);

            // 4 — Process. Past this line the customer has been charged.
            //
            // The reference goes out exactly as provisioning returned it. The transaction webhook
            // resolves the shop's order by this value and has nothing else to resolve it by, so
            // anything done to it here — a prefix, a trim, a cast — is an order that cannot be
            // found later, and the failure surfaces only once the webhook arrives.
            $redirectUrl = $this->gateway->processSession(
                $sessionId,
                $provisioning->merchantReference,
                $provisioning->successUrl,
                $provisioning->failureUrl,
            );
        } catch (\Throwable $e) {
            $this->logger->error("Processing an approved Express Checkout session failed.", [
                'sessionId' => $sessionId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);

            if ($e instanceof ExpressCheckoutException) {
                throw $e;
            }

            throw new ExpressCheckoutException(
                "Unable to process Express Checkout session {$sessionId}: " . $e->getMessage(),
                new LocalizedString("Unable to complete express checkout."),
                $e,
            );
        }

        // 5 and 6 — after the charge. Neither may abort the checkout, so both live outside the
        // block above and report rather than throw.
        $this->linkTransaction($spaceId, $sessionId);

        return new ProcessResult($redirectUrl);
    }

    /**
     * Refuses a creation cart that would charge delivery twice.
     *
     * As soon as one item requires shipping, the Wallee Portal asks the shop for
     * delivery options and adds a shipping line of its own for the one the customer picks. A
     * shipping line the shop sent as well is left in place, so both are charged.
     *
     * @throws \InvalidArgumentException If the cart has a shipping line and an item requiring shipping.
     */
    private function assertNoShippingLineAlongsideShippedItems(ExpressCheckoutContext $context): void
    {
        $hasShippingLine = false;
        $requiresShipping = false;

        foreach ($context->lineItems as $lineItem) {
            if ($lineItem->type === LineItem::TYPE_SHIPPING) {
                $hasShippingLine = true;
            } elseif ($lineItem->shippingRequired) {
                $requiresShipping = true;
            }
        }

        if ($hasShippingLine && $requiresShipping) {
            throw new \InvalidArgumentException(
                'An Express Checkout cart must not carry a shipping line while an item requires shipping: '
                . 'the delivery option chosen in the wallet is added as a shipping line of its own.',
            );
        }
    }

    /**
     * Reads the processed session back and records the transaction it produced.
     *
     * Everything here is best-effort on purpose. It runs after the customer has been charged, and
     * the order does not depend on the link: the transaction webhook finds it by the merchant
     * reference the transaction carries. So a missing transaction, an unreadable session and a
     * storage failure are all logged and survived, and the customer is redirected either way.
     *
     * @param int $spaceId The space the session belongs to, for the log context.
     * @param int $sessionId The Portal session identifier.
     */
    private function linkTransaction(int $spaceId, int $sessionId): void
    {
        try {
            // Read #2. The process response carries a redirect and nothing else, so this is the
            // only place the transaction can be learned from.
            $processed = $this->gateway->readSession($sessionId);

            if ($processed->transactionId === null) {
                // Expected on a slow path rather than broken: the transaction may not be visible
                // on the session yet. The webhook carries the merchant reference, so the
                // correlation heals without this.
                $this->logger->warning("Processed Express Checkout session reports no transaction yet.", [
                    'sessionId' => $sessionId,
                    'spaceId' => $spaceId,
                    'state' => $processed->state->value,
                ]);

                return;
            }

            $this->persistence->linkTransaction($sessionId, $processed->transactionId);

            $this->logger->debug("Express Checkout session linked to its transaction.", [
                'sessionId' => $sessionId,
                'spaceId' => $spaceId,
                'transactionId' => $processed->transactionId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning("Linking a processed Express Checkout session to its transaction failed.", [
                'sessionId' => $sessionId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Appends the session UUID to one of the shop's base URLs.
     *
     * The shop owns the shape of its routes, so the value is added as a query parameter rather than
     * a path segment: appending to a path would assume a trailing-slash convention and a route that
     * accepts a positional argument, neither of which PluginCore gets to decide.
     *
     * @param Url $baseUrl The shop's route, as supplied on the context.
     * @param SessionUuid $sessionUuid The minted correlation identifier.
     * @return Url The same route, now identifying the session.
     */
    private function decorate(Url $baseUrl, SessionUuid $sessionUuid): Url
    {
        $value = $baseUrl->value;
        $fragment = '';

        // A fragment has to stay last. Appending a query after it would make the whole thing part
        // of the fragment, which browsers never send — the route would receive no UUID at all.
        $fragmentPosition = strpos($value, '#');
        if ($fragmentPosition !== false) {
            $fragment = substr($value, $fragmentPosition);
            $value = substr($value, 0, $fragmentPosition);
        }

        $separator = str_contains($value, '?') ? '&' : '?';

        return new Url(
            $value . $separator . self::SESSION_UUID_PARAMETER . '=' . rawurlencode($sessionUuid->value) . $fragment,
        );
    }
}
