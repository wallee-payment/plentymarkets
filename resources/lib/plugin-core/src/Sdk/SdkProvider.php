<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

use Wallee\PluginCore\SharedKernel\AbstractDomainException;
use Wallee\PluginCore\SharedKernel\CacheInterface;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Sdk\Exception\ConnectionCheckException;
use Wallee\PluginCore\Settings\Settings;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Configuration as SdkConfiguration;
use Wallee\Sdk\Service\SpacesService as SdkSpacesService;

class SdkProvider implements RequestHeaderAwareInterface
{
    /**
     * Header name prefixes the SDK sets itself: authentication and SDK identification.
     */
    private const RESERVED_HEADER_PREFIXES = ['x-mac-', 'x-meta-sdk-'];

    /**
     * Header names PluginCore sets itself to identify the shop system and plugin.
     */
    private const RESERVED_HEADERS = [
        ClientMetadata::HEADER_PLUGIN_VERSION,
        ClientMetadata::HEADER_SHOP_SYSTEM,
        ClientMetadata::HEADER_SHOP_SYSTEM_AND_VERSION,
        ClientMetadata::HEADER_SHOP_SYSTEM_VERSION,
    ];

    /**
     * The largest page the Portal's search endpoints accept.
     *
     * Every paginated search validates `limit` against this value and rejects
     * anything above it before the request is even sent, so it is a hard ceiling
     * rather than a tuning knob. It is also worth setting explicitly on every
     * call: omitting `limit` does not mean "no limit", it falls back to the
     * API's default page of 10 and silently truncates the result.
     *
     * Note that `offset` is capped separately, at 10000, so a search cannot page
     * beyond roughly that many records however small the pages are.
     */
    public const MAX_PAGE_SIZE = 100;

    /**
     * HTTP status code an `ApiException` carries when the SDK's HTTP client never
     * received a response at all (DNS/connection/TLS failure) — see {@see isRetryable()}.
     */
    private const HTTP_STATUS_NO_RESPONSE = 0;

    /** HTTP status code the API answers with when authentication fails. */
    private const HTTP_STATUS_UNAUTHORIZED = 401;

    /** HTTP status code the API answers with when a record does not exist or is not accessible. */
    private const HTTP_STATUS_NOT_FOUND = 404;

    /** HTTP status code for a Bad Gateway response. */
    private const HTTP_STATUS_BAD_GATEWAY = 502;

    /** HTTP status code for a Service Unavailable response. */
    private const HTTP_STATUS_SERVICE_UNAVAILABLE = 503;

    /** HTTP status code for a Gateway Timeout response. */
    private const HTTP_STATUS_GATEWAY_TIMEOUT = 504;

    /**
     * HTTP status codes that indicate a gateway/infrastructure failure rather than a
     * rejection of the request itself (e.g. a brief load balancer or CDN hiccup in front
     * of the Wallee Portal), so a retry is expected to succeed once the
     * outage clears.
     */
    private const RETRYABLE_HTTP_STATUS_CODES = [
        self::HTTP_STATUS_BAD_GATEWAY,
        self::HTTP_STATUS_SERVICE_UNAVAILABLE,
        self::HTTP_STATUS_GATEWAY_TIMEOUT,
    ];

    private SdkConfiguration $configuration;
    /** @var array<class-string<object>, object> */
    private array $serviceInstances = [];

