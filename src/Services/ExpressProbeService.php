<?php
namespace Wallee\Services;

use IO\Builder\Order\AddressType;
use IO\Services\BasketService;
use IO\Services\CheckoutService;
use IO\Services\CustomerService;
use IO\Services\OrderService;
use Plenty\Modules\Authorization\Services\AuthHelper;
use Plenty\Modules\Basket\Contracts\BasketItemRepositoryContract;
use Plenty\Modules\Basket\Models\Basket;
use Plenty\Modules\Frontend\Contracts\CurrencyExchangeRepositoryContract;
use Plenty\Modules\Frontend\Session\Storage\Contracts\FrontendSessionStorageFactoryContract;
use Plenty\Modules\Helper\Services\WebstoreHelper;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Modules\Order\Models\Order;
use Plenty\Modules\Order\Property\Models\OrderPropertyType;
use Plenty\Modules\Order\Shipping\Contracts\EUCountryCodesServiceContract;
use Plenty\Modules\Order\Shipping\Contracts\ParcelServicePresetRepositoryContract;
use Plenty\Modules\Order\Shipping\Countries\Contracts\CountryRepositoryContract;
use Plenty\Modules\Webshop\Contracts\ContactRepositoryContract;
use Plenty\Modules\Webshop\Order\Contracts\OrderRepositoryContract as WebshopOrderRepositoryContract;
use Wallee\Helper\OrderHelper;
use Wallee\Helper\PaymentHelper;
use Wallee\Methods\ExpressCheckoutPaymentMethod;

/**
 * TEMPORARY TEST CODE, never part of a release. Tries out what Express Checkout expects from
 * plentymarkets. The methods below the marker are copied from ExpressCheckoutService unchanged.
 */
class ExpressProbeService
{
    const ORDER_STATUS_CANCELLED = 8.0;

    const SESSION_ORDER_ID = 'walleeExpressProbeOrder';

    private $paymentHelper;

    private $orderHelper;

    private $frontendSession;

    private $webstoreHelper;

    private $basketService;

    private $basketItemRepository;

    private $checkoutService;

    private $customerService;

    private $contactRepository;

    private $orderService;

    private $webshopOrderRepository;

    private $orderRepository;

    private $countryRepository;

    private $euCountryService;

    private $shippingPresetRepository;

    private $currencyExchangeRepository;

    public function __construct(
        PaymentHelper $paymentHelper,
        OrderHelper $orderHelper,
        FrontendSessionStorageFactoryContract $frontendSession,
        WebstoreHelper $webstoreHelper,
        BasketService $basketService,
        BasketItemRepositoryContract $basketItemRepository,
        CheckoutService $checkoutService,
        CustomerService $customerService,
        ContactRepositoryContract $contactRepository,
        OrderService $orderService,
        WebshopOrderRepositoryContract $webshopOrderRepository,
        OrderRepositoryContract $orderRepository,
        CountryRepositoryContract $countryRepository,
        EUCountryCodesServiceContract $euCountryService,
        ParcelServicePresetRepositoryContract $shippingPresetRepository,
        CurrencyExchangeRepositoryContract $currencyExchangeRepository
    ) {
        $this->paymentHelper = $paymentHelper;
        $this->orderHelper = $orderHelper;
        $this->frontendSession = $frontendSession;
        $this->webstoreHelper = $webstoreHelper;
        $this->basketService = $basketService;
        $this->basketItemRepository = $basketItemRepository;
        $this->checkoutService = $checkoutService;
        $this->customerService = $customerService;
        $this->contactRepository = $contactRepository;
        $this->orderService = $orderService;
        $this->webshopOrderRepository = $webshopOrderRepository;
        $this->orderRepository = $orderRepository;
        $this->countryRepository = $countryRepository;
        $this->euCountryService = $euCountryService;
        $this->shippingPresetRepository = $shippingPresetRepository;
        $this->currencyExchangeRepository = $currencyExchangeRepository;
    }

