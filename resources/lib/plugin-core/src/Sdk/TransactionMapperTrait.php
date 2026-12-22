<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\Gender;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Transaction\State as StateEnum;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionEnvironment;
use Wallee\PluginCore\Transaction\TransactionPaymentMethod;
use Wallee\Sdk\Model\Address as SdkAddress;
use Wallee\Sdk\Model\PaymentConnector as SdkPaymentConnector;
use Wallee\Sdk\Model\PaymentConnectorConfiguration as SdkPaymentConnectorConfiguration;
use Wallee\Sdk\Model\PaymentMethodConfiguration as SdkPaymentMethodConfiguration;
use Wallee\Sdk\Model\Transaction as SdkTransaction;

/**
 * Shared SDK Transaction -> domain mapping.
 *
 * Centralizes the conversion of an SDK Transaction (and its embedded token,
 * addresses and line items) into the domain {@see Transaction}, so the standard
 * checkout gateway and the recurring gateway map identically and preserve all
 * failure data ($failureReason, $userFailureMessage) and timestamps.
 */
trait TransactionMapperTrait
{
    use DateTimeMapperTrait;
    use FailureReasonMapperTrait;
    use LineItemMapperTrait;
    use StateMapperTrait;
    use TokenMapperTrait;

    /**
     * Related entities this API omits from a transaction unless they are expanded.
     * Every call whose response is mapped here must request them.
     */
    protected const TRANSACTION_EXPAND = [
        'billingAddress',
        'lineItems',
        'paymentConnectorConfiguration.paymentMethodConfiguration',
        'shippingAddress',
        'token',
    ];

    /**
     * Maps an SDK payment connector configuration to the immutable payment method
     * snapshot held by a transaction.
     *
     * @param SdkPaymentConnectorConfiguration $connectorConfiguration The SDK payment
     *        connector configuration embedded in the transaction.
     * @return TransactionPaymentMethod The snapshot of the values in effect for the
     *         transaction; individual properties are null where the API omitted them.
     */
    protected function mapToTransactionPaymentMethod(
        SdkPaymentConnectorConfiguration $connectorConfiguration,
    ): TransactionPaymentMethod {
        $paymentMethodId = null;
        $resolvedImageUrl = null;
        $connectorId = null;

        // The SDK declares the embedded payment method configuration as always present,
        // but the API omits it while no payment method has been resolved yet.
        $configuration = $connectorConfiguration->getPaymentMethodConfiguration();
        if ($configuration instanceof SdkPaymentMethodConfiguration) {
            $paymentMethodId = $configuration->getId();
            $resolvedImageUrl = $configuration->getResolvedImageUrl();
        }

        // Unlike WebServiceAPIV1, this SDK version models the connector as an object
        // rather than a bare ID.
        $connector = $connectorConfiguration->getConnector();
        if ($connector instanceof SdkPaymentConnector) {
            $connectorId = $connector->getId();
        }

        return new TransactionPaymentMethod(
            paymentMethodId: $paymentMethodId,
            connectorId: $connectorId,
            resolvedImageUrl: $resolvedImageUrl,
        );
    }

