<?php
use Wallee\PluginCore\Document\DocumentService;
use Wallee\PluginCore\Document\RenderedDocument;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethodRepositoryInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethodService;
use Wallee\PluginCore\Refund\Refund;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\DocumentGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\PaymentMethodGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RefundGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\InvoiceGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\WebhookManagementGateway;
use Wallee\PluginCore\Settings\DefaultSettingsProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Transaction\Invoice\Invoice;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\Invoice\State as InvoiceState;
use Wallee\PluginCore\Transaction\State as TransactionState;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionPersistenceInterface;
use Wallee\PluginCore\Transaction\TransactionService;
use Wallee\PluginCore\Refund\State as RefundState;
use Wallee\PluginCore\Webhook\Command\WebhookCommandInterface;
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerInterface;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerRegistry;
use Wallee\PluginCore\Webhook\WebhookContext;
use Wallee\PluginCore\Webhook\WebhookService;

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
 * No-op transaction persistence for the resources/lib/*.php sandbox. The real session
 * write (storing the new transaction ID so a later request can find it) happens in
 * PaymentService.php, after it reads the transaction ID back out of this script's
 * returned array — the sandbox itself has no access to Plenty's session API. upsert()
 * requires a TransactionPersistenceInterface regardless, so this satisfies that contract
 * without duplicating the persistence PaymentService.php already does.
 */
class WalleeLibScriptTransactionPersistence implements TransactionPersistenceInterface
{

    public function persist(int $transactionId): void
    {
    }
}

/**
 * No-op payment method repository for the resources/lib/*.php sandbox. Only
 * PaymentMethodService::getPaymentMethods() is used here (to resolve
 * allowedPaymentMethodConfigurations), never synchronize() — so these methods are never
 * actually called, but the service's constructor requires an implementation regardless.
 */
class WalleeLibScriptPaymentMethodRepository implements PaymentMethodRepositoryInterface
{

    public function create(\Wallee\PluginCore\PaymentMethod\PaymentMethod $method, int $spaceId): void
    {
    }

    public function deactivateByExternalId(int $externalId, int $spaceId): void
    {
    }

    public function getExistingExternalIds(int $spaceId): array
    {
        return [];
    }

    public function update(\Wallee\PluginCore\PaymentMethod\PaymentMethod $method, int $spaceId): void
    {
    }
}

/**
 * Placeholder for the Phase 5 webhook-processing listeners. synchronizeWebhooks() (Phase 4,
 * webhook management) only reads the registry's entity/state keys to decide which Portal-side
 * listeners to install — it never calls getCommand() — so this satisfies the registry's
 * structural requirement until Phase 5 registers real Command-producing listeners here instead.
 */
class WalleePendingWebhookListener implements WebhookListenerInterface
{

    public function getCommand(WebhookContext $context): WebhookCommandInterface
    {
        throw new \LogicException('Webhook processing (Phase 5) is not implemented yet.');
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
        // Named arguments: RefundService gained a required $invoiceService parameter after
        // this call was first written, which silently fed $logger into that slot instead
        // (a positional call doesn't notice a parameter being inserted) - confirmed by a
        // real deploy's "Argument #3 ($invoiceService) ... WalleeLibScriptLogger given".
        return new RefundService(
            gateway: $gateway,
            transactionService: self::createTransactionService($gatewayBasePath, $userId, $apiKey, $spaceId),
            invoiceService: self::createInvoiceService($gatewayBasePath, $userId, $apiKey, $spaceId),
            logger: $logger,
        );
    }

    public static function createDocumentService($gatewayBasePath, $userId, $apiKey, $spaceId): DocumentService
    {
        $settings = self::createSettings($gatewayBasePath, $userId, $apiKey, $spaceId);
        $sdkProvider = new SdkProvider($settings);
        $gateway = new DocumentGateway($sdkProvider, self::createLogger());
        return new DocumentService($gateway);
    }