    /**
     * Quotes the delivery options of all countries at once, then switches the basket to some of the
     * countries to see whether it arrives at the same amounts.
     */
    public function quotes(int $variationId): array
    {
        $basket = $this->fillBasket($variationId);
        $before = $this->snapshot($basket);
        $start = microtime(true);
        $quotes = $this->getShippingQuotes($basket);
        $milliseconds = (int) round((microtime(true) - $start) * 1000);
        $after = $this->snapshot($this->basketService->getBasket());

        $countries = [];
        foreach ($this->countryRepository->getActiveCountriesList() as $country) {
            $countries[] = [
                'id' => (int) $country->id,
                'iso' => $country->isoCode2,
                'export' => (bool) $this->euCountryService->isExportDelivery((int) $country->id),
                'options' => $quotes[$country->isoCode2] ?? []
            ];
        }

        return [
            'expressMopId' => $this->getMopId(),
            'milliseconds' => $milliseconds,
            'basketCountryIsExport' => (bool) $this->euCountryService->isExportDelivery((int) $before['countryId']),
            'before' => $before,
            'after' => $after,
            'countries' => $countries
        ];
    }

    /**
     * Two ways to get the delivery options of every country, because plentymarkets ignores the
     * country passed to getLastWeightedPresetCombinations() and uses the basket's.
     */
    public function countries(int $variationId): array
    {
        $basket = $this->fillBasket($variationId);
        $before = $this->snapshot($basket);
        $isos = [];
        foreach ($this->countryRepository->getActiveCountriesList() as $country) {
            $isos[(int) $country->id] = $country->isoCode2;
        }

        // 1. Only on the object in memory: the customer's basket is not touched.
        $start = microtime(true);
        $memory = [];
        try {
            foreach ($isos as $id => $iso) {
                $basket->shippingCountryId = $id;
                $memory[$iso] = ['options' => $this->optionsOf($basket, $id)];
            }
        } finally {
            $basket->shippingCountryId = $before['countryId'];
        }
        $memoryTime = (int) round((microtime(true) - $start) * 1000);
        $memoryAfter = $this->snapshot($this->basketService->getBasket());

        // 2. Really switch the basket, and switch it back.
        $start = microtime(true);
        $switched = [];
        try {
            foreach ($isos as $id => $iso) {
                $this->checkoutService->setShippingCountryId($id);
                $current = $this->basketService->getBasket();
                $switched[$iso] = ['options' => $this->optionsOf($current, $id), 'items' => $this->snapshot($current)['items']];
            }
        } finally {
            $this->checkoutService->setShippingCountryId($before['countryId']);
            $this->checkoutService->setShippingProfileId($before['profileId'], true);
        }
        $switchedTime = (int) round((microtime(true) - $start) * 1000);

        return [
            'before' => $before,
            'memory' => ['milliseconds' => $memoryTime, 'after' => $memoryAfter, 'countries' => $memory],
            'switch' => ['milliseconds' => $switchedTime, 'after' => $this->snapshot($this->basketService->getBasket()), 'countries' => $switched]
        ];
    }

    private function optionsOf(Basket $basket, int $countryId): array
    {
        $options = [];
        $profiles = $this->shippingPresetRepository->getLastWeightedPresetCombinations($basket, (int) $this->contactRepository->getContactClassId(), [
            'countryId' => $countryId,
            'webstoreId' => $this->webstoreHelper->getCurrentWebstoreConfiguration()->webstoreId,
            'skipCheckForMethodOfPaymentId' => true
        ]);
        foreach ($profiles as $profile) {
            if (isset($profile['shippingAmount'])) {
                $options[] = ['id' => (int) $profile['parcelServicePresetId'], 'amount' => round((float) $profile['shippingAmount'], 2)];
            }
        }
        return $options;
    }

    /**
     * Switches the basket to a country and delivery option.
     */
    public function switchBasket(string $iso, int $profileId): array
    {
        $before = $this->snapshot($this->basketService->getBasket());
        $this->checkoutService->setShippingCountryId($this->getCountryId($iso));
        $this->checkoutService->setShippingProfileId($profileId, true);

        return ['before' => $before, 'after' => $this->snapshot($this->basketService->getBasket())];
    }

