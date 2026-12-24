<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

use Wallee\PluginCore\ExpressCheckout\AuthorizationEnvironment;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\SessionCreation;
use Wallee\PluginCore\ExpressCheckout\SessionToken;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;
use Wallee\PluginCore\ExpressCheckout\State;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemAttributeCollection;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;
use Wallee\Sdk\Model\ChargeAttemptEnvironment as SdkChargeAttemptEnvironment;
use Wallee\Sdk\Model\ExpressCheckoutSession as SdkExpressCheckoutSession;
use Wallee\Sdk\Model\ExpressCheckoutSessionCreate as SdkExpressCheckoutSessionCreate;
use Wallee\Sdk\Model\ExpressCheckoutSessionCreateResponse as SdkExpressCheckoutSessionCreateResponse;
use Wallee\Sdk\Model\ExpressCheckoutSessionProcessRequest as SdkExpressCheckoutSessionProcessRequest;
use Wallee\Sdk\Model\ExpressCheckoutShippingOption as SdkExpressCheckoutShippingOption;
use Wallee\Sdk\Model\LineItem as SdkLineItem;
use Wallee\Sdk\Model\LineItemAttribute as SdkLineItemAttribute;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\Tax as SdkTax;

/**
 * Translates Express Checkout sessions between the domain and the SDK, in both directions.
 *
 * The cart is mapped as the shop plugin supplied it and nothing is added to it. In particular **no
 * consistency adjustment line is produced here**, unlike the ordinary checkout: the moment an
 * Express Checkout session exists, the Wallee Portal owns its line items and will
 * add a shipping line of its own once the customer picks a delivery option. A local adjustment
 * line would be computed against a cart the Portal has already moved past, so it would not
 * reconcile the totals — it would corrupt them, after the customer had already approved.
 *
 * Why a second outbound line-item mapper exists, next to
 * {@see WebServiceAPIV2\TransactionGateway}'s: the ordinary transaction endpoints accept
 * `LineItemCreate`, while the Express Checkout session accepts the fuller `LineItem` — with
 * `Tax` and `LineItemAttribute` in place of their `*Create` counterparts. The field names agree,
 * the types do not, and PHP will not let one mapper produce both.
 */
trait ExpressCheckoutSessionMapperTrait
{
    use AddressMapperTrait;
    use StateMapperTrait;

    /**
     * Builds the create payload for an Express Checkout session.
     *
     * The context's `shippingOptions` and `metaData` are not sent: the create model has no field
     * for either. The space is a parameter of the operation rather than of the payload.
     *
     * @param ExpressCheckoutContext $context The cart, its currency, and the shop's decorated URLs.
     * @return SdkExpressCheckoutSessionCreate The payload for the create operation.
     */
    protected function mapToSdkSessionCreate(ExpressCheckoutContext $context): SdkExpressCheckoutSessionCreate
    {
        $payload = new SdkExpressCheckoutSessionCreate();

        $payload->setCurrency($context->currencyCode->value);
        $payload->setAuthorizationEnvironment(match ($context->authorizationEnvironment) {
            AuthorizationEnvironment::PRODUCTION => SdkChargeAttemptEnvironment::PRODUCTION,
            AuthorizationEnvironment::TEST => SdkChargeAttemptEnvironment::TEST,
        });
        // Both URLs already carry the session UUID: the service decorated them before calling.
        $payload->setMerchantRedirectUrl((string) $context->merchantRedirectBaseUrl);
        $payload->setMerchantShippingCallbackUrl((string) $context->shippingCallbackBaseUrl);

        $lineItems = [];

        foreach ($context->lineItems as $lineItem) {
            $lineItems[] = $this->mapToSdkLineItem($lineItem);
        }

        $payload->setLineItems($lineItems);

        return $payload;
    }

    /**
     * Reads the created session out of the create response.
     *
     * A session without an ID or without a token is not a session the shop can do anything with:
     * the widget could never load, and nothing would be able to resolve the callback later. Their
     * absence is reported by the caller as an unusable response.
     *
     * The UUID is not read from the response, because the response does not carry one. It is the
     * value the caller minted and decorated its URLs with, passed straight back so the correlation
     * the caller persists is the one the widget will actually use.
     *
     * @param SdkExpressCheckoutSessionCreateResponse $response The create response.
     * @param SessionUuid $sessionUuid The UUID this session was created under.
     * @return SessionCreation|null The session ID, the UUID and the widget token, or null when the
     *         ID or the token is missing.
     */
    protected function mapToSessionCreation(
        SdkExpressCheckoutSessionCreateResponse $response,
        SessionUuid $sessionUuid,
    ): ?SessionCreation {
        $sessionId = $response->getSessionId();
        $sessionToken = $response->getSessionToken();

        if ($sessionId === null || $sessionToken === null || trim($sessionToken) === '') {
            return null;
        }

        return new SessionCreation($sessionId, $sessionUuid, new SessionToken($sessionToken));
    }

