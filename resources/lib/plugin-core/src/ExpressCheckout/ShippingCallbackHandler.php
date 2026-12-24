<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\InvalidShippingCallbackException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Shipping\Exception\ShippingException;
use Wallee\PluginCore\Shipping\ShippingOptionsProviderInterface;
use Wallee\PluginCore\Shipping\ShippingOptionsRequest;

/**
 * Receives a shipping callback from the Wallee Portal and answers it with the shop's
 * delivery options.
 *
 * This is the one inbound surface of Express Checkout that the SDK cannot serve: the SDK calls the
 * Wallee Portal, and this callback runs the other way. The division is the one
 * webhooks already use — the shop plugin owns the route, PluginCore owns the contract and the
 * processing — but *only* the division. The webhook lifecycle (locking, catch-up, per-step
 * transactions) exists for asynchronous, retryable delivery, and this callback is synchronous,
 * single-shot and on the customer's critical path, so none of it is reused here.
 *
 * ## What one call does, in order
 *
 * - **Resolve** the session UUID through {@see ExpressCheckoutService::resolveSessionId()}. An
 *   unknown UUID is refused as {@see SessionNotFoundException} before any shipping logic runs, so
 *   the route cannot be used as a free pricing oracle by anyone who guesses at it.
 * - **Check** the session ID the Wallee Portal put in the body, when it put one,
 *   against the ID the UUID resolved to. The two name the same session by construction; a
 *   disagreement is a misrouted or tampered request, and is refused as
 *   {@see InvalidShippingCallbackException}.
 * - **Require** the country and the currency. Without them nothing can be quoted, so a request
 *   missing either is refused as {@see InvalidShippingCallbackException} before the provider runs.
 * - **Translate** the wire payload into a {@see ShippingOptionsRequest}, which speaks domain
 *   vocabulary. Shop plugin code never sees the raw body.
 * - **Ask** the shop plugin's {@see ShippingOptionsProviderInterface} and return its answer as is.
 *
 * ## Declines come back, failures are thrown
 *
 * A business decline — "we do not ship there" — is an answer like any other, and the shop
 * plugin's controller emits it with **HTTP 200** so the wallet can show a graceful message.
 * Only technical failures leave as exceptions: {@see SessionNotFoundException} for a UUID this shop
 * never issued and {@see InvalidShippingCallbackException} for a request it cannot quote for, both
 * of which the controller answers with a **4xx**, and {@see ExpressCheckoutException} for
 * everything the shop could not answer at all, which is a **5xx**. PluginCore has no output layer,
 * so the status line is the controller's; this class only makes the outcomes impossible to
 * confuse.
 *
 * ## It must stay a pure function
 *
 * The Wallee Portal fires this callback on every address edit and every retry, so
 * one checkout produces many calls and nothing in the chain may write. This class reads from
 * persistence and never writes to it, and the provider contract forbids writing on the shop
 * plugin's side. The same request therefore produces the same answer, however often it arrives.
 *
 * ## Why this class is final
 *
 * Every protection here is a step that runs before the provider is asked. A subclass that could
 * override the resolution, or skip the comparison, would remove that protection without any call
 * failing. Shop plugins compose: the persistence adapter and the provider are the extension points.
 *
 * ## What the shop plugin still owns
 *
 * The route, the throttling on it and the HTTP status. The route is public and unauthenticated —
 * nothing but the unguessable UUID protects it — so a shop plugin **must rate limit it** before
 * handing the request over; the UUID makes the route hard to find and does nothing to limit how
 * often a found route is called.
 */
#[LogContext(domain: 'express_checkout', subdomain: 'shipping_callback')]
final class ShippingCallbackHandler
{
    use DomainLoggerTrait;

    /**
     * The body fields the Wallee Portal sends on a shipping callback.
     *
     * Published so a shop plugin writing a test double, or a shop wrapping a framework request by
     * hand, does not copy string literals out of this file. These names are the callback's
     * documented wire contract; the SDK carries no model for this direction, so there is nothing
     * generated to reference instead. Everything the address fields map onto is spelled out in
     * {@see addressFrom()}.
     */
    public const FIELD_SESSION_ID = 'expressCheckoutId';
    public const FIELD_REQUEST_ID = 'requestId';
    public const FIELD_COUNTRY_CODE = 'countryCode';
    public const FIELD_POSTAL_CODE = 'postalCode';
    public const FIELD_CITY = 'city';
    public const FIELD_STREET = 'street';
    public const FIELD_STATE = 'state';
    public const FIELD_CURRENCY = 'currency';
    public const FIELD_LANGUAGE = 'language';