    /**
     * Places an order for the basket like ExpressCheckoutService::placeOrder().
     */
    public function placeOrder(int $variationId, string $iso, array $option): array
    {
        $pluginSession = $this->frontendSession->getPlugin();
        if (! empty($pluginSession->getValue('walleeOriginUrl'))) {
            // The plugin would create a transaction in the Portal for the order.
            return ['error' => 'This session belongs to the PWA. No order was placed.'];
        }
        if (is_null($this->getMopId())) {
            return ['error' => 'The payment method EXPRESS_CHECKOUT does not exist. No order was placed.'];
        }

        $basket = $this->fillBasket($variationId);
        $address = [
            'organisationName' => '', 'givenName' => 'Express', 'familyName' => 'Test', 'emailAddress' => 'express-test@example.com',
            'street' => 'Teststrasse 1', 'dependentLocality' => '', 'postCode' => $iso === 'DE' ? '10115' : '1010', 'city' => 'Teststadt',
            'state' => '', 'country' => $iso, 'phoneNumber' => ''
        ];
        $approval = [
            'shippingAddress' => $address,
            'billingAddress' => $address,
            'shippingOptionId' => $option['id'],
            'currency' => $basket->currency,
            'amount' => round((float) $basket->itemSum + (float) $basket->couponDiscount + (float) $option['amount'], 2)
        ];

        $order = null;
        $pluginSession->setValue(ExpressCheckoutPaymentMethod::SESSION_PLACING_ORDER, 1);
        try {
            $this->applyApproval($approval);

            $basket = $this->basketService->getBasket();
            $expected = [
                'mopId' => $this->getMopId(),
                'profileId' => (int) $approval['shippingOptionId'],
                'countryId' => $this->getCountryId($iso),
                'total' => $approval['amount'],
                'currency' => $approval['currency']
            ];
            if ($basket->currency !== $approval['currency']
                || (int) $basket->shippingProfileId !== (int) $approval['shippingOptionId']
                || round((float) $basket->basketAmount, 2) !== round((float) $approval['amount'], 2)) {
                return ['error' => 'The basket has another total than the quote. No order was placed.', 'expected' => $expected, 'basket' => $this->snapshot($basket)];
            }

            $order = $this->webshopOrderRepository->placeOrder();
            $pluginSession->setValue(self::SESSION_ORDER_ID, (int) $order->id);
            $this->orderService->complete($order);
        } finally {
            $pluginSession->unsetKey(ExpressCheckoutPaymentMethod::SESSION_PLACING_ORDER);
        }

        return ['orderId' => (int) $order->id, 'expected' => $expected, 'order' => $this->describe((int) $order->id)];
    }

    /**
     * Cancels the order this session placed, and no other.
     */
    public function cancelOrder(): array
    {
        $orderId = (int) $this->frontendSession->getPlugin()->getValue(self::SESSION_ORDER_ID);
        if ($orderId <= 0) {
            return ['error' => 'This session has placed no test order.'];
        }
        $orderRepository = $this->orderRepository;
        $this->unguarded(function () use ($orderRepository, $orderId) {
            return $orderRepository->updateOrder(['statusId' => self::ORDER_STATUS_CANCELLED], $orderId);
        });

        return ['orderId' => $orderId, 'order' => $this->describe($orderId)];
    }

    private function fillBasket(int $variationId): Basket
    {
        $basket = $this->basketService->getBasket();
        if (empty($basket->basketItems) || count($basket->basketItems) === 0) {
            $this->basketItemRepository->addBasketItem(['variationId' => $variationId, 'quantity' => 1]);
            $basket = $this->basketService->getBasket();
        }
        return $basket;
    }

