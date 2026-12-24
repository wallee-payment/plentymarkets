<?php

use Wallee\PluginCore\Document\DocumentService;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService;
use Wallee\PluginCore\ExpressCheckout\OrderProvisioningProviderInterface;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\ExpressCheckout\SessionPersistenceInterface;
use Wallee\PluginCore\ExpressCheckout\ShippingCallbackHandler;
use Wallee\PluginCore\GlobalData\GlobalDataService;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethod;
use Wallee\PluginCore\PaymentMethod\PaymentMethodRepositoryInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethodService;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Render\ExpressCheckoutRenderService;
use Wallee\PluginCore\Sdk\ClientMetadata;
use Wallee\PluginCore\Sdk\ClientMetadataProviderInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\DocumentGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\ExpressCheckoutGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\GlobalDataGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\InvoiceGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\PaymentMethodGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RefundGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\WebhookManagementGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\WebhookSignatureGateway;
use Wallee\PluginCore\Settings\DefaultSettingsProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Shipping\ShippingOptionsProviderInterface;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\TransactionService;
use Wallee\PluginCore\Webhook\WebhookService;

// PluginCore is shipped with the plugin, in plugin-core/, where the build puts it (see
// wpm.settings.yml). Its SDK is installed by plentymarkets, from the dependencies of plugin.json.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Wallee\\PluginCore\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/plugin-core/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
}, true, true);

/**
 * PluginCore's settings, read from the parameters PluginCoreService adds to
 * every lib call.
 */
class WalleeSettingsProvider extends DefaultSettingsProvider
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $userId,
        private readonly string $apiKey,
        private readonly int $spaceId,
        private readonly bool $expressCheckoutEnabled = false,
    ) {
    }

    public function isExpressCheckoutEnabled(): ?bool
    {
        return $this->expressCheckoutEnabled;
    }

    public function getBaseUrl(): ?string
    {
        return $this->baseUrl;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }

    public function getSpaceId(): ?int
    {
        return $this->spaceId;
    }
}

/**
 * Identifies the plugin on every API call.
 */
class WalleeClientMetadataProvider implements ClientMetadataProviderInterface
{
    public function getClientMetadata(): ?ClientMetadata
    {
        // The lib scripts do not know the plentymarkets version.
        return new ClientMetadata('plentymarkets', '', '2.2.4');
    }
}

/**
 * Discards PluginCore's log messages: lib scripts have no access to the plentymarkets log,
 * failures reach the plugin as exceptions instead.
 */
class WalleeNullLogger implements LoggerInterface
{
    public function emergency(string|\Stringable $message, array $context = []): void
    {
    }

    public function alert(string|\Stringable $message, array $context = []): void
    {
    }

    public function critical(string|\Stringable $message, array $context = []): void
    {
    }

    public function error(string|\Stringable $message, array $context = []): void
    {
    }

    public function warning(string|\Stringable $message, array $context = []): void
    {
    }

    public function notice(string|\Stringable $message, array $context = []): void
    {
    }

    public function info(string|\Stringable $message, array $context = []): void
    {
    }

    public function debug(string|\Stringable $message, array $context = []): void
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
    }
}

/**
 * The plugin does not keep payment method configurations: it reads them from the API when it
 * needs them, so there is nothing to synchronize.
 */
class WalleeNoPaymentMethodRepository implements PaymentMethodRepositoryInterface
{
    public function create(PaymentMethod $method, int $spaceId): void
    {
    }

    public function deactivateByExternalId(int $externalId, int $spaceId): void
    {
    }

    public function getExistingExternalIds(int $spaceId): array
    {
        return [];
    }

    public function update(PaymentMethod $method, int $spaceId): void
    {
    }
}

/**
 * Builds the PluginCore services a lib script needs, configured from its call parameters.
 */
final class WalleePluginCore
{
    private readonly Settings $settings;

    private readonly SdkProvider $sdkProvider;

    private readonly LoggerInterface $logger;

    private ?TransactionService $transactionService = null;

    public function __construct(string $baseUrl, int $userId, string $apiKey, private readonly int $spaceId, bool $expressCheckoutEnabled = false)
    {
        $this->settings = new Settings(new WalleeSettingsProvider($baseUrl, $userId, $apiKey, $spaceId, $expressCheckoutEnabled));
        $this->sdkProvider = new SdkProvider($this->settings, new WalleeClientMetadataProvider());
        $this->logger = new WalleeNullLogger();
    }

    /**
     * Configured from the parameters of the current lib call.
     */
    public static function fromParams(): self
    {
        return new self(
            (string) SdkRestApi::getParam('gatewayBasePath'),
            (int) SdkRestApi::getParam('apiUserId'),
            (string) SdkRestApi::getParam('apiUserKey'),
            (int) SdkRestApi::getParam('spaceId'),
            (bool) SdkRestApi::getParam('expressCheckoutEnabled'),
        );
    }

    public function getSpaceId(): int
    {
        return $this->spaceId;
    }

    public function getTransactionService(): TransactionService
    {
        return $this->transactionService ??= new TransactionService(
            new TransactionGateway($this->sdkProvider, $this->logger, $this->settings),
            new LineItemConsistencyService($this->settings, $this->logger),
            $this->settings,
            $this->logger,
        );
    }