    /**
     * Maps a session read from the Wallee Portal onto the domain snapshot.
     *
     * The session ID, the state, the currency and the authorization amount are required: without
     * them the session can neither be reconciled nor processed, so their absence is reported by the caller as an
     * unusable response. An unknown state is logged and read as {@see State::PENDING}, which
     * processing treats as "not approved" — it never allows a charge.
     *
     * @param SdkExpressCheckoutSession $sdkSession The session as the SDK returned it.
     * @param int $spaceId The space the session was read from.
     * @return ExpressCheckoutSession|null The snapshot, or null when a required field is missing.
     */
    protected function mapToExpressCheckoutSession(SdkExpressCheckoutSession $sdkSession, int $spaceId): ?ExpressCheckoutSession
    {
        $sessionId = $sdkSession->getId();
        $currency = $sdkSession->getCurrency();
        $rawState = $sdkSession->getState();
        $authorizationAmount = $sdkSession->getAuthorizationAmount();

        if ($sessionId === null || $currency === null || $rawState === null || $authorizationAmount === null) {
            return null;
        }

        /** @var State $state */
        $state = $this->mapApiState(
            State::class,
            $rawState,
            State::PENDING,
            'Express Checkout session',
            ['sessionId' => $sessionId, 'spaceId' => $spaceId],
        );

        $currencyCode = new CurrencyCode($currency);

        // The session's line items are not read: the Wallee Portal does not return
        // them, in any state. The authorization amount is what reconciliation compares.

        $shippingOptions = new ShippingOptionCollection(...array_map(
            fn (SdkExpressCheckoutShippingOption $sdkOption): ShippingOption
                => $this->mapToShippingOption($sdkOption, $currencyCode),
            array_values($sdkSession->getShippingOptions() ?? []),
        ));

        $shippingAddress = $sdkSession->getShippingAddress();
        $billingAddress = $sdkSession->getBillingAddress();

        return new ExpressCheckoutSession(
            sessionId: $sessionId,
            spaceId: $spaceId,
            state: $state,
            currencyCode: $currencyCode,
            authorizationAmount: (float) $authorizationAmount,
            shippingOptions: $shippingOptions,
            shippingAddress: $shippingAddress === null ? null : $this->mapToAddress($shippingAddress),
            billingAddress: $billingAddress === null ? null : $this->mapToAddress($billingAddress),
            transactionId: $sdkSession->getLinkedTransaction(),
            metaData: $sdkSession->getMetaData() ?? [],
            shippingPersonalDetails: $shippingAddress === null ? null : $this->mapToPersonalDetails($shippingAddress),
            shippingCompanyDetails: $shippingAddress === null ? null : $this->mapToCompanyDetails($shippingAddress),
            billingPersonalDetails: $billingAddress === null ? null : $this->mapToPersonalDetails($billingAddress),
            billingCompanyDetails: $billingAddress === null ? null : $this->mapToCompanyDetails($billingAddress),
        );
    }

    /**
     * Maps one delivery option the session reports, including whether the customer chose it.
     *
     * An option without its own currency is read in the session's currency, which is the only
     * one the Wallee Portal allows options to be quoted in.
     *
     * Taxes are not read, as for the session's line items: nothing after approval uses them.
     *
     * @param SdkExpressCheckoutShippingOption $sdkOption The option as the SDK returned it.
     * @param CurrencyCode $sessionCurrency The session's currency.
     * @return ShippingOption The domain option.
     */
    protected function mapToShippingOption(
        SdkExpressCheckoutShippingOption $sdkOption,
        CurrencyCode $sessionCurrency,
    ): ShippingOption {
        return new ShippingOption(
            id: (string) $sdkOption->getId(),
            label: (string) $sdkOption->getLabel(),
            amountIncludingTax: (float) $sdkOption->getAmountIncludingTax(),
            currencyCode: $sdkOption->getCurrency() !== null
                ? new CurrencyCode($sdkOption->getCurrency())
                : $sessionCurrency,
            description: $sdkOption->getDescription(),
            selected: $sdkOption->getSelected() === true,
        );
    }

