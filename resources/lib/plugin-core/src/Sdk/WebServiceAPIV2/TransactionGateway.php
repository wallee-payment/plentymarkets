<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV2;

use Wallee\PluginCore\SharedKernel\CacheAwareTrait;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemAttribute;
use Wallee\PluginCore\LineItem\LineItemAttributeCollection;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethodCollection;
use Wallee\PluginCore\Sdk\PaymentMethodMapperTrait;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\TransactionMapperTrait;
use Wallee\PluginCore\Settings\IntegrationMode as IntegrationModeEnum;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\LineItemVersion\State as LineItemVersionState;
use Wallee\PluginCore\Transaction\LineItemVersion\TransactionLineItemVersion;
use Wallee\PluginCore\Transaction\PaymentUrl;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionCollection;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionGatewayInterface;
use Wallee\PluginCore\Transaction\TransactionSearchCriteria;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\AddressCreate as SdkAddressCreate;
use Wallee\Sdk\Model\LineItemAttributeCreate as SdkLineItemAttributeCreate;
use Wallee\Sdk\Model\LineItemCreate as SdkLineItemCreate;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\TaxCreate as SdkTaxCreate;
use Wallee\Sdk\Model\TransactionCreate as SdkTransactionCreate;
use Wallee\Sdk\Model\TransactionLineItemVersionCreate as SdkTransactionLineItemVersionCreate;
use Wallee\Sdk\Model\TransactionPending as SdkTransactionPending;
use Wallee\Sdk\Service\TransactionLineItemVersionsService as SdkTransactionLineItemVersionsService;
use Wallee\Sdk\Service\TransactionsService as SdkTransactionsService;

#[LogContext(domain: 'transaction', subdomain: 'checkout')]
class TransactionGateway implements TransactionGatewayInterface
{
    use CacheAwareTrait;
    use RequestHeaderAwareTrait;
    use DomainLoggerTrait;
    use PaymentMethodMapperTrait;
    use TransactionMapperTrait;

    /**
     * How long, in seconds, the fingerprint of the data last sent is cached.
     */
    private const SENT_DATA_CACHE_TTL = 3600;