    public function getRefundService(): RefundService
    {
        return new RefundService($this->getRefundGateway(), $this->getTransactionService(), $this->getInvoiceService(), $this->logger);
    }

    private function getRefundGateway(): RefundGateway
    {
        return new RefundGateway($this->sdkProvider, $this->logger);
    }

    public function getPaymentMethodService(): PaymentMethodService
    {
        return new PaymentMethodService(
            new PaymentMethodGateway($this->sdkProvider, $this->logger),
            new WalleeNoPaymentMethodRepository(),
            $this->logger,
        );
    }

    public function getInvoiceService(): InvoiceService
    {
        return new InvoiceService(new InvoiceGateway($this->sdkProvider, $this->logger), $this->logger);
    }

    public function getDocumentService(): DocumentService
    {
        return new DocumentService(new DocumentGateway($this->sdkProvider, $this->logger));
    }

    public function getGlobalDataService(): GlobalDataService
    {
        return new GlobalDataService(new GlobalDataGateway($this->sdkProvider, $this->logger), $this->logger);
    }

    public function getWebhookService(): WebhookService
    {
        return new WebhookService(new WebhookManagementGateway($this->sdkProvider, $this->logger), $this->logger);
    }

    public function getWebhookSignatureGateway(): WebhookSignatureGateway
    {
        return new WebhookSignatureGateway($this->sdkProvider, $this->logger);
    }

    public function getExpressCheckoutGateway(): ExpressCheckoutGateway
    {
        return new ExpressCheckoutGateway($this->sdkProvider, $this->logger);
    }

    public function getExpressCheckoutService(SessionPersistenceInterface $persistence, OrderProvisioningProviderInterface $provisioner): ExpressCheckoutService
    {
        return new ExpressCheckoutService(
            $this->getExpressCheckoutGateway(),
            new ReconciliationService($this->logger),
            $persistence,
            $provisioner,
            $this->logger,
        );
    }

    public function getShippingCallbackHandler(ExpressCheckoutService $service, ShippingOptionsProviderInterface $provider): ShippingCallbackHandler
    {
        return new ShippingCallbackHandler($service, $provider, $this->logger);
    }

    public function getExpressCheckoutRenderService(): ExpressCheckoutRenderService
    {
        return new ExpressCheckoutRenderService($this->settings, $this->logger);
    }
}

/**
 * Turns PluginCore's domain objects into the arrays the plugin reads from lib call results.
 *
 * Only the fields the plugin uses are returned; unset fields are left out, and keys are sorted
 * like the SDK's serialization sorted them.
 */
final class WalleeResultMapper
{
    public static function transaction(\Wallee\PluginCore\Transaction\Transaction $transaction): array
    {
        return self::withoutNulls([
            'id' => $transaction->id,
            'version' => $transaction->version,
            'state' => $transaction->state->value,
            'linkedSpaceId' => $transaction->spaceId,
            'currency' => $transaction->currency?->value,
            'merchantReference' => $transaction->merchantReference,
            'metaData' => $transaction->metaData ?: null,
            'authorizationAmount' => $transaction->authorizedAmount,
            'authorizedOn' => self::date($transaction->authorizedOn),
            'createdOn' => self::date($transaction->createdOn),
            'userFailureMessage' => $transaction->userFailureMessage?->getDefault() ?: null,
        ]);
    }

    public static function refund(\Wallee\PluginCore\Refund\Refund $refund): array
    {
        return self::withoutNulls([
            'id' => $refund->id,
            'state' => $refund->state->value,
            'amount' => $refund->amount,
            'externalId' => $refund->externalId,
            'createdOn' => self::date($refund->createdOn),
            'transaction' => self::withoutNulls(['id' => $refund->transactionId, 'currency' => $refund->currency?->value]),
        ]);
    }

    /**
     * @param \Wallee\PluginCore\Transaction\Transaction|null $transaction The
     *        invoice's transaction, when its state is needed.
     */
    public static function invoice(\Wallee\PluginCore\Transaction\Invoice\Invoice $invoice, ?\Wallee\PluginCore\Transaction\Transaction $transaction = null): array
    {
        return [
            'id' => $invoice->id,
            'state' => $invoice->state->value,
            'completion' => ['lineItemVersion' => ['transaction' => self::withoutNulls([
                'id' => $invoice->linkedTransactionId,
                'state' => $transaction?->state->value,
            ])]],
        ];
    }

    public static function document(\Wallee\PluginCore\Document\RenderedDocument $document): array
    {
        // PluginCore hands out the decoded file; the plugin expects it base64 encoded, as the API sends it.
        return ['data' => base64_encode($document->data), 'mimeType' => $document->mimeType, 'title' => $document->title];
    }

    private static function date(?\DateTimeInterface $date): ?string
    {
        return $date?->format(\DateTimeInterface::ATOM);
    }

    private static function withoutNulls(array $values): array
    {
        $values = array_filter($values, static fn ($value) => $value !== null);
        ksort($values);
        return $values;
    }
}