    /**
     * Initializes the SDK Provider with the given settings.
     *
     * It sets up the SDK Configuration, including authentication credentials and
     * the "Smart URL" logic for the API host.
     *
     * @param Settings $settings
     * @param ClientMetadataProviderInterface|null $clientMetadataProvider Identifies the
     *        shop system and plugin to the Wallee Portal. Optional: without one, calls carry no
     *        identification headers and work exactly as before.
     * @param CacheInterface|null $cache A PSR-16 cache a client may supply to enable
     *        caching for whichever gateways opt into it (see
     *        {@see \Wallee\PluginCore\SharedKernel\CacheAwareTrait}). Entirely
     *        optional: without one, every gateway falls through to an uncached call and
     *        behaves exactly as before this parameter existed.
     */
    public function __construct(
        private readonly Settings $settings,
        ?ClientMetadataProviderInterface $clientMetadataProvider = null,
        private readonly ?CacheInterface $cache = null,
    ) {
        // V2 uses SdkConfiguration
        $this->configuration = new SdkConfiguration($settings->getUserId(), $settings->getApiKey());

        $clientMetadata = $clientMetadataProvider?->getClientMetadata();
        if ($clientMetadata !== null) {
            // This SDK exposes defaults as one array and setting it replaces the lot, so
            // merge rather than assign: the configuration already carries the SDK's own
            // x-meta-sdk-* headers, and overwriting them would strip its identification.
            $this->configuration->setDefaultHeaders(
                array_merge($this->configuration->getDefaultHeaders(), $clientMetadata->toHeaders()),
            );
        }

        $baseUrl = $settings->getBaseUrl();
        if (!empty($baseUrl)) {
            $host = $baseUrl;
            // Ensure protocol is present
            if (!str_starts_with($host, 'http://') && !str_starts_with($host, 'https://')) {
                $host = 'https://' . $host;
            }
            // Smart URL Logic: Check for path (URI), append /api/v2.0 if missing
            $parts = parse_url($host);
            if (!isset($parts['path']) || $parts['path'] === '' || $parts['path'] === '/') {
                $host = rtrim($host, '/') . '/api/v2.0';
            }
            $this->configuration->setHost($host);
        }

        // Set global default configuration to avoid TypeError in ObjectSerializer which relies on it
        SdkConfiguration::setDefaultConfiguration($this->configuration);
    }

    /**
     * Returns the SDK configuration.
     *
     * This allows consumer applications to reuse the same configured SDK instance
     * and avoid duplicating the host URL formatting logic.
     *
     * @return SdkConfiguration
     */
    public function getConfiguration(): SdkConfiguration
    {
        return $this->configuration;
    }

    /**
     * Returns the client-supplied cache, or null when none was configured.
     *
     * Nullable by design: a gateway using {@see \Wallee\PluginCore\SharedKernel\CacheAwareTrait}
     * checks this and falls through to an uncached call when it is null, so
     * caching stays strictly opt-in from the client's side.
     *
     * @return CacheInterface|null The configured cache, or null.
     */
    public function getCache(): ?CacheInterface
    {
        return $this->cache;
    }

    /**
     * Returns a copy of this provider whose API calls carry an extra header.
     *
     * The copy has its own SDK configuration, so the header goes with the calls made through
     * the copy only; this provider is left unchanged. Calls can be chained to add
     * several headers.
     *
     * @param string $name The header name. It must start with `x-` and contain only
     *        letters, digits and hyphens; it is lowercased. Headers that authenticate
     *        the call or identify the SDK, shop system or plugin cannot be set.
     * @param string $value The header value, on a single line.
     * @return static A copy of this provider carrying the header.
     * @throws \InvalidArgumentException If the name is not allowed or the value spans lines.
     */
    public function withHeader(string $name, string $value): static
    {
        $name = strtolower(trim($name));
        if (preg_match('/^x-[a-z0-9-]+$/', $name) !== 1) {
            throw new \InvalidArgumentException("Header '{$name}' is not allowed: a custom header name starts with 'x-' and contains only letters, digits and hyphens.");
        }
        foreach (self::RESERVED_HEADER_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                throw new \InvalidArgumentException("Header '{$name}' is not allowed: it is set by the SDK.");
            }
        }
        if (in_array($name, self::RESERVED_HEADERS, true)) {
            throw new \InvalidArgumentException("Header '{$name}' is not allowed: it is set by PluginCore.");
        }
        if (preg_match('/[\r\n]/', $value) === 1) {
            throw new \InvalidArgumentException("The value of header '{$name}' must be on a single line.");
        }

        $copy = clone $this;
        // The cloned configuration keeps this one's settings and default headers. SDK
        // services are bound to the configuration they were created with, so the copy
        // creates its own.
        $copy->configuration = clone $this->configuration;
        $copy->configuration->setDefaultHeaders(array_merge($this->configuration->getDefaultHeaders(), [$name => $value]));
        $copy->serviceInstances = [];