    /**
     * @param ExpressCheckoutService $service The Express Checkout entry point, used to resolve the
     *        inbound UUID. Resolution lives there because both inbound surfaces — this callback
     *        and the post-approval redirect — must refuse an unknown UUID in exactly the same way,
     *        and one implementation is how they are kept in agreement.
     * @param ShippingOptionsProviderInterface $provider The shop plugin's shipping engine, behind
     *        its port. The only thing in this class that computes anything.
     * @param LoggerInterface $logger The system logger.
     */
    public function __construct(
        private readonly ExpressCheckoutService $service,
        private readonly ShippingOptionsProviderInterface $provider,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Answers one shipping callback.
     *
     * The session UUID is a separate parameter rather than something read out of the request: it
     * travels in the callback URL, which the shop plugin's router has already taken apart, and
     * {@see Request} carries headers and body only. Turning the raw route parameter into a
     * {@see SessionUuid} is the shop plugin's one job before calling — the factory rejects anything
     * that is not a canonical UUID, which a controller answers with a 400.
     *
     * @param SessionUuid $sessionUuid The UUID the callback URL arrived with.
     * @param Request $request The callback as the shop plugin's framework received it, wrapped
     *        through one of the {@see Request} factories.
     * @return string The response body: the provider's options or its business decline, as JSON
     *         in the shape the callback documentation specifies. Either way the controller emits
     *         it with HTTP 200 and `Content-Type: application/json`, unchanged.
     * @throws SessionNotFoundException If this shop never issued that UUID. Answer with a 4xx, never
     *         a 5xx: the route is public and this is the expected shape of unrecognised traffic.
     * @throws InvalidShippingCallbackException If the body names a different session than the UUID
     *         resolves to, or lacks the country or the currency. Answer with a 4xx.
     * @throws ExpressCheckoutException If the shop could not answer at all — the lookup failed or
     *         the shipping engine crashed. Answer with a 5xx.
     */
    public function handle(SessionUuid $sessionUuid, Request $request): string
    {
        $requestId = $this->stringField($request, self::FIELD_REQUEST_ID);
        $sessionId = null;

        try {
            // Resolved before anything else is read from the body. Nothing below this line may run
            // for a UUID this shop did not issue, and the service already logs the refusal at the
            // level unrecognised public traffic deserves.
            $sessionId = $this->service->resolveSessionId($sessionUuid);

            $this->assertBodyNamesTheResolvedSession($request, $sessionId);

            $address = $this->addressFrom($request);
            $currency = $this->stringField($request, self::FIELD_CURRENCY);
            $language = $this->stringField($request, self::FIELD_LANGUAGE);

            if ($address->country === null || $currency === null) {
                $this->logger->warning("Express Checkout shipping callback lacks a required field.", [
                    'sessionId' => $sessionId,
                    'requestId' => $requestId,
                    'hasCountryCode' => $address->country !== null,
                    'hasCurrency' => $currency !== null,
                ]);

                throw new InvalidShippingCallbackException(
                    "Express Checkout shipping callback for session {$sessionId} lacks the country or the currency.",
                );
            }

            try {
                $currencyCode = new CurrencyCode($currency);
            } catch (\InvalidArgumentException) {
                throw new InvalidShippingCallbackException(
                    "Express Checkout shipping callback for session {$sessionId} names no valid currency.",
                );
            }

            $this->logger->debug("Express Checkout shipping callback received.", [
                'sessionId' => $sessionId,
                'requestId' => $requestId,
                'countryCode' => $address->country,
                'currency' => $currencyCode->value,
                'language' => $language,
            ]);

            $result = $this->provider->provide(new ShippingOptionsRequest(
                $sessionUuid->value,
                $currencyCode,
                $language,
                $address,
            ));

            $this->logger->debug("Express Checkout shipping callback answered.", [
                'sessionId' => $sessionId,
                'requestId' => $requestId,
                'declined' => $result->isDeclined(),
                'errorCode' => $result->error?->code->value,
                'optionCount' => count($result->shippingOptions),
            ]);

            return json_encode($result, JSON_THROW_ON_ERROR);
        } catch (SessionNotFoundException|InvalidShippingCallbackException $e) {
            // Already reported where it was decided, at warning level. Logging it again here as an
            // error would turn bad requests into pages.
            throw $e;
        } catch (\Throwable $e) {
            // The session UUID is deliberately absent from this context. It identifies an
            // unauthenticated route, and a log line is the wrong place for it (§6.4).
            $this->logger->error("Express Checkout shipping callback failed.", [
                'sessionId' => $sessionId,
                'requestId' => $requestId,
                'exception' => $e,
            ]);

            if ($e instanceof ExpressCheckoutException) {
                throw $e;
            }

            // A ShippingException from the provider lands here too: the shipping domain knows
            // nothing of Express Checkout, so its failure is translated into this domain's own.

            throw new ExpressCheckoutException(
                "Unable to answer the Express Checkout shipping callback for session {$sessionId}: " . $e->getMessage(),
                new LocalizedString("Delivery options could not be determined."),
                $e,
            );
        }
    }

    /**
     * Refuses a body whose session ID disagrees with the one the UUID resolved to.
     *
     * The UUID is the credential and the resolved ID is authoritative; the body's copy is a
     * cross-check, not a second source. A body without one is accepted — the callback contract
     * documents the field, but this class does not depend on it — while a body naming a *different*
     * session is refused outright, because quoting for it would answer a request the UUID never
     * authorised.
     *
     * @param Request $request The inbound callback.
     * @param int $sessionId The session the UUID resolved to.
     * @throws InvalidShippingCallbackException If the body names another session, or something
     *         that is not a session ID at all.
     */
    private function assertBodyNamesTheResolvedSession(Request $request, int $sessionId): void
    {
        $declared = $request->get(self::FIELD_SESSION_ID);

        if ($declared === null || $declared === '') {
            return;
        }

        // Accepts the integer and its decimal string form, and nothing looser: a float, a padded
        // or signed string, or an array is not a session ID that happens to be formatted oddly.
        $isInteger = is_int($declared)
            || (is_string($declared) && preg_match('/^(0|[1-9][0-9]*)$/', $declared) === 1);

        if (!$isInteger || (int)$declared !== $sessionId) {
            $this->logger->warning("Express Checkout shipping callback body names a different session.", [
                'sessionId' => $sessionId,
                'declaredSessionId' => is_scalar($declared) ? (string)$declared : gettype($declared),
            ]);

            throw new InvalidShippingCallbackException(
                "Express Checkout shipping callback body names a different session than the one its UUID resolved to ({$sessionId}).",
            );
        }
    }

    /**
     * Builds the wallet's partial delivery address from the callback body.
     *
     * Wallets withhold detail until payment is approved, so most fields are usually missing and
     * that is normal: the provider is documented to quote from whatever is present. The country is
     * the one field the handler requires, and it checks that separately.
     *
     * The wire names differ from the domain's — `countryCode` is {@see Address::$country},
     * `postalCode` is {@see Address::$postcode}, `state` is {@see Address::$postalState} — and this
     * is the only place the two meet.
     *
     * @param Request $request The inbound callback.
     * @return Address The address as far as the wallet disclosed it, sanitized.
     */
    private function addressFrom(Request $request): Address
    {
        $address = new Address();
        $address->country = $this->stringField($request, self::FIELD_COUNTRY_CODE);
        $address->postcode = $this->stringField($request, self::FIELD_POSTAL_CODE);
        $address->city = $this->stringField($request, self::FIELD_CITY);
        $address->street = $this->stringField($request, self::FIELD_STREET);
        $address->postalState = $this->stringField($request, self::FIELD_STATE);
        $address->sanitize();

        return $address;
    }

    /**
     * Reads one body field as a trimmed string, or null when it is absent, blank or not scalar.
     *
     * The body is untrusted input on a public route. A field that arrives as an array or an object
     * is not coerced into something that looks like a value; it is treated as not sent.
     *
     * @param Request $request The inbound callback.
     * @param string $field The body key.
     * @return string|null The value, or null.
     */
    private function stringField(Request $request, string $field): ?string
    {
        $value = $request->get($field);

        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string)$value);

        return $value === '' ? null : $value;
    }
}
