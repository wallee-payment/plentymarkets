<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\Gender;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\Sdk\Model\Address as SdkAddress;

/**
 * Shared SDK Address -> domain mapping.
 *
 * One SDK Address carries three separate domain concerns — the geographic address, the
 * person behind it and the company behind it — so each gets its own method rather than one
 * mapper returning a bundle the caller has to take apart.
 *
 * It lives on its own rather than inside {@see TransactionMapperTrait} because a transaction
 * is not the only thing the API reports an address on: an Express Checkout session carries
 * the addresses the customer chose inside the wallet, and needs all three for each of them —
 * the geographic address, the person and the company — without any of the transaction
 * mapping around it.
 */
trait AddressMapperTrait
{
    // Required by mapToPersonalDetails, which converts the SDK's mutable date of birth.
    use DateTimeMapperTrait;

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
