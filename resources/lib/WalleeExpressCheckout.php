<?php

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\OrderProvisioningProviderInterface;
use Wallee\PluginCore\ExpressCheckout\ProvisioningResult;
use Wallee\PluginCore\ExpressCheckout\SessionPersistenceInterface;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Shipping\ErrorCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionsProviderInterface;
use Wallee\PluginCore\Shipping\ShippingOptionsRequest;
use Wallee\PluginCore\Shipping\ShippingOptionsResult;

require_once __DIR__ . '/WalleeTransactionContextBuilder.php';

/*
 * PluginCore's Express Checkout asks the shop for storage, delivery options and the order while it
 * runs. A lib script cannot call plentymarkets, so ExpressCheckoutService (in src/Services) does
 * that work around the lib calls, and the adapters here answer from the call parameters.
 */

/**
 * Keeps the session of the current lib call. ExpressCheckoutService stores it in the plugin's table.
 */
final class WalleeExpressSessionMemory implements SessionPersistenceInterface
{
    /** @var array<string, int> */
    private array $sessionIds = [];

    public ?int $transactionId = null;

    /**
     * With the session the plugin found for the UUID.
     */
    public static function fromParams(): self
    {
        $memory = new self();
        $memory->persist(self::sessionUuid(), (int) SdkRestApi::getParam('sessionId'));
        return $memory;
    }

    public static function sessionUuid(): SessionUuid
    {
        return SessionUuid::fromString((string) SdkRestApi::getParam('sessionUuid'));
    }

    public function persist(SessionUuid $sessionUuid, int $sessionId): void
    {
        $this->sessionIds[$sessionUuid->value] = $sessionId;
    }

    public function findSessionId(SessionUuid $sessionUuid): ?int
    {
        return $this->sessionIds[$sessionUuid->value] ?? null;
    }

    public function linkTransaction(int $sessionId, int $transactionId): void
    {
        $this->transactionId = $transactionId;
    }
}

/**
 * Answers with the delivery options the plugin calculated for each country when the session was
 * created. The callback comes from the Portal, without the customer's basket to calculate them from.
 */
final class WalleeQuotedShippingOptions implements ShippingOptionsProviderInterface
{
    /**
     * @param array<string, list<array{id: string, label: string, amount: float}>> $quotes By country (ISO 3166-1 alpha-2).
     * @param string $currency The currency of the quotes.
     * @param string $declineMessage Shown in the wallet when nothing can be delivered to an address.
     */
    public function __construct(
        private readonly array $quotes,
        private readonly string $currency,
        private readonly string $declineMessage,
    ) {
    }

    public function provide(ShippingOptionsRequest $request): ShippingOptionsResult
    {
        $quotes = $this->quotes[strtoupper((string) $request->shippingAddress?->country)] ?? [];
        if (empty($quotes)) {
            return ShippingOptionsResult::declined(ErrorCode::COUNTRY_UNAVAILABLE, $this->declineMessage);
        }

        $currency = new CurrencyCode($this->currency);
        if (! $currency->equals($request->currencyCode)) {
            return ShippingOptionsResult::declined(ErrorCode::STORE_UNAVAILABLE, $this->declineMessage);
        }

        return ShippingOptionsResult::withOptions(...array_map(
            static fn (array $quote) => new ShippingOption((string) $quote['id'], (string) $quote['label'], $currency->round((float) $quote['amount']), $currency),
            array_values($quotes),
        ));
    }
}

/**
 * The session is not the one the order was created from any more.
 */
final class WalleeExpressSessionChanged extends \RuntimeException
{
}

/**
 * Hands PluginCore the order the plugin has placed already.
 */
final class WalleePlacedOrder implements OrderProvisioningProviderInterface
{
    /**
     * Whether PluginCore got the order. Before that, it has not asked the Portal to charge anything.
     */
    public bool $provisioned = false;

    /**
     * @param string $fingerprint The fingerprint of the session the order was created from.
     */
    public function __construct(
        private readonly WalleeTransactionContextBuilder $builder,
        private readonly array $order,
        private readonly string $fingerprint,
        private readonly string $successUrl,
        private readonly string $failureUrl,
    ) {
    }

    public function provision(ExpressCheckoutSession $session): ProvisioningResult
    {
        if (! hash_equals($this->fingerprint, WalleeExpressSessionMapper::fingerprint($session))) {
            throw new WalleeExpressSessionChanged('The session has changed since the order was created from it.');
        }

        [$currency, $lineItems, $total] = $this->builder->orderCart($this->order);
        $optionId = $session->getSelectedShippingOptionId();
        $expected = new ExpectedContext($currency, $lineItems, $total, $optionId);
        if ($optionId !== null && $expected->findShippingLine() === null) {
            // plentymarkets leaves out free delivery; PluginCore expects a line for the chosen option.
            $shipping = new LineItem();
            $shipping->uniqueId = 'shipping';
            $shipping->sku = $optionId;
            $shipping->name = 'Shipping';
            $shipping->quantity = 1;
            $shipping->amountIncludingTax = 0.0;
            $shipping->type = LineItem::TYPE_SHIPPING;
            $expected = new ExpectedContext($currency, new LineItemCollection(...[...$lineItems->all(), $shipping]), $total, $optionId);
        }

        $result = new ProvisioningResult((string) $this->order['id'], $expected, new Url($this->successUrl), new Url($this->failureUrl));
        $this->provisioned = true;
        return $result;
    }
}

/**
 * For the lib calls that never process a session.
 */
final class WalleeNoOrder implements OrderProvisioningProviderInterface
{
    public function provision(ExpressCheckoutSession $session): ProvisioningResult
    {
        throw new \LogicException('This lib call does not process the session.');
    }
}

/**
 * Turns a session into the array the plugin creates the order from.
 */
final class WalleeExpressSessionMapper
{
    public static function toArray(ExpressCheckoutSession $session): array
    {
        return self::content($session) + [
            'sessionId' => $session->sessionId,
            'state' => $session->state->value,
            'transactionId' => $session->transactionId,
            'fingerprint' => self::fingerprint($session),
        ];
    }

    /**
     * Identifies what the order is created from, to notice a change before the payment.
     */
    public static function fingerprint(ExpressCheckoutSession $session): string
    {
        return hash('sha256', json_encode(self::content($session), JSON_THROW_ON_ERROR));
    }

    private static function content(ExpressCheckoutSession $session): array
    {
        return [
            'amount' => $session->currencyCode->round($session->authorizationAmount),
            'currency' => $session->currencyCode->value,
            'shippingOptionId' => $session->getSelectedShippingOptionId(),
            'shippingAddress' => self::address($session->shippingAddress, $session->shippingPersonalDetails, $session->shippingCompanyDetails),
            'billingAddress' => self::address($session->billingAddress, $session->billingPersonalDetails, $session->billingCompanyDetails),
        ];
    }

    private static function address(?Address $address, ?PersonalDetails $person, ?CompanyDetails $company): ?array
    {
        if ($address === null) {
            return null;
        }
        return [
            'city' => $address->city,
            'country' => $address->country,
            'dependentLocality' => $address->dependentLocality,
            'emailAddress' => $person?->emailAddress,
            'familyName' => $person?->familyName,
            'givenName' => $person?->givenName,
            'organisationName' => $company?->organizationName,
            'phoneNumber' => $address->phoneNumber ?? $person?->mobilePhoneNumber,
            'postCode' => $address->postcode,
            'state' => $address->postalState,
            'street' => $address->street,
        ];
    }
}