    private function snapshot(Basket $basket): array
    {
        return [
            'countryId' => (int) $basket->shippingCountryId,
            'profileId' => (int) $basket->shippingProfileId,
            'mopId' => (int) $basket->methodOfPaymentId,
            'currency' => $basket->currency,
            'items' => round((float) $basket->itemSum + (float) $basket->couponDiscount, 2),
            'shipping' => round((float) $basket->shippingAmount, 2),
            'total' => round((float) $basket->basketAmount, 2)
        ];
    }

    private function describe(int $orderId): array
    {
        $order = $this->loadOrder($orderId);

        return [
            'status' => (float) $order->statusId,
            'mopId' => (int) $this->orderHelper->getOrderPropertyValue($order, OrderPropertyType::PAYMENT_METHOD),
            'profileId' => (int) $this->orderHelper->getOrderPropertyValue($order, OrderPropertyType::SHIPPING_PROFILE),
            'countryId' => (int) $order->deliveryAddress->countryId,
            'total' => round((float) $order->amounts[0]->invoiceTotal, 2),
            'currency' => $order->amounts[0]->currency
        ];
    }

    // --- Copied from ExpressCheckoutService ---
    /**
     * Puts the wallet's addresses and delivery option into the checkout.
     *
     * @param array $approval
     */
    private function applyApproval(array $approval)
    {
        $shipping = $approval['shippingAddress'];
        $billing = $approval['billingAddress'];
        $email = $shipping['emailAddress'] ?? $billing['emailAddress'] ?? null;
        // Wallets may leave out parts of the billing address.
        if (empty($billing['street']) || empty($billing['postCode']) || empty($billing['city']) || empty($billing['country']) || is_null($this->getCountryId($billing['country']))) {
            $billing = $shipping;
        }

        $this->customerService->createAddress($this->getAddressData($billing, $email), AddressType::BILLING);
        $this->customerService->createAddress($this->getAddressData($shipping, $email), AddressType::DELIVERY);
        $this->checkoutService->setShippingCountryId($this->getCountryId($shipping['country']));
        $this->checkoutService->setShippingProfileId((int) $approval['shippingOptionId'], true);
        $this->checkoutService->setMethodOfPaymentId($this->getMopId());
    }

    /**
     * Calculates the delivery options for each country the shop delivers to, like
     * IO\Services\CheckoutService::getShippingProfileList() does for the basket's country. That
     * method cannot be used because it also changes the basket's shipping profile.
     *
     * @param Basket $basket
     * @return array The options' ID, label and amount, by the country's ISO code.
     */
    private function getShippingQuotes(Basket $basket): array
    {
        $webstoreId = $this->webstoreHelper->getCurrentWebstoreConfiguration()->webstoreId;
        $contactClassId = (int) $this->contactRepository->getContactClassId();
        $mopId = $this->getMopId();
        $convert = $basket->currency !== $this->currencyExchangeRepository->getDefaultCurrency();
        // The wallet only adds the delivery costs. Countries where the items' prices would change,
        // because one is an export and the other is not, are left out.
        $isExport = $this->euCountryService->isExportDelivery((int) $basket->shippingCountryId);

        $quotes = [];
        foreach ($this->countryRepository->getActiveCountriesList() as $country) {
            if ($this->euCountryService->isExportDelivery((int) $country->id) !== $isExport) {
                continue;
            }
            $profiles = $this->shippingPresetRepository->getLastWeightedPresetCombinations($basket, $contactClassId, [
                'countryId' => $country->id,
                'webstoreId' => $webstoreId,
                'skipCheckForMethodOfPaymentId' => true
            ]);
            foreach ($profiles as $profile) {
                if (! isset($profile['shippingAmount']) || in_array($mopId, $profile['excludedPaymentMethodIds'] ?? [])) {
                    continue;
                }
                $amount = $basket->shippingDeleteByCoupon ? 0.0 : (float) $profile['shippingAmount'];
                $quotes[$country->isoCode2][] = [
                    'id' => (string) $profile['parcelServicePresetId'],
                    'label' => trim(($profile['parcelServiceName'] ?? '') . ' ' . ($profile['parcelServicePresetName'] ?? '')) ?: 'Shipping',
                    'amount' => round($convert ? $this->currencyExchangeRepository->convertFromDefaultCurrency($basket->currency, $amount) : $amount, 2)
                ];
            }
        }
        return $quotes;
    }