    public function __construct(
        private SdkProvider $sdkProvider,
        LoggerInterface $logger,
        private readonly Settings $settings,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Explicitly confirms a transaction on the server side.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction The confirmed transaction.
     * @throws TransactionException If the confirmation fails.
     */
    public function confirm(int $spaceId, int $transactionId): Transaction
    {
        $this->logger->debug("Gateway: Confirming transaction via server-to-server call.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            // Read the current transaction to obtain the version required for
            // optimistic locking on the confirmation call.
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionsService::class)->getPaymentTransactionsId($transactionId, $spaceId);

            $sdkTransactionPending = new SdkTransactionPending();
            $sdkTransactionPending->setVersion($sdkTransaction->getVersion());

            // V2: postPaymentTransactionsIdConfirm($id, $space, $transaction_pending)
            $sdkConfirmed = $this->sdkProvider->getService(SdkTransactionsService::class)->postPaymentTransactionsIdConfirm($transactionId, $spaceId, $sdkTransactionPending, self::TRANSACTION_EXPAND);
            $this->logger->debug("Gateway: Transaction confirmed successfully.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'state' => (string)$sdkConfirmed->getState(),
            ]);

            return $this->mapToTransaction($sdkConfirmed);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to confirm transaction.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'postPaymentTransactionsIdConfirm',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to confirm the transaction.',
            );
        }
    }

    public function create(TransactionContext $context): Transaction
    {
        $this->logger->debug("Gateway: Preparing to CREATE transaction (V2).", [
            'merchantRef' => $context->merchantReference,
            'spaceId' => $context->spaceId,
        ]);

        $context->sanitize();

        $sdkBillingAddress = $this->mapAddress($context->billingAddress, $context->billingPersonalDetails, $context->billingCompanyDetails);
        $sdkShippingAddress = $context->shippingAddress
            ? $this->mapShippingAddress($context->shippingAddress, $context)
            : $sdkBillingAddress;

        $sdkLineItems = array_map([$this, 'mapLineItem'], $context->lineItems->all());

        $sdkTransactionCreate = new SdkTransactionCreate();
        $sdkTransactionCreate->setBillingAddress($sdkBillingAddress);
        $sdkTransactionCreate->setShippingAddress($sdkShippingAddress);
        $sdkTransactionCreate->setLineItems($sdkLineItems);

        $sdkTransactionCreate->setCurrency($context->currencyCode->value);
        $sdkTransactionCreate->setLanguage($context->language);
        if ($context->billingPersonalDetails?->emailAddress !== null) {
            $sdkTransactionCreate->setCustomerEmailAddress($context->billingPersonalDetails->emailAddress);
        }
        $customerId = $this->customerIdToSend($context);
        if ($customerId !== null) {
            $sdkTransactionCreate->setCustomerId($customerId);
        }
        $sdkTransactionCreate->setMerchantReference($context->merchantReference);
        if ($context->invoiceMerchantReference !== null) {
            $sdkTransactionCreate->setInvoiceMerchantReference($context->invoiceMerchantReference);
        }
        if (!empty($context->metaData)) {
            $sdkTransactionCreate->setMetaData($context->metaData);
        }
        if (!empty($context->allowedPaymentMethodConfigurations)) {
            $sdkTransactionCreate->setAllowedPaymentMethodConfigurations($context->allowedPaymentMethodConfigurations);
        }

        if ($context->successUrl !== null) {
            $sdkTransactionCreate->setSuccessUrl($context->successUrl->value);
        }
        if ($context->failedUrl !== null) {
            $sdkTransactionCreate->setFailedUrl($context->failedUrl->value);
        }
        $sdkTransactionCreate->setAutoConfirmationEnabled($context->autoConfirmationEnabled);
        $sdkTransactionCreate->setChargeRetryEnabled($context->chargeRetryEnabled);

        if ($context->spaceViewId !== null) {
            $sdkTransactionCreate->setSpaceViewId($context->spaceViewId);
        }

        if ($context->customersPresence !== null) {
            $sdkTransactionCreate->setCustomersPresence($context->customersPresence->value);
        }

        if ($context->deviceSessionIdentifier !== null) {
            $sdkTransactionCreate->setDeviceSessionIdentifier($context->deviceSessionIdentifier);
        }

        if ($context->token) {
            $sdkTransactionCreate->setToken($context->token->id);
        }

        if ($context->tokenizationMode) {
            // Map the PluginCore enum to the SDK's string constant
            $sdkTransactionCreate->setTokenizationMode($context->tokenizationMode->value);
        }

        if ($context->shippingMethod) {
            $sdkTransactionCreate->setShippingMethod($context->shippingMethod);
        }

        // Taken as an update of the same context, so a first update that changes nothing is skipped.
        $fingerprint = self::fingerprint($this->mapToPending($context));

        try {
            $this->logger->debug("Gateway: Sending CREATE request to SDK (postPaymentTransactions).");
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionsService::class)->postPaymentTransactions($context->spaceId, $sdkTransactionCreate, self::TRANSACTION_EXPAND);
            $this->logger->debug("Gateway: Transaction created successfully.", ['id' => $sdkTransaction->getId()]);

            $transaction = $this->mapToTransaction($sdkTransaction);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to create transaction.", [
                'spaceId' => $context->spaceId,
                'exception' => $e,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'postPaymentTransactions',
                ['spaceId' => $context->spaceId],
                'Unable to create transaction.',
            );
        }

        $this->rememberSentData($context->spaceId, $transaction, $fingerprint);

        return $transaction;
    }

    public function find(int $spaceId, int $transactionId): ?Transaction
    {
        try {
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionsService::class)->getPaymentTransactionsId($transactionId, $spaceId, self::TRANSACTION_EXPAND);
            return $this->mapToTransaction($sdkTransaction);
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->getCode() === 404) {
                $this->logger->debug(
                    'Gateway: Transaction not found.',
                    [
                        'spaceId' => $spaceId,
                        'transactionId' => $transactionId,
                    ],
                );
                return null;
            }

            $this->logger->error(
                'Gateway: Failed to find transaction.',
                [
                    'errorMessage' => $e->getMessage(),
                    'exception' => $e,
                    'spaceId' => $spaceId,
                    'transactionId' => $transactionId,
                ],
            );
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'getPaymentTransactionsId',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to read transaction.',
            );
        }
    }

    public function get(int $spaceId, int $transactionId): Transaction
    {
        $this->logger->debug("Gateway: Reading transaction.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionsService::class)->getPaymentTransactionsId($transactionId, $spaceId, self::TRANSACTION_EXPAND);
            $result = $this->mapToTransaction($sdkTransaction);

            $this->logger->debug("Gateway: Transaction read.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'state' => $result->state->value,
            ]);

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to read transaction.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'getPaymentTransactionsId',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to read transaction.',
            );
        }
    }

    public function getAvailablePaymentMethods(int $spaceId, int $transactionId): PaymentMethodCollection
    {
        $mode = $this->settings->getIntegrationMode()->value;
        $this->logger->debug("Gateway: Fetching payment methods.", [
            'mode' => $mode,
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            // V2: getPaymentTransactionsIdPaymentMethodConfigurations
            $sdkResults = $this->sdkProvider->getService(SdkTransactionsService::class)->getPaymentTransactionsIdPaymentMethodConfigurations($transactionId, $mode, $spaceId);
            $items = (is_object($sdkResults) && method_exists($sdkResults, 'getData')) ? $sdkResults->getData() : (array)$sdkResults;
            return new PaymentMethodCollection(...array_map([$this, 'mapToPaymentMethod'], $items));
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to fetch payment methods.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'getPaymentTransactionsIdPaymentMethodConfigurations',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to fetch the available payment methods.',
            );
        }
    }

    public function getPaymentUrl(int $spaceId, int $transactionId): PaymentUrl
    {
        $mode = $this->settings->getIntegrationMode();
        $this->logger->debug("Gateway: Fetching payment URL.", [
            'mode' => $mode->value,
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        try {
            $url = match ($mode) {
                IntegrationModeEnum::PAYMENT_PAGE => $this->sdkProvider->getService(SdkTransactionsService::class)
                    ->getPaymentTransactionsIdPaymentPageUrl($transactionId, $spaceId),

                IntegrationModeEnum::IFRAME => $this->sdkProvider->getService(SdkTransactionsService::class)
                    ->getPaymentTransactionsIdIframeJavascriptUrl($transactionId, $spaceId),

                IntegrationModeEnum::LIGHTBOX => $this->sdkProvider->getService(SdkTransactionsService::class)
                    ->getPaymentTransactionsIdLightboxJavascriptUrl($transactionId, $spaceId),
            };

            return new PaymentUrl($url);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to fetch payment URL.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'paymentPageUrl',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to fetch the payment URL.',
            );
        }
    }

    /**
     * Maps the shipping address with the shipping recipient's identity.
     *
     * The shipping identity is taken as a whole: when either shipping detail is
     * set, both shipping details are used (a missing one stays empty). Only when
     * neither is set does the shipping address carry the billing contact's
     * details. This keeps a private recipient from inheriting the billing
     * company, and vice versa.
     *
     * @param Address $shippingAddress The shipping address (geographic data).
     * @param TransactionContext $context The context holding both identities.
     * @return SdkAddressCreate The SDK address.
     */
    private function mapShippingAddress(Address $shippingAddress, TransactionContext $context): SdkAddressCreate
    {
        $hasShippingIdentity = $context->shippingPersonalDetails !== null
            || $context->shippingCompanyDetails !== null;

        return $hasShippingIdentity
            ? $this->mapAddress($shippingAddress, $context->shippingPersonalDetails, $context->shippingCompanyDetails)
            : $this->mapAddress($shippingAddress, $context->billingPersonalDetails, $context->billingCompanyDetails);
    }

    /**
     * Maps the domain Address plus the customer's identity data onto the flat
     * SDK AddressCreate payload expected by the API.
     *
     * @param Address $source The source address (geographic data).
     * @param PersonalDetails|null $personalDetails The customer's personal identity data.
     * @param CompanyDetails|null $companyDetails The customer's corporate identity data.
     * @return SdkAddressCreate The SDK address.
     */
    private function mapAddress(
        Address $source,
        ?PersonalDetails $personalDetails,
        ?CompanyDetails $companyDetails,
    ): SdkAddressCreate {
        $source->sanitize();

        $sdkAddressCreate = new SdkAddressCreate();
        // The V2 SDK setters reject null, so sparse addresses (e.g. virtual
        // orders) simply omit these fields instead of sending empty strings.
        if ($source->city !== null) {
            $sdkAddressCreate->setCity($source->city);
        }
        if ($source->country !== null) {
            $sdkAddressCreate->setCountry($source->country);
        }

        if ($source->dependentLocality !== null) {
            $sdkAddressCreate->setDependentLocality($source->dependentLocality);
        }
        if ($source->phoneNumber !== null) {
            $sdkAddressCreate->setPhoneNumber($source->phoneNumber);
        }
        if ($source->postalState !== null) {
            $sdkAddressCreate->setPostalState($source->postalState);
        }
        if ($source->postcode !== null) {
            $sdkAddressCreate->setPostcode($source->postcode);
        }
        if ($source->sortingCode !== null) {
            $sdkAddressCreate->setSortingCode($source->sortingCode);
        }
        if ($source->street !== null) {
            $sdkAddressCreate->setStreet($source->street);
        }

        if ($personalDetails?->dateOfBirth !== null) {
            $sdkAddressCreate->setDateOfBirth(\DateTime::createFromImmutable($personalDetails->dateOfBirth));
        }
        if ($personalDetails?->emailAddress !== null) {
            $sdkAddressCreate->setEmailAddress($personalDetails->emailAddress);
        }
        if ($personalDetails?->familyName !== null) {
            $sdkAddressCreate->setFamilyName($personalDetails->familyName);
        }
        if ($personalDetails?->gender !== null) {
            $sdkAddressCreate->setGender($personalDetails->gender->value);
        }
        if ($personalDetails?->givenName !== null) {
            $sdkAddressCreate->setGivenName($personalDetails->givenName);
        }
        if ($personalDetails?->mobilePhoneNumber !== null) {
            $sdkAddressCreate->setMobilePhoneNumber($personalDetails->mobilePhoneNumber);
        }
        if ($personalDetails?->salutation !== null) {
            $sdkAddressCreate->setSalutation($personalDetails->salutation);
        }
        if ($personalDetails?->socialSecurityNumber !== null) {
            $sdkAddressCreate->setSocialSecurityNumber($personalDetails->socialSecurityNumber);
        }

        if ($companyDetails?->commercialRegisterNumber !== null) {
            $sdkAddressCreate->setCommercialRegisterNumber($companyDetails->commercialRegisterNumber);
        }
        if ($companyDetails?->organizationName !== null) {
            $sdkAddressCreate->setOrganizationName($companyDetails->organizationName);
        }
        if ($companyDetails?->salesTaxNumber !== null) {
            $sdkAddressCreate->setSalesTaxNumber($companyDetails->salesTaxNumber);
        }

        return $sdkAddressCreate;
    }

    /**
     * The customer ID to send, or null when there is none: an empty or
     * whitespace-only value must never become a customer shared by guests.
     */
    private function customerIdToSend(TransactionContext $context): ?string
    {
        $customerId = trim($context->customerId ?? '');

        return $customerId === '' ? null : $customerId;
    }

    private function mapLineItem(LineItem $source): SdkLineItemCreate
    {
        $source->sanitize();

        $sdkLineItemCreate = new SdkLineItemCreate();
        $sdkLineItemCreate->setUniqueId($source->uniqueId);
        $sdkLineItemCreate->setSku($source->sku);
        $sdkLineItemCreate->setName($source->name);
        $sdkLineItemCreate->setQuantity($source->quantity);
        $sdkLineItemCreate->setAmountIncludingTax($source->amountIncludingTax);
        $sdkLineItemCreate->setShippingRequired($source->shippingRequired);

        if ($source->attributes !== null && !$source->attributes->isEmpty()) {
            $sdkLineItemCreate->setAttributes($this->mapLineItemAttributes($source->attributes));
        }

        if ($source->discountIncludingTax !== null) {
            $sdkLineItemCreate->setDiscountIncludingTax($source->discountIncludingTax);
        }

        $sdkLineItemCreate->setType(match ($source->type) {
            LineItem::TYPE_DISCOUNT => SdkLineItemType::DISCOUNT,
            LineItem::TYPE_SHIPPING => SdkLineItemType::SHIPPING,
            LineItem::TYPE_FEE => SdkLineItemType::FEE,
            default => SdkLineItemType::PRODUCT,
        });

        if (!empty($source->getTaxes())) {
            $taxes = [];
            foreach ($source->getTaxes() as $taxDto) {
                $taxes[] = $this->mapTax($taxDto);
            }
            $sdkLineItemCreate->setTaxes($taxes);
        }
        return $sdkLineItemCreate;
    }

    /**
     * Maps the domain line item attributes onto the SDK structure expected by
     * `LineItemCreate::setAttributes()` — a map of {@see LineItemAttribute::$id}
     * to {@see SdkLineItemAttributeCreate} with explicit label and value.
     *
     * @param LineItemAttributeCollection $sourceAttributes
     * @return array<string, SdkLineItemAttributeCreate>
     */
    private function mapLineItemAttributes(LineItemAttributeCollection $sourceAttributes): array
    {
        $result = [];
        foreach ($sourceAttributes as $attribute) {
            $sdkAttribute = new SdkLineItemAttributeCreate();
            $sdkAttribute->setLabel($attribute->label);
            $sdkAttribute->setValue($attribute->value);
            $result[$attribute->id] = $sdkAttribute;
        }
        return $result;
    }

    private function mapTax(Tax $source): SdkTaxCreate
    {
        $sdkTaxCreate = new SdkTaxCreate();
        $sdkTaxCreate->setTitle($source->title);
        $sdkTaxCreate->setRate($source->rate);
        return $sdkTaxCreate;
    }


    public function search(int $spaceId, TransactionSearchCriteria $criteria): TransactionCollection
    {
        $this->logger->debug("Gateway: Searching transactions.", ['spaceId' => $spaceId]);

        $queryString = SearchQueryBuilder::query($criteria->filters);
        $order = SearchQueryBuilder::order($criteria->sortField, $criteria->sortOrder);

        try {
            $results = $this->sdkProvider->getService(SdkTransactionsService::class)->getPaymentTransactionsSearch($spaceId, self::TRANSACTION_EXPAND, $criteria->limit, null, $order, $queryString);
            $items = (is_object($results) && method_exists($results, 'getData')) ? $results->getData() : (array)$results;
            return new TransactionCollection(...array_map([$this, 'mapToTransaction'], $items));
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to search transactions.", [
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'getPaymentTransactionsSearch',
                ['spaceId' => $spaceId],
                'Unable to search transactions.',
            );
        }
    }

    /**
     * The cache key for the fingerprint of the data last sent for a transaction.
     */
    private static function sentDataCacheKey(int $spaceId, int $transactionId): string
    {
        return "wallee:transaction:sent_data:{$spaceId}:{$transactionId}";
    }

    /**
     * Identifies the data of an update. Take it before setting the transaction's
     * version, which is not part of the data.
     */
    private static function fingerprint(SdkTransactionPending $data): string
    {
        return hash('sha256', serialize($data));
    }

    /**
     * Whether the transaction was last sent exactly this data.
     *
     * The version is not compared: showing the payment form raises it without changing
     * the data.
     */
    private function wasLastSent(int $spaceId, Transaction $transaction, string $fingerprint): bool
    {
        $sent = $this->recall(self::sentDataCacheKey($spaceId, $transaction->id));

        return is_array($sent) && ($sent['fingerprint'] ?? null) === $fingerprint;
    }

    /**
     * Caches the fingerprint of the data just sent, unless a parallel request already
     * cached one for a later version.
     */
    private function rememberSentData(int $spaceId, Transaction $transaction, string $fingerprint): void
    {
        $key = self::sentDataCacheKey($spaceId, $transaction->id);
        $sent = $this->recall($key);

        if (is_array($sent) && ($sent['version'] ?? 0) > $transaction->version) {
            return;
        }

        $this->store($key, ['fingerprint' => $fingerprint, 'version' => $transaction->version], self::SENT_DATA_CACHE_TTL);
    }

    /**
     * Maps the context to the data of an update, without the transaction's version.
     */
    private function mapToPending(TransactionContext $context): SdkTransactionPending
    {
        $sdkTransactionPending = new SdkTransactionPending();
        if ($context->billingAddress) {
            $sdkTransactionPending->setBillingAddress($this->mapAddress($context->billingAddress, $context->billingPersonalDetails, $context->billingCompanyDetails));
        }
        if ($context->shippingAddress) {
            $sdkTransactionPending->setShippingAddress($this->mapShippingAddress($context->shippingAddress, $context));
        }
        $sdkTransactionPending->setLineItems(array_map([$this, 'mapLineItem'], $context->lineItems->all()));
        $sdkTransactionPending->setCurrency($context->currencyCode->value);
        $sdkTransactionPending->setLanguage($context->language);
        if ($context->billingPersonalDetails?->emailAddress !== null) {
            $sdkTransactionPending->setCustomerEmailAddress($context->billingPersonalDetails->emailAddress);
        }
        $customerId = $this->customerIdToSend($context);
        if ($customerId !== null) {
            $sdkTransactionPending->setCustomerId($customerId);
        }
        $sdkTransactionPending->setMerchantReference($context->merchantReference);
        if ($context->invoiceMerchantReference !== null) {
            $sdkTransactionPending->setInvoiceMerchantReference($context->invoiceMerchantReference);
        }
        if (!empty($context->metaData)) {
            $sdkTransactionPending->setMetaData($context->metaData);
        }
        if (!empty($context->allowedPaymentMethodConfigurations)) {
            $sdkTransactionPending->setAllowedPaymentMethodConfigurations($context->allowedPaymentMethodConfigurations);
        }
        if ($context->successUrl !== null) {
            $sdkTransactionPending->setSuccessUrl($context->successUrl->value);
        }
        if ($context->failedUrl !== null) {
            $sdkTransactionPending->setFailedUrl($context->failedUrl->value);
        }

        return $sdkTransactionPending;
    }

    /**
     * Updates an existing transaction, unless it was last sent exactly the same data.
     *
     * @param Transaction $transaction The transaction as just read.
     * @param TransactionContext $context The transaction context.
     * @return Transaction The updated transaction, or the given one if nothing was sent.
     * @throws TransactionException If the update fails.
     */
    public function update(Transaction $transaction, TransactionContext $context): Transaction
    {
        $sdkTransactionPending = $this->mapToPending($context);
        $fingerprint = self::fingerprint($sdkTransactionPending);

        if (!$context->orderPlaced && $this->wasLastSent($context->spaceId, $transaction, $fingerprint)) {
            $this->logger->debug("Gateway: Transaction data unchanged since it was last sent; skipping UPDATE.", ['id' => $transaction->id]);

            return $transaction;
        }

        $this->logger->debug("Gateway: Preparing to UPDATE transaction (V2).", ['id' => $transaction->id]);

        $sdkTransactionPending->setVersion($transaction->version);

        // Dropped before sending: if the response is lost, it is unknown which data the
        // transaction holds, and the next update must be sent.
        $this->forget(self::sentDataCacheKey($context->spaceId, $transaction->id));

        try {
            $this->logger->debug("Gateway: Sending UPDATE request to SDK (patchPaymentTransactionsId).");
            // V2: patchPaymentTransactionsId
            // Arguments: $id, $space, $transaction_pending
            $sdkTransaction = $this->sdkProvider->getService(SdkTransactionsService::class)->patchPaymentTransactionsId($transaction->id, $context->spaceId, $sdkTransactionPending, self::TRANSACTION_EXPAND);
            $this->logger->debug("Gateway: Transaction updated successfully.", ['state' => (string) $sdkTransaction->getState()]);

            $updated = $this->mapToTransaction($sdkTransaction);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to update transaction.", [
                'transactionId' => $transaction->id,
                'spaceId' => $context->spaceId,
                'exception' => $e,
            ]);
            $exception = SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'patchPaymentTransactionsId',
                ['spaceId' => $context->spaceId, 'transactionId' => $transaction->id],
                'Unable to update transaction.',
            );

            // HTTP 409 means another process updated the transaction concurrently (a version
            // conflict); re-reading and retrying is expected to succeed. Connection failures
            // are retryable too, but are classified centrally in SdkProvider::wrapException()
            // and are not conflicts.
            if ($e instanceof ApiException && $e->getCode() === 409) {
                $exception->withConflict();
            }

            throw $exception;
        }

        $this->rememberSentData($context->spaceId, $updated, $fingerprint);

        return $updated;
    }

    /**
     * Replaces the line items of an AUTHORIZED transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @param LineItemCollection $lineItems The complete new list of line items.
     * @return TransactionLineItemVersion The resulting change, with its state.
     * @throws TransactionException If the API rejects the change or cannot be reached.
     */
    public function updateLineItems(int $spaceId, int $transactionId, LineItemCollection $lineItems): TransactionLineItemVersion
    {
        $sdkVersionCreate = new SdkTransactionLineItemVersionCreate();
        $sdkVersionCreate->setTransaction($transactionId);
        $sdkVersionCreate->setLineItems(array_map($this->mapLineItem(...), $lineItems->all()));
        // New for every call: for a known external ID the API returns the earlier version and
        // ignores the line items sent, so going back to an earlier list would change nothing.
        $sdkVersionCreate->setExternalId($transactionId . '-' . bin2hex(random_bytes(16)));

        try {
            $sdkVersion = $this->sdkProvider->getService(SdkTransactionLineItemVersionsService::class)->postPaymentTransactionsLineItemVersions($spaceId, $sdkVersionCreate);

            $failureReason = $sdkVersion->getFailureReason();

            return new TransactionLineItemVersion(
                id: (int)$sdkVersion->getId(),
                linkedTransactionId: (int)$sdkVersion->getLinkedTransaction(),
                state: LineItemVersionState::from((string)$sdkVersion->getState()),
                amount: (float)$sdkVersion->getAmount(),
                failureReason: $failureReason !== null ? $this->mapSdkFailureReason($failureReason) : null,
            );
        } catch (\Throwable $e) {
            $this->logger->error("Gateway: Failed to change the transaction's line items.", [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                TransactionException::class,
                'postPaymentTransactionsLineItemVersions',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'Unable to change the line items.',
            );
        }
    }
}
