<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV2;

use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutGatewayInterface;
use Wallee\PluginCore\ExpressCheckout\SessionCreation;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\ExpressCheckoutSessionMapperTrait;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\Sdk\Model\ExpressCheckoutSession as SdkExpressCheckoutSession;
use Wallee\Sdk\Model\ExpressCheckoutSessionCreateResponse as SdkExpressCheckoutSessionCreateResponse;
use Wallee\Sdk\Model\ExpressCheckoutSessionProcessResponse as SdkExpressCheckoutSessionProcessResponse;
use Wallee\Sdk\Service\ExpressCheckoutSessionService as SdkExpressCheckoutSessionService;

/**
 * The Express Checkout anti-corruption layer: the only class here allowed to name an SDK type.
 *
 * Everything above it — the services, the callback handler, the shop plugin — is written against
 * {@see ExpressCheckoutGatewayInterface} and the domain's own types, so the API's Express Checkout
 * surface can change without any of them noticing. It has changed before: models changed shape
 * between releases, and one release withdrew the feature before it returned as a session API.
 * Confining it to one file is what makes that survivable.
 *
 * Every response is a union of the expected model and an error model, and every field on it is
 * optional, so each value the domain requires is checked here instead of being dereferenced on
 * trust. A response the domain cannot be built from is an {@see ExpressCheckoutException}, never a
 * null or an invented value: a caller that cannot read a session must stop.
 *
 * The space comes from {@see SdkProvider}, which is also where host and credential resolution
 * live, so no operation accepts a space ID.
 */
#[LogContext(domain: 'express_checkout')]
class ExpressCheckoutGateway implements ExpressCheckoutGatewayInterface
{
    use RequestHeaderAwareTrait;
    use DomainLoggerTrait;
    use ExpressCheckoutSessionMapperTrait;

    /**
     * The user-facing message for every failure in this gateway.
     *
     * One message for all of them on purpose: the customer can act on exactly one thing — paying
     * the ordinary way instead — and which API operation failed is not their problem. The detail
     * belongs in the technical message and the log context, where it is of use.
     */
    private const CLIENT_MESSAGE = 'Express Checkout is currently unavailable. Please continue with the regular checkout.';