    /**
     * Maps an SDK Transaction to a domain Transaction.
     *
     * @param SdkTransaction $sdkTransaction The SDK transaction.
     * @return Transaction The domain transaction.
     */
    protected function mapToTransaction(SdkTransaction $sdkTransaction): Transaction
    {
        $domain = new Transaction();
        $domain->id = $sdkTransaction->getId();
        $domain->spaceId = $sdkTransaction->getLinkedSpaceId();
        $domain->version = $sdkTransaction->getVersion();

        // Unknown: PENDING, neither paid nor final, so nothing ships or settles on it.
        $domain->state = $this->mapApiState(
            StateEnum::class,
            $sdkTransaction->getState(),
            StateEnum::PENDING,
            'transaction',
            ['transactionId' => $sdkTransaction->getId(), 'spaceId' => $sdkTransaction->getLinkedSpaceId()],
        );

        $domain->merchantReference = $sdkTransaction->getMerchantReference();
        foreach ($sdkTransaction->getMetaData() ?? [] as $key => $value) {
            $domain->metaData[(string) $key] = (string) $value;
        }
        $domain->customerId = $sdkTransaction->getCustomerId();
        $domain->language = $sdkTransaction->getLanguage();
        $currency = $sdkTransaction->getCurrency();
        $domain->currency = $currency !== null ? new CurrencyCode($currency) : null;

        $domain->authorizedAmount = $sdkTransaction->getAuthorizationAmount();
        $domain->refundedAmount = $sdkTransaction->getRefundedAmount();

        if ($sdkTransaction->getLineItems()) {
            $domain->lineItems = array_map([$this, 'mapToLineItem'], $sdkTransaction->getLineItems());
        }

        $domain->createdOn = $this->toDateTimeImmutable($sdkTransaction->getCreatedOn());
        $domain->authorizedOn = $this->toDateTimeImmutable($sdkTransaction->getAuthorizedOn());
        $domain->completedOn = $this->toDateTimeImmutable($sdkTransaction->getCompletedOn());
        $domain->failedOn = $this->toDateTimeImmutable($sdkTransaction->getFailedOn());
        $domain->processingOn = $this->toDateTimeImmutable($sdkTransaction->getProcessingOn());

        $domain->userFailureMessage = new LocalizedString($sdkTransaction->getUserFailureMessage());

        $reason = $sdkTransaction->getFailureReason();
        if ($reason !== null) {
            $domain->failureReason = $this->mapSdkFailureReason($reason);
        }

        if ($sdkTransaction->getToken()) {
            $domain->token = $this->mapToToken($sdkTransaction->getToken());
        }

        if ($sdkTransaction->getBillingAddress()) {
            $domain->billingAddress = $this->mapToAddress($sdkTransaction->getBillingAddress());
            $domain->billingPersonalDetails = $this->mapToPersonalDetails($sdkTransaction->getBillingAddress());
            $domain->billingCompanyDetails = $this->mapToCompanyDetails($sdkTransaction->getBillingAddress());
        }

        if ($sdkTransaction->getShippingAddress()) {
            $domain->shippingAddress = $this->mapToAddress($sdkTransaction->getShippingAddress());
            $domain->shippingPersonalDetails = $this->mapToPersonalDetails($sdkTransaction->getShippingAddress());
            $domain->shippingCompanyDetails = $this->mapToCompanyDetails($sdkTransaction->getShippingAddress());
        }

        // Snapshot of the context this transaction ran in, captured as-is so a stored
        // transaction keeps reporting what was used rather than what is configured now.
        $domain->environment = new TransactionEnvironment(
            spaceViewId: $sdkTransaction->getSpaceViewId(),
            language: $sdkTransaction->getLanguage(),
        );

        $connectorConfiguration = $sdkTransaction->getPaymentConnectorConfiguration();
        if ($connectorConfiguration !== null) {
            $domain->paymentMethod = $this->mapToTransactionPaymentMethod($connectorConfiguration);
        }

        return $domain;
    }

    /**
     * Maps an SDK Address to a domain Address (geographic data only; identity
     * data is mapped separately via {@see mapToPersonalDetails} and
     * {@see mapToCompanyDetails}).
     *
     * @param SdkAddress $sdkAddress
     * @return Address
     */
    protected function mapToAddress(SdkAddress $sdkAddress): Address
    {
        $address = new Address();
        $address->city = $sdkAddress->getCity();
        $address->country = $sdkAddress->getCountry();
        $address->dependentLocality = $sdkAddress->getDependentLocality();
        $address->phoneNumber = $sdkAddress->getPhoneNumber();
        $address->postalState = $sdkAddress->getPostalState();
        $address->postcode = $sdkAddress->getPostcode();
        $address->sortingCode = $sdkAddress->getSortingCode();
        $address->street = $sdkAddress->getStreet();
        return $address;
    }

    /**
     * Maps the identity fields of an SDK Address to the customer's PersonalDetails.
     *
     * @param SdkAddress $sdkAddress
     * @return PersonalDetails
     */
    protected function mapToPersonalDetails(SdkAddress $sdkAddress): PersonalDetails
    {
        return new PersonalDetails(
            dateOfBirth: $this->toDateTimeImmutable($sdkAddress->getDateOfBirth()),
            emailAddress: $sdkAddress->getEmailAddress(),
            familyName: $sdkAddress->getFamilyName(),
            gender: Gender::tryFrom((string) $sdkAddress->getGender()),
            givenName: $sdkAddress->getGivenName(),
            mobilePhoneNumber: $sdkAddress->getMobilePhoneNumber(),
            salutation: $sdkAddress->getSalutation(),
            socialSecurityNumber: $sdkAddress->getSocialSecurityNumber(),
        );
    }

    /**
     * Maps the corporate identity fields of an SDK Address to the customer's CompanyDetails.
     *
     * @param SdkAddress $sdkAddress
     * @return CompanyDetails
     */
    protected function mapToCompanyDetails(SdkAddress $sdkAddress): CompanyDetails
    {
        return new CompanyDetails(
            commercialRegisterNumber: $sdkAddress->getCommercialRegisterNumber(),
            organizationName: $sdkAddress->getOrganizationName(),
            salesTaxNumber: $sdkAddress->getSalesTaxNumber(),
        );
    }

}