    public static function createInvoiceService($gatewayBasePath, $userId, $apiKey, $spaceId): InvoiceService
    {
        $settings = self::createSettings($gatewayBasePath, $userId, $apiKey, $spaceId);
        $logger = self::createLogger();
        $sdkProvider = new SdkProvider($settings);
        $gateway = new InvoiceGateway($sdkProvider, $logger);
        return new InvoiceService($gateway, $logger);
    }

    public static function createPaymentMethodService($gatewayBasePath, $userId, $apiKey, $spaceId): PaymentMethodService
    {
        $settings = self::createSettings($gatewayBasePath, $userId, $apiKey, $spaceId);
        $logger = self::createLogger();
        $sdkProvider = new SdkProvider($settings);
        $gateway = new PaymentMethodGateway($sdkProvider, $logger);
        return new PaymentMethodService($gateway, new WalleeLibScriptPaymentMethodRepository(), $logger);
    }

    public static function createTransactionPersistence(): TransactionPersistenceInterface
    {
        return new WalleeLibScriptTransactionPersistence();
    }

    public static function createWebhookService($gatewayBasePath, $userId, $apiKey, $spaceId): WebhookService
    {
        $settings = self::createSettings($gatewayBasePath, $userId, $apiKey, $spaceId);
        $logger = self::createLogger();
        $sdkProvider = new SdkProvider($settings);
        $gateway = new WebhookManagementGateway($sdkProvider, $logger);
        return new WebhookService($gateway, $logger);
    }

    /**
     * Builds the registry of every (entity, state) pair this plugin's webhooks care about —
     * the exact same three entities and state lists createWebhook.php always hardcoded
     * (Transaction's 1472041829003, Transaction Invoice's 1472041816898, Refund's
     * 1472041839405 match the enum's own IDs exactly). The listener values are Phase 5
     * placeholders — see WalleePendingWebhookListener — since
     * synchronizeWebhooks() (Phase 4) only reads the registry's keys.
     */
    public static function buildWebhookListenerRegistry(): WebhookListenerRegistry
    {
        $registry = new WebhookListenerRegistry();
        $placeholder = new WalleePendingWebhookListener();

        $transactionStates = [
            TransactionState::AUTHORIZED,
            TransactionState::DECLINE,
            TransactionState::FAILED,
            TransactionState::FULFILL,
            TransactionState::VOIDED,
            TransactionState::COMPLETED,
        ];
        foreach ($transactionStates as $state) {
            $registry->addListener(WebhookListenerEnum::TRANSACTION, $state->value, $placeholder);
        }

        $invoiceStates = [
            InvoiceState::NOT_APPLICABLE,
            InvoiceState::PAID,
            InvoiceState::DERECOGNIZED,
        ];
        foreach ($invoiceStates as $state) {
            $registry->addListener(WebhookListenerEnum::TRANSACTION_INVOICE, $state->value, $placeholder);
        }

        $refundStates = [
            RefundState::SUCCESSFUL,
            RefundState::FAILED,
        ];
        foreach ($refundStates as $state) {
            $registry->addListener(WebhookListenerEnum::REFUND, $state->value, $placeholder);
        }

        return $registry;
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
     * Converts a plugin-core Invoice into the deeply-nested plain array shape
     * PaymentHelper::updateInvoice() has always consumed (the raw SDK's TransactionInvoice
     * embedded a completion->lineItemVersion->transaction chain; plugin-core's Invoice
     * only carries linkedTransactionId, so the linked transaction's own state — needed only
     * when the invoice itself is NOT_APPLICABLE — is supplied separately by the caller,
     * which already has to decide whether fetching it is necessary).
     *
     * @param Invoice $invoice
     * @param string|null $linkedTransactionState
     * @return array
     */
    public static function transactionInvoiceToArray(Invoice $invoice, ?string $linkedTransactionState = null): array
    {
        return [
            'state' => $invoice->state->value,
            'completion' => [
                'lineItemVersion' => [
                    'transaction' => [
                        'id' => $invoice->linkedTransactionId,
                        'state' => $linkedTransactionState,
                    ],
                ],
            ],
        ];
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