    /**
     * Builds the request that processes an approved session.
     *
     * @param int $sessionId The session to process.
     * @param string $merchantReference The shop's order identifier, unmodified.
     * @param Url $successUrl Where the customer goes after a successful payment.
     * @param Url $failureUrl Where the customer goes after a failed payment.
     * @return SdkExpressCheckoutSessionProcessRequest The request.
     */
    protected function mapToSdkProcessRequest(
        int $sessionId,
        string $merchantReference,
        Url $successUrl,
        Url $failureUrl,
    ): SdkExpressCheckoutSessionProcessRequest {
        $request = new SdkExpressCheckoutSessionProcessRequest();
        $request->setSessionId($sessionId);
        $request->setMerchantReference($merchantReference);
        $request->setSuccessUrl((string) $successUrl);
        $request->setFailureUrl((string) $failureUrl);

        return $request;
    }

    /**
     * Maps one domain line item onto the SDK line item the session accepts.
     *
     * Only the fields the shop is the authority on are set. The API derives the rest — amounts
     * excluding tax, unit prices, aggregated rates, undiscounted totals — from these, and sending
     * a locally computed value would mean two parties rounding the same money independently.
     *
     * @param LineItem $source The domain line item, as the shop plugin filled it in.
     * @return SdkLineItem The SDK line item.
     */
    protected function mapToSdkLineItem(LineItem $source): SdkLineItem
    {
        // Truncates name and SKU to the lengths the API accepts; a rejected payload here would
        // surface as a failed session rather than as a shortened product name.
        $source->sanitize();

        $sdkLineItem = new SdkLineItem();
        $sdkLineItem->setUniqueId($source->uniqueId);
        $sdkLineItem->setSku($source->sku);
        $sdkLineItem->setName($source->name);
        $sdkLineItem->setQuantity($source->quantity);
        $sdkLineItem->setAmountIncludingTax($source->amountIncludingTax);
        $sdkLineItem->setShippingRequired($source->shippingRequired);

        $sdkLineItem->setType(match ($source->type) {
            LineItem::TYPE_DISCOUNT => SdkLineItemType::DISCOUNT,
            LineItem::TYPE_SHIPPING => SdkLineItemType::SHIPPING,
            LineItem::TYPE_FEE => SdkLineItemType::FEE,
            default => SdkLineItemType::PRODUCT,
        });

        if ($source->discountIncludingTax !== null) {
            $sdkLineItem->setDiscountIncludingTax($source->discountIncludingTax);
        }

        if ($source->attributes !== null && !$source->attributes->isEmpty()) {
            $sdkLineItem->setAttributes($this->mapToSdkLineItemAttributes($source->attributes));
        }

        $taxes = $source->getTaxes();

        if ($taxes !== []) {
            $sdkLineItem->setTaxes(array_map(
                fn (Tax $tax): SdkTax => $this->mapToSdkTax($tax),
                $taxes,
            ));
        }

        return $sdkLineItem;
    }

    /**
     * Maps the custom attributes of a line item, keyed the way the API expects them.
     *
     * The attribute's own ID is the array key rather than a field on the attribute: the API
     * models these as a map, and an attribute sent under a numeric key would be stored under that
     * key instead of the shop's.
     *
     * @param LineItemAttributeCollection $attributes The domain attributes.
     * @return array<string, SdkLineItemAttribute> The SDK attributes, keyed by attribute ID.
     */
    protected function mapToSdkLineItemAttributes(LineItemAttributeCollection $attributes): array
    {
        $result = [];

        foreach ($attributes as $attribute) {
            $sdkAttribute = new SdkLineItemAttribute();
            $sdkAttribute->setLabel($attribute->label);
            $sdkAttribute->setValue($attribute->value);

            $result[$attribute->id] = $sdkAttribute;
        }

        return $result;
    }

    /**
     * Maps one tax onto the SDK tax the session's line items carry.
     *
     * @param Tax $source The domain tax.
     * @return SdkTax The SDK tax.
     */
    protected function mapToSdkTax(Tax $source): SdkTax
    {
        $sdkTax = new SdkTax();
        $sdkTax->setTitle($source->title);
        $sdkTax->setRate($source->rate);

        return $sdkTax;
    }
}