    /**
     * Converts a wallet's address for IO\Services\CustomerService::createAddress().
     *
     * @param array $address
     * @param string|null $email
     * @return array
     */
    private function getAddressData(array $address, $email): array
    {
        $countryId = $this->getCountryId($address['country']);
        $lines = explode("\n", str_replace("\r", '', trim((string) $address['street'])), 2);
        [$street, $houseNumber] = $this->splitStreet(trim($lines[0]));
        [$firstName, $lastName] = $this->splitName(trim((string) $address['givenName']), trim((string) $address['familyName']));

        return [
            'gender' => null,
            'name1' => (string) $address['organisationName'],
            'name2' => $firstName,
            'name3' => $lastName,
            'address1' => $street,
            'address2' => $houseNumber,
            'address3' => trim(str_replace("\n", ' ', $lines[1] ?? '') . ' ' . $address['dependentLocality']),
            'postalCode' => (string) $address['postCode'],
            'town' => (string) $address['city'],
            'countryId' => $countryId,
            'stateId' => $this->getStateId($countryId, (string) $address['state']),
            'email' => (string) $email,
            'telephone' => (string) $address['phoneNumber']
        ];
    }

    /**
     * Wallets have one line for street and house number, plentymarkets has two and requires both
     * for most countries.
     *
     * @return string[]
     */
    private function splitStreet(string $street): array
    {
        if (preg_match('/^(.+?)[\s,]+(\d+\s?[a-zA-Z]?(?:\s?[-\/]\s?\d+\s?[a-zA-Z]?)*)$/', $street, $matches)) {
            return [$matches[1], $matches[2]];
        }
        if (preg_match('/^(\d+\s?[a-zA-Z]?),?\s+(.+)$/', $street, $matches)) {
            return [$matches[2], $matches[1]];
        }
        return [$street, '-'];
    }

    /**
     * plentymarkets requires a first and a last name, a wallet may have only one of them.
     *
     * @return string[]
     */
    private function splitName(string $firstName, string $lastName): array
    {
        if ($firstName === '' || $lastName === '') {
            $parts = explode(' ', $firstName . $lastName, 2);
            return [$parts[0] ?: '-', $parts[1] ?? '-'];
        }
        return [$firstName, $lastName];
    }

    /**
     *
     * @return int|null
     */
    private function getCountryId(string $isoCode)
    {
        // Not only the active countries: the shop need not deliver to the country of the billing address.
        foreach ([$this->countryRepository->getActiveCountriesList(), $this->countryRepository->getCountriesList(0, [])] as $countries) {
            foreach ($countries as $country) {
                if (strcasecmp((string) $country->isoCode2, $isoCode) === 0) {
                    return (int) $country->id;
                }
            }
        }
        return null;
    }

    private function getStateId($countryId, string $state)
    {
        if ($state === '') {
            return null;
        }
        try {
            // The code comes with or without the country, like in "US-CA".
            $parts = explode('-', $state);
            return $this->countryRepository->getCountryStateByIso($countryId, end($parts))->id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     *
     * @return int|null
     */
    private function getMopId()
    {
        $mopId = $this->paymentHelper->getPaymentMopId(ExpressCheckoutPaymentMethod::PAYMENT_KEY);

        return is_numeric($mopId) ? (int) $mopId : null;
    }

    private function loadOrder(int $orderId): Order
    {
        $orderRepository = $this->orderRepository;

        return $this->unguarded(function () use ($orderRepository, $orderId) {
            return $orderRepository->findOrderById($orderId);
        });
    }

    private function unguarded(\Closure $callback)
    {
        return pluginApp(AuthHelper::class)->processUnguarded($callback);
    }
}
