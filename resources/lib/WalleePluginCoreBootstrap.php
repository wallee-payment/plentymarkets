<?php
use Wallee\PluginCore\Document\DocumentService;
use Wallee\PluginCore\Document\RenderedDocument;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Refund\Refund;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\DocumentGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\RefundGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\TransactionGateway;
use Wallee\PluginCore\Settings\DefaultSettingsProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionService;

/**
 * Minimal settings provider fed straight from the raw credential parameters Plenty's
 * library-call sandbox hands to a resources/lib/*.php script (gatewayBasePath, apiUserId,
 * apiUserKey, spaceId) — the sandbox has no access to this plugin's normal config binding,
 * only to whatever WalleeSdkService::call() already injected into the params.
 */
class WalleeLibScriptSettingsProvider extends DefaultSettingsProvider
{

    private $baseUrl;

    private $userId;

    private $apiKey;

    private $spaceId;

    public function __construct($baseUrl, $userId, $apiKey, $spaceId)
    {
        $this->baseUrl = $baseUrl;
        $this->userId = $userId;
        $this->apiKey = $apiKey;
        $this->spaceId = $spaceId;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey !== null && $this->apiKey !== '' ? (string) $this->apiKey : null;
    }

    public function getUserId(): ?int
    {
        return $this->userId !== null && $this->userId !== '' ? (int) $this->userId : null;
    }

    public function getSpaceId(): ?int
    {
        return $this->spaceId !== null && $this->spaceId !== '' ? (int) $this->spaceId : null;
    }

    public function getBaseUrl(): ?string
    {
        return $this->baseUrl !== null && $this->baseUrl !== '' ? (string) $this->baseUrl : null;
    }
}

/**
 * Logger for plugin-core calls made inside the resources/lib/*.php sandbox, which has no
 * access to this plugin's normal Loggable trait. Writes to PHP's own error log so failures
 * are still visible to anyone with server-level log access; callers additionally inspect
 * the typed exceptions plugin-core throws for anything that must reach the shop's own logs.
 */
class WalleeLibScriptLogger implements LoggerInterface
{

    public function __toString(): string
    {
        return self::class;
    }

    public function emergency($message, array $context = []): void
    {
        $this->log('emergency', $message, $context);
    }

    public function alert($message, array $context = []): void
    {
        $this->log('alert', $message, $context);
    }

    public function critical($message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }

    public function error($message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function warning($message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function notice($message, array $context = []): void
    {
        $this->log('notice', $message, $context);
    }

    public function info($message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function debug($message, array $context = []): void
    {
        // Debug-level noise is not worth writing to the shared server error log.
    }

    public function log($level, $message, array $context = []): void
    {
        if ((string) $level === 'debug') {
            return;
        }
        error_log('wallee::PluginCore.' . (string) $level . ': ' . (string) $message . ' ' . json_encode($context));
    }
}

/**
 * Builds a fully-wired plugin-core object graph from the raw credential parameters passed
 * into a resources/lib/*.php script. These scripts run in Plenty's sandboxed "library call"
 * execution context, which has no access to the plugin's normal DI container (pluginApp()) —
 * only plain object construction, exactly like the legacy WalleeSdkHelper's
 * getApiClient() already did for the raw SDK's ApiClient. This is the equivalent wiring for
 * plugin-core's services.
 */
class WalleePluginCoreBootstrap
{

    public static function createSettings($gatewayBasePath, $userId, $apiKey, $spaceId): Settings
    {
        return new Settings(new WalleeLibScriptSettingsProvider($gatewayBasePath, $userId, $apiKey, $spaceId));
    }

    public static function createLogger(): LoggerInterface
    {
        return new WalleeLibScriptLogger();
    }

    public static function createTransactionService($gatewayBasePath, $userId, $apiKey, $spaceId): TransactionService
    {
        $settings = self::createSettings($gatewayBasePath, $userId, $apiKey, $spaceId);
        $logger = self::createLogger();
        $sdkProvider = new SdkProvider($settings);
        $gateway = new TransactionGateway($sdkProvider, $logger, $settings);
        $consistencyService = new LineItemConsistencyService($settings, $logger);
        return new TransactionService($gateway, $consistencyService, $logger);
    }

    public static function createRefundService($gatewayBasePath, $userId, $apiKey, $spaceId): RefundService
    {
        $logger = self::createLogger();
        $settings = self::createSettings($gatewayBasePath, $userId, $apiKey, $spaceId);
        $sdkProvider = new SdkProvider($settings);
        $gateway = new RefundGateway($sdkProvider, $logger);
        return new RefundService($gateway, self::createTransactionService($gatewayBasePath, $userId, $apiKey, $spaceId), $logger);
    }

    public static function createDocumentService($gatewayBasePath, $userId, $apiKey, $spaceId): DocumentService
    {
        $settings = self::createSettings($gatewayBasePath, $userId, $apiKey, $spaceId);
        $sdkProvider = new SdkProvider($settings);
        $gateway = new DocumentGateway($sdkProvider, self::createLogger());
        return new DocumentService($gateway);
    }

    /**
     * Converts a plugin-core Transaction domain object into the plain array shape every
     * caller of WalleeSdkService::call() has always consumed. Plenty's
     * sandboxed library-call boundary only transports plain scalars/arrays (the legacy SDK
     * integration already flattened every response via convertData() for the same reason),
     * so plugin-core's rich domain objects never cross it directly.
     *
     * @param Transaction $transaction
     * @return array
     */
    public static function transactionToArray(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'version' => $transaction->version,
            'state' => $transaction->state->value,
            'merchantReference' => $transaction->merchantReference,
            'currency' => $transaction->currency,
            'customerId' => $transaction->customerId,
            'authorizationAmount' => $transaction->authorizedAmount,
            'refundedAmount' => $transaction->refundedAmount,
            'metaData' => $transaction->metaData,
            'createdOn' => self::formatDateTime($transaction->createdOn),
            'authorizedOn' => self::formatDateTime($transaction->authorizedOn),
            'completedOn' => self::formatDateTime($transaction->completedOn),
            'failedOn' => self::formatDateTime($transaction->failedOn),
            'userFailureMessage' => $transaction->userFailureMessage?->getDefault() ?: null,
        ];
    }

    /**
     * Converts a plugin-core Refund domain object into the plain array shape every caller
     * has always consumed, including the nested 'transaction' sub-array (the raw SDK's
     * Refund model embedded the full transaction; plugin-core's Refund only carries
     * transactionId, so the parent transaction must be supplied separately when needed).
     *
     * @param Refund $refund
     * @param Transaction|null $parentTransaction
     * @return array
     */
    public static function refundToArray(Refund $refund, ?Transaction $parentTransaction = null): array
    {
        $result = [
            'id' => $refund->id,
            'state' => $refund->state->value,
            'amount' => $refund->amount,
            'externalId' => $refund->externalId,
            'transactionId' => $refund->transactionId,
            'createdOn' => self::formatDateTime($refund->createdOn),
            'failedOn' => self::formatDateTime($refund->failedOn),
        ];

        if ($parentTransaction !== null) {
            $result['transaction'] = self::transactionToArray($parentTransaction);
        }

        return $result;
    }

    /**
     * Converts a plugin-core RenderedDocument into the plain array shape callers have
     * always consumed (base64-encoded data, matching the legacy SDK's wire format).
     *
     * @param RenderedDocument $document
     * @return array
     */
    public static function documentToArray(RenderedDocument $document): array
    {
        return [
            'title' => $document->title,
            'mimeType' => $document->mimeType,
            'data' => base64_encode($document->data),
        ];
    }

    private static function formatDateTime(?\DateTimeImmutable $dateTime): ?string
    {
        return $dateTime?->format('Y-m-d\TH:i:sP');
    }
}