    /**
     * @param SdkProvider $sdkProvider The configured SDK provider, which also resolves the space.
     * @param LoggerInterface $logger The logger instance.
     */
    public function __construct(
        private SdkProvider $sdkProvider,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * @inheritDoc
     */
    public function createSession(
        ExpressCheckoutContext $context,
        SessionUuid $sessionUuid,
    ): SessionCreation {
        $spaceId = $this->sdkProvider->getSpaceId();

        return $this->call(
            'postExpressCheckoutSessions',
            ['spaceId' => $spaceId],
            function (string $operation, array $logContext) use ($context, $sessionUuid, $spaceId): SessionCreation {
                $response = $this->getSessionService()->postExpressCheckoutSessions($spaceId, $this->mapToSdkSessionCreate($context));

                $creation = $response instanceof SdkExpressCheckoutSessionCreateResponse
                    ? $this->mapToSessionCreation($response, $sessionUuid)
                    : null;

                if ($creation === null) {
                    throw $this->unexpectedResponse($response, $operation, $logContext);
                }

                return $creation;
            },
        );
    }

    /**
     * @inheritDoc
     */
    public function readSession(int $sessionId): ExpressCheckoutSession
    {
        $spaceId = $this->sdkProvider->getSpaceId();

        return $this->call(
            'getExpressCheckoutSessionsId',
            ['spaceId' => $spaceId, 'sessionId' => $sessionId],
            function (string $operation, array $logContext) use ($sessionId, $spaceId): ExpressCheckoutSession {
                $response = $this->getSessionService()->getExpressCheckoutSessionsId($sessionId, $spaceId);

                $session = $response instanceof SdkExpressCheckoutSession
                    ? $this->mapToExpressCheckoutSession($response, $spaceId)
                    : null;

                if ($session === null) {
                    throw $this->unexpectedResponse($response, $operation, $logContext);
                }

                return $session;
            },
        );
    }

    /**
     * @inheritDoc
     */
    public function processSession(
        int $sessionId,
        string $merchantReference,
        Url $successUrl,
        Url $failureUrl,
    ): Url {
        $spaceId = $this->sdkProvider->getSpaceId();

        return $this->call(
            'postExpressCheckoutSessionsIdProcess',
            ['spaceId' => $spaceId, 'sessionId' => $sessionId, 'merchantReference' => $merchantReference],
            function (string $operation, array $logContext) use ($sessionId, $merchantReference, $successUrl, $failureUrl, $spaceId): Url {
                $response = $this->getSessionService()->postExpressCheckoutSessionsIdProcess(
                    $sessionId,
                    $spaceId,
                    $this->mapToSdkProcessDetails($merchantReference, $successUrl, $failureUrl),
                );

                $redirectUrl = $response instanceof SdkExpressCheckoutSessionProcessResponse
                    ? $response->getRedirectUrl()
                    : null;

                if ($redirectUrl === null || trim($redirectUrl) === '') {
                    throw $this->unexpectedResponse($response, $operation, $logContext);
                }

                try {
                    return new Url($redirectUrl);
                } catch (\InvalidArgumentException $e) {
                    throw $this->unexpectedResponse($response, $operation, $logContext, $e);
                }
            },
        );
    }

    /**
     * Runs one SDK operation with the logging and failure translation every operation shares.
     *
     * A failure this layer already raised — an unusable response — is passed on as it is: it was
     * logged where it was detected, and re-wrapping it would bury the reason under a second
     * message. Anything else the SDK throws is logged and wrapped, which is also where a lost
     * connection is marked retryable.
     *
     * @template T
     * @param string $operation The SDK operation name, for log context.
     * @param array<string, mixed> $logContext Identifying context for the log records.
     * @param callable(string, array<string, mixed>): T $call The operation and its mapping.
     * @return T The mapped result.
     * @throws ExpressCheckoutException If the call fails or its response cannot be used.
     */
    private function call(string $operation, array $logContext, callable $call): mixed
    {
        $this->logger->debug('Calling Express Checkout operation.', ['operation' => $operation] + $logContext);

        try {
            return $call($operation, $logContext);
        } catch (ExpressCheckoutException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error(
                'Express Checkout operation failed.',
                ['operation' => $operation, 'errorMessage' => $e->getMessage(), 'exception' => $e] + $logContext,
            );

            throw SdkProvider::wrapException(
                $e,
                ExpressCheckoutException::class,
                $operation,
                $logContext,
                self::CLIENT_MESSAGE,
            );
        }
    }

    /**
     * Logs and builds the failure for a response this gateway cannot read.
     *
     * Separate from {@see SdkProvider::wrapException()}: nothing threw. The call succeeded and
     * came back in a shape the domain cannot be built from.
     *
     * A rejecting value object is reported through here as well, so $cause carries it into the
     * log. It is deliberately not passed on as the exception's previous: the cause is a local
     * validation failure, not something the SDK threw, and
     * {@see SdkProvider::unexpectedResponseException()} takes none for exactly that reason.
     *
     * @param mixed $response The raw SDK response, for its type.
     * @param string $operation The SDK operation name, for log context.
     * @param array<string, mixed> $context Identifying context for the log record.
     * @param \Throwable|null $cause The value object's complaint, when one is what detected this.
     * @return ExpressCheckoutException The failure to throw.
     */
    private function unexpectedResponse(
        mixed $response,
        string $operation,
        array $context,
        ?\Throwable $cause = null,
    ): ExpressCheckoutException {
        $this->logger->error(
            'Express Checkout operation returned an unexpected response.',
            ['operation' => $operation, 'responseType' => get_debug_type($response)]
            + ($cause === null ? [] : ['reason' => $cause->getMessage(), 'exception' => $cause])
            + $context,
        );

        return SdkProvider::unexpectedResponseException(
            ExpressCheckoutException::class,
            $operation,
            $context,
            self::CLIENT_MESSAGE,
        );
    }

    /**
     * The SDK service, from this gateway's own provider. Fetched on every call rather than
     * kept, so a copy made by {@see withHeader()} sends its header.
     */
    private function getSessionService(): SdkExpressCheckoutSessionService
    {
        return $this->sdkProvider->getService(SdkExpressCheckoutSessionService::class);
    }
}