        return $copy;
    }

    /**
     * Gets or creates an instance of the requested SDK service.
     * @param class-string<T> $serviceClassName
     * @return T
     * @template T of object
     */
    public function getService(string $serviceClassName): object
    {
        if (!isset($this->serviceInstances[$serviceClassName])) {
            if (!class_exists($serviceClassName) || !method_exists($serviceClassName, '__construct')) {
                throw new \InvalidArgumentException("Invalid SDK service class provided: {$serviceClassName}");
            }
            // V2 Services take SdkConfiguration as first argument
            $this->serviceInstances[$serviceClassName] = new $serviceClassName($this->configuration);
        }
        return $this->serviceInstances[$serviceClassName];
    }

    /**
     * Creates an SDK service whose requests all carry the given `Accept-Language` header.
     *
     * API V2 resolves localized fields to the single language named by
     * `Accept-Language`, and the generated services take no per-request headers:
     * they read the configuration's default headers whenever they build a request.
     * The service therefore gets its own copy of the configuration, so the header
     * never reaches the shared configuration or the services {@see getService()}
     * hands out. The copy keeps every existing default header, including the SDK's
     * own `x-meta-sdk-*` headers and the client metadata headers.
     *
     * A new instance is built on every call, so it reflects the shared configuration
     * as it is at that moment.
     *
     * @param class-string<T> $serviceClassName
     * @param string $locale The locale to request, e.g. `de-DE`.
     * @return T
     * @template T of object
     */
    public function getLocalizedService(string $serviceClassName, string $locale): object
    {
        if (!class_exists($serviceClassName) || !method_exists($serviceClassName, '__construct')) {
            throw new \InvalidArgumentException("Invalid SDK service class provided: {$serviceClassName}");
        }

        $configuration = clone $this->configuration;
        $configuration->setDefaultHeaders(
            array_merge($configuration->getDefaultHeaders(), ['Accept-Language' => $locale]),
        );

        return new $serviceClassName($configuration);
    }

    /**
     * Gets the configured Space ID.
     *
     * Resolved on demand rather than in the constructor, so a consumer that only
     * reads non-space-scoped data — the Wallee Portal's global reference data, say — can
     * build a provider without configuring a space at all. A missing or invalid
     * Space ID therefore surfaces here, when something actually asks for one.
     *
     * @return int The configured Space ID.
     * @throws \InvalidArgumentException If no valid Space ID is configured.
     */
    public function getSpaceId(): int
    {
        return $this->settings->getSpaceId();
    }

    /**
     * Wraps a raw SDK failure in a typed domain exception.
     *
     * Every gateway turns transport-level failures into its own domain exception, and
     * they were all building the same message by hand. Composing it here keeps that
     * format in one place; the gateway still owns the decision of *which* exception
     * type to raise, and its own logging.
     *
     * Static because it reads no instance state — it only formats. That also keeps it
     * out of reach of a mocked SdkProvider, so a gateway test asserting on a domain
     * exception exercises the real formatter instead of a stub.
     *
     * Constrained to {@see AbstractDomainException} rather than plain \Exception: the
     * constructor called below takes a LocalizedString where \Exception takes an int
     * code, so a looser bound would let a class through that cannot be built this way.
     *
     * @template T of AbstractDomainException
     * @param \Throwable $exception The SDK failure to wrap, kept as the previous throwable.
     * @param class-string<T> $exceptionClass The domain exception to instantiate.
     * @param string $operation The SDK operation name, for the message.
     * @param array<string, mixed> $context Identifying context, e.g. spaceId and transactionId.
     * @param string $clientMessage The user-facing message, wrapped in a LocalizedString.
     * @return T The domain exception, ready for the caller to throw.
     */
    public static function wrapException(
        \Throwable $exception,
        string $exceptionClass,
        string $operation,
        array $context,
        string $clientMessage,
    ): AbstractDomainException {
        $contextString = self::describeContext($context);
        $failure = self::describeFailure($exception);

        $message = $contextString === ''
            ? sprintf('Operation %s failed: %s', $operation, $failure)
            : sprintf('Operation %s failed for [%s]: %s', $operation, $contextString, $failure);

        $domainException = new $exceptionClass(
            $message,
            new LocalizedString($clientMessage),
            $exception,
        );

        // Classified here rather than in each gateway so that every domain reports a
        // retryable failure the same way. A gateway can still add causes only it can
        // recognise — a version conflict, say — by calling withRetryable() itself.
        if (self::isRetryable($exception)) {
            $domainException->withRetryable(true);
        }

        return $domainException;
    }

    /**
     * Whether an SDK failure is retryable, so retrying the same request may succeed.
     *
     * That is a connection error or a timeout (code 0 on an ApiException: no HTTP
     * response was received), or a 502/503/504 from the infrastructure in front of the
     * Wallee Portal. The Portal may still have processed the request, so a
     * request that moves money has to be retried with the same external ID. Everything
     * else is treated as terminal, which is the safe default — retrying a rejected
     * request only repeats the rejection.
     *
     * @param \Throwable $exception The SDK failure to classify.
     * @return bool True when the failure is retryable.
     */
    private static function isRetryable(\Throwable $exception): bool
    {
        if (!$exception instanceof ApiException) {
            return false;
        }

        return $exception->getCode() === self::HTTP_STATUS_NO_RESPONSE
            || in_array($exception->getCode(), self::RETRYABLE_HTTP_STATUS_CODES, true);
    }

    /**
     * Builds the domain exception for a raw SDK response the gateway cannot interpret.
     *
     * Complements {@see wrapException()}: that one wraps a thrown failure, this one
     * covers the case where the SDK call itself succeeded but returned a shape the
     * gateway does not recognise. Nothing threw, so there is no previous throwable —
     * the failure originates in the response itself, not in an exception from the SDK.
     *
     * @template T of AbstractDomainException
     * @param class-string<T> $exceptionClass The domain exception to instantiate.
     * @param string $operation The SDK operation name, for the message.
     * @param array<string, mixed> $context Identifying context, e.g. spaceId and transactionId.
     * @param string $clientMessage The user-facing message, wrapped in a LocalizedString.
     * @return T The domain exception, ready for the caller to throw.
     */
    public static function unexpectedResponseException(
        string $exceptionClass,
        string $operation,
        array $context,
        string $clientMessage,
    ): AbstractDomainException {
        $contextString = self::describeContext($context);

        $message = $contextString === ''
            ? sprintf('Unexpected response for operation %s', $operation)
            : sprintf('Unexpected response for operation %s [%s]', $operation, $contextString);

        return new $exceptionClass($message, new LocalizedString($clientMessage));
    }

    /**
     * Extracts the API's own explanation from a response body.
     *
     * The body is the raw JSON text or an already decoded object or array; the
     * explanation is its `message` field.
     *
     * @return string|null The message, or null when the body carries none.
     */
    private static function apiMessage(mixed $body): ?string
    {
        if (is_string($body)) {
            $body = json_decode($body, true);
        }

        if (is_object($body)) {
            $message = method_exists($body, 'getMessage') ? $body->getMessage() : ($body->message ?? null);
        } else {
            $message = is_array($body) ? ($body['message'] ?? null) : null;
        }

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    /**
     * Describes a failure for an exception message.
     *
     * For an API rejection, the API's own message with the HTTP status, e.g.
     * `[422] Only transactions in states ... are allowed to be refunded.`: the HTTP
     * client's message cuts the response body short, often before that explanation.
     * Any other failure keeps its own message.
     */
    private static function describeFailure(\Throwable $exception): string
    {
        if ($exception instanceof ApiException) {
            $apiMessage = self::apiMessage($exception->getResponseBody());
            if ($apiMessage !== null) {
                return sprintf('[%d] %s', $exception->getCode(), $apiMessage);
            }
        }

        return $exception->getMessage();
    }

    /**
     * Checks whether the configured API credentials give access to the configured space.
     *
     * Use it when the merchant saves or tests the plugin's settings. It does not check
     * the user's permissions for single operations, such as creating refunds.
     *
     * @return ConnectionStatus The outcome of the check.
     * @throws ConnectionCheckException If the check could not be done, e.g. because the API could not be reached.
     * @throws \InvalidArgumentException If no valid Space ID is configured.
     */
    public function checkConnection(): ConnectionStatus
    {
        $spaceId = $this->getSpaceId();

        try {
            $this->getService(SdkSpacesService::class)->getSpacesId($spaceId);

            return ConnectionStatus::CONNECTED;
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->getCode() === self::HTTP_STATUS_UNAUTHORIZED) {
                return ConnectionStatus::INVALID_CREDENTIALS;
            }
            // The space does not exist or the user has no access to it.
            if ($e instanceof ApiException && $e->getCode() === self::HTTP_STATUS_NOT_FOUND) {
                return ConnectionStatus::SPACE_NOT_ACCESSIBLE;
            }

            throw self::wrapException(
                $e,
                ConnectionCheckException::class,
                'checkConnection',
                ['spaceId' => $spaceId],
                'The connection could not be checked. Please try again or contact support.',
            );
        }
    }

    /**
     * Renders identifying context as a readable `key=value` list for an exception message.
     *
     * Only scalars are rendered; anything else has no useful short form and would make
     * the message harder to read rather than easier.
     *
     * @param array<string, mixed> $context Identifying context.
     * @return string A description such as `spaceId=42, transactionId=1234`.
     */
    private static function describeContext(array $context): string
    {
        $parts = [];

        foreach ($context as $key => $value) {
            if (is_scalar($value)) {
                $parts[] = $key . '=' . (string)$value;
            }
        }

        return implode(', ', $parts);
    }
}
