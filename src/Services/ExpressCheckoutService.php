<?php
namespace Wallee\Services;

use IO\Builder\Order\AddressType;
use IO\Helper\Utils;
use IO\Services\BasketService;
use IO\Services\CheckoutService;
use IO\Services\CustomerService;
use IO\Services\OrderService;
use Plenty\Modules\Accounting\Contracts\AccountingLocationRepositoryContract;
use Plenty\Modules\Accounting\Contracts\DetermineShopCountryContract;
use Plenty\Modules\Accounting\Vat\Contracts\VatRepositoryContract;
use Plenty\Modules\Authorization\Services\AuthHelper;
use Plenty\Modules\Basket\Models\Basket;
use Plenty\Modules\Frontend\Contracts\CurrencyExchangeRepositoryContract;
use Plenty\Modules\Frontend\Services\VatService;
use Plenty\Modules\Frontend\Session\Storage\Contracts\FrontendSessionStorageFactoryContract;
use Plenty\Modules\Helper\Services\WebstoreHelper;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Modules\Order\Models\Order;
use Plenty\Modules\Order\Shipping\Contracts\EUCountryCodesServiceContract;
use Plenty\Modules\Order\Shipping\Contracts\ParcelServicePresetRepositoryContract;
use Plenty\Modules\Order\Shipping\Countries\Contracts\CountryRepositoryContract;
use Plenty\Modules\Webshop\Contracts\ContactRepositoryContract;
use Plenty\Modules\Webshop\Contracts\SessionStorageRepositoryContract;
use Plenty\Modules\Webshop\Order\Contracts\OrderRepositoryContract as WebshopOrderRepositoryContract;
use Plenty\Plugin\CachingRepository;
use Plenty\Plugin\ConfigRepository;
use Plenty\Plugin\Log\Loggable;
use Plenty\Plugin\Translation\Translator;
use Wallee\Helper\OrderAccessHelper;
use Wallee\Helper\PaymentHelper;
use Wallee\Methods\ExpressCheckoutPaymentMethod;
use Wallee\Models\ExpressCheckoutSession;
use Wallee\Repositories\ExpressCheckoutSessionRepository;

/**
 * Does the shop's part of Express Checkout: the wallet buttons that let customers of the PWA pay
 * from the cart. PluginCore does the rest in the lib scripts, which cannot call plentymarkets.
 */
class ExpressCheckoutService
{

    use Loggable;

    /**
     * Session key holding the UUIDs of the sessions created for this visitor.
     */
    const SESSION_UUIDS = 'walleeExpressSessions';

    const MAX_SESSION_UUIDS = 10;

    /**
     * The status of a cancelled order.
     */
    const ORDER_STATUS_CANCELLED = 8.0;

    /**
     * How long, in minutes, a request may take to complete a session before another one may try.
     */
    const LOCK_MINUTES = 5;

    /**
     * How long, in minutes, the delivery options of an unchanged basket are reused. After a price
     * change in the shop, the outdated price fails the check before the order is placed.
     */
    const QUOTES_MINUTES = 15;

    private $pluginCoreService;

    private $paymentService;

    private $paymentHelper;

    private $orderAccessHelper;

    private $sessionRepository;

    private $config;

    private $cache;

    private $frontendSession;

    private $sessionStorage;

    private $webstoreHelper;

    private $basketService;

    private $checkoutService;

    private $customerService;

    private $contactRepository;

    private $orderService;

    private $webshopOrderRepository;

    private $orderRepository;

    private $countryRepository;

    private $euCountryService;

    private $shopCountry;

    private $vatService;

    private $accountingLocationRepository;

    private $vatRepository;

    private $shippingPresetRepository;

    private $currencyExchangeRepository;

    private $translator;

    public function __construct(
        PluginCoreService $pluginCoreService,
        PaymentService $paymentService,
        PaymentHelper $paymentHelper,
        OrderAccessHelper $orderAccessHelper,
        ExpressCheckoutSessionRepository $sessionRepository,
        ConfigRepository $config,
        CachingRepository $cache,
        FrontendSessionStorageFactoryContract $frontendSession,
        SessionStorageRepositoryContract $sessionStorage,
        WebstoreHelper $webstoreHelper,
        BasketService $basketService,
        CheckoutService $checkoutService,
        CustomerService $customerService,
        ContactRepositoryContract $contactRepository,
        OrderService $orderService,
        WebshopOrderRepositoryContract $webshopOrderRepository,
        OrderRepositoryContract $orderRepository,
        CountryRepositoryContract $countryRepository,
        EUCountryCodesServiceContract $euCountryService,
        DetermineShopCountryContract $shopCountry,
        VatService $vatService,
        AccountingLocationRepositoryContract $accountingLocationRepository,
        VatRepositoryContract $vatRepository,
        ParcelServicePresetRepositoryContract $shippingPresetRepository,
        CurrencyExchangeRepositoryContract $currencyExchangeRepository,
        Translator $translator
    ) {
        $this->pluginCoreService = $pluginCoreService;
        $this->paymentService = $paymentService;
        $this->paymentHelper = $paymentHelper;
        $this->orderAccessHelper = $orderAccessHelper;
        $this->sessionRepository = $sessionRepository;
        $this->config = $config;
        $this->cache = $cache;
        $this->frontendSession = $frontendSession;
        $this->sessionStorage = $sessionStorage;
        $this->webstoreHelper = $webstoreHelper;
        $this->basketService = $basketService;
        $this->checkoutService = $checkoutService;
        $this->customerService = $customerService;
        $this->contactRepository = $contactRepository;
        $this->orderService = $orderService;
        $this->webshopOrderRepository = $webshopOrderRepository;
        $this->orderRepository = $orderRepository;
        $this->countryRepository = $countryRepository;
        $this->euCountryService = $euCountryService;
        $this->shopCountry = $shopCountry;
        $this->vatService = $vatService;
        $this->accountingLocationRepository = $accountingLocationRepository;
        $this->vatRepository = $vatRepository;
        $this->shippingPresetRepository = $shippingPresetRepository;
        $this->currencyExchangeRepository = $currencyExchangeRepository;
        $this->translator = $translator;
    }

    /**
     * Creates a session for the current basket.
     *
     * @return array The session token and the URL of the script that renders the buttons. No token
     *         but a 'reason' when the basket cannot be paid with Express Checkout, and also 'retry'
     *         when another request is still reading the delivery options of the same basket.
     */
    public function createSession()
    {
        $returnUrl = $this->paymentService->getPwaUrl('/express-checkout');
        if ($this->config->get('wallee.express_checkout_active') != 'true') {
            return $this->noSession('it is switched off in the plugin configuration');
        }
        if (is_null($returnUrl)) {
            return $this->noSession('the shop does not know the address of the PWA');
        }
        if (is_null($this->getMopId())) {
            return $this->noSession('the payment method is missing, deploy the plugin set again');
        }
        // The wallet shows prices including tax only.
        if ($this->contactRepository->showNetPrices()) {
            return $this->noSession($this->getNetExportReason($this->basketService->getBasket()) ?? 'the customer sees net prices');
        }

        // Another request may have switched the basket to another country for a moment, see
        // calculateShippingQuotes(). This one must not take that country for the customer's.
        $lock = 'walleeExpressQuoting_' . $this->basketService->getBasket()->id;
        if (! $this->cache->add($lock, 1, 1)) {
            return $this->noSession('another request is still reading the delivery options of this cart') + ['retry' => true];
        }
        try {
            $basket = $this->basketService->getBasket();
            $total = $this->getTotalWithoutShipping($basket);
            if (empty($basket->basketItems) || $total <= 0) {
                return $this->noSession('there is nothing to pay');
            }
            if ($total < $this->getMinimumOrderValue($basket)) {
                return $this->noSession('the cart is below the minimum order value');
            }
            $quotes = $this->getShippingQuotes($basket);
            $basket = $this->basketService->getBasket();
        } finally {
            $this->cache->forget($lock);
        }
        if (empty($quotes)) {
            return $this->noSession($this->getNetExportReason($basket) ?? 'the cart has no delivery country, or no country has a delivery option for it');
        }

        $session = $this->pluginCoreService->call('createExpressSession', [
            'expressCheckoutEnabled' => true,
            'testEnvironment' => $this->config->get('wallee.express_checkout_test') == 'true',
            'returnUrl' => $returnUrl,
            'shippingCallbackUrl' => $this->paymentService->getRestUrl('express-shipping'),
            'basket' => [
                'currency' => $basket->currency,
                'couponDiscount' => (float) $basket->couponDiscount,
                'totalWithoutShipping' => $this->getTotalWithoutShipping($basket)
            ],
            'basketItems' => $this->paymentService->getBasketItems($basket)
        ]);
        if (! is_array($session) || ! empty($session['error']) || empty($session['scriptUrl'])) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressSessionCreationFailed', $session);
            return $this->noSession('the session could not be created, see the log in the backend');
        }

        /** @var ExpressCheckoutSession $row */
        $row = pluginApp(ExpressCheckoutSession::class);
        $row->sessionUuid = $session['sessionUuid'];
        $row->sessionId = (int) $session['sessionId'];
        $row->spaceId = (int) $this->config->get('wallee.space_id');
        $row->basketFingerprint = $this->getBasketFingerprint($basket);
        // The callback comes without the customer's language, so its message is stored too.
        $row->quotes = json_encode([
            'currency' => $basket->currency,
            'countries' => $quotes,
            'declineMessage' => $this->translator->trans('wallee::Template.expressCheckoutNoDelivery')
        ]);
        $row->createdAt = time();
        $this->sessionRepository->save($row);
        $this->rememberSession($row->sessionUuid);

        return [
            'sessionToken' => $session['sessionToken'],
            'scriptUrl' => $session['scriptUrl']
        ];
    }

    /**
     * @param string $reason Written to the browser console for merchants and developers. The
     *         customer sees no message.
     * @return array
     */
    private function noSession(string $reason): array
    {
        return ['sessionToken' => null, 'reason' => $reason];
    }

    /**
     * @param Basket $basket
     * @return string|null Null when the basket's country is not the reason.
     */
    private function getNetExportReason(Basket $basket)
    {
        if ((int) $basket->shippingCountryId <= 0 || ! $this->isNetExport((int) $basket->shippingCountryId)) {
            return null;
        }

        return 'orders to the delivery country of this cart are created without VAT, because "Amounts in orders for export deliveries" is set to Net and the location has no VAT rates for that country';
    }

    /**
     *
     * @param string $sessionUuid
     * @return ExpressCheckoutSession|null
     */
    public function findSession(string $sessionUuid)
    {
        $sessionUuid = strtolower(trim($sessionUuid));

        return $sessionUuid === '' ? null : $this->sessionRepository->findByUuid($sessionUuid);
    }

    /**
     * Answers the Portal's request for delivery options.
     *
     * @param ExpressCheckoutSession $session
     * @param string $body The request's body.
     * @return array The HTTP status and the body of the response.
     */
    public function answerShippingCallback(ExpressCheckoutSession $session, string $body): array
    {
        $quotes = json_decode($session->quotes, true);
        $answer = $this->pluginCoreService->call('answerExpressShipping', [
            'spaceId' => $session->spaceId,
            'sessionId' => $session->sessionId,
            'sessionUuid' => $session->sessionUuid,
            'body' => $body,
            'quotes' => $quotes['countries'],
            'currency' => $quotes['currency'],
            'declineMessage' => $quotes['declineMessage']
        ]);
        if (! is_array($answer) || ! empty($answer['error']) || $answer['status'] != 200) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressShippingCallbackFailed', $answer);
        }

        return is_array($answer) && empty($answer['error']) ? $answer : ['status' => 500, 'body' => ''];
    }

    /**
     * Places the order for a session the customer has approved, and pays it.
     *
     * Calling it again, for example by reloading the page, returns the same result.
     *
     * @param string $sessionUuid
     * @return array The status 'redirect' with the URL to go to, 'failed' when the customer has to
     *         go back to the cart, or 'pending' while another request completes the session or the
     *         Portal does not report the approval yet.
     */
    public function complete(string $sessionUuid): array
    {
        $session = $this->findSession($sessionUuid);
        if (is_null($session) || ! in_array($session->sessionUuid, $this->getOwnSessionUuids(), true)) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressSessionNotOwn', [
                'sessionId' => is_null($session) ? null : $session->sessionId,
                'ownSessions' => count($this->getOwnSessionUuids())
            ]);
            return ['status' => 'failed'];
        }

        $lock = 'walleeExpressComplete_' . $session->id;
        if (! $this->cache->add($lock, 1, self::LOCK_MINUTES)) {
            return ['status' => 'pending'];
        }
        try {
            // Another request may have completed the session before this one got the lock.
            $session = $this->findSession($sessionUuid);
            if ($session->status === ExpressCheckoutSession::STATUS_CREATED && ! $this->placeAndPayOrder($session)) {
                return ['status' => 'pending'];
            }

            return $this->getResult($session);
        } finally {
            $this->cache->forget($lock);
        }
    }

    private function getResult(ExpressCheckoutSession $session): array
    {
        if ($session->status === ExpressCheckoutSession::STATUS_FAILED || empty($session->orderId)) {
            return ['status' => 'failed'];
        }
        if (! empty($session->redirectUrl)) {
            return ['status' => 'redirect', 'redirectUrl' => $session->redirectUrl];
        }

        // Whether the payment went through is not known yet. The order exists, so the customer must
        // not be asked to buy again.
        return ['status' => 'redirect', 'redirectUrl' => $this->paymentService->getSuccessUrl($this->loadOrder($session->orderId))];
    }

    /**
     * @param ExpressCheckoutSession $session
     * @return bool False when the Portal does not report the approval yet, so it has to be tried again.
     */
    private function placeAndPayOrder(ExpressCheckoutSession $session): bool
    {
        $approval = $this->pluginCoreService->call('readExpressSession', [
            'spaceId' => $session->spaceId,
            'sessionId' => $session->sessionId
        ]);
        if (! is_array($approval) || ! empty($approval['error'])) {
            // Nothing has happened yet, so the customer may reload the page.
            $this->getLogger(__METHOD__)->error('Wallee::ExpressSessionReadFailed', $approval);
            return true;
        }

        if ($approval['state'] !== 'APPROVED') {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressSessionNotApproved', [
                'sessionId' => $session->sessionId,
                'state' => $approval['state']
            ]);
            return $approval['state'] !== 'PENDING';
        }

        $orderId = $this->placeOrder($session, $approval);
        if (is_null($orderId)) {
            $session->status = ExpressCheckoutSession::STATUS_FAILED;
            $this->sessionRepository->save($session);
            return true;
        }

        $session->orderId = $orderId;
        $session->status = ExpressCheckoutSession::STATUS_ORDERED;
        $this->sessionRepository->save($session);

        $this->payOrder($session, $approval['fingerprint']);
        if ($session->status !== ExpressCheckoutSession::STATUS_FAILED) {
            $this->emptyBasket();
        }

        return true;
    }

    /**
     * Empties the basket like the shop does on the ExecutePayment event, which Express Checkout
     * does not trigger.
     */
    private function emptyBasket()
    {
        try {
            $this->basketService->deleteBasket();
            $this->customerService->resetGuestAddresses();
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressBasketNotEmptied', ['message' => $e->getMessage()]);
        }
    }

    /**
     * Places the order with the wallet's addresses and delivery option.
     *
     * @param ExpressCheckoutSession $session
     * @param array $approval What the customer approved.
     * @return int|null The order's ID, or null when the basket is not what the customer approved. The
     *         basket is left as it was then.
     */
    private function placeOrder(ExpressCheckoutSession $session, array $approval)
    {
        $basket = $this->basketService->getBasket();
        if ($this->getBasketFingerprint($basket) !== $session->basketFingerprint) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressBasketChanged', [
                'sessionId' => $session->sessionId,
                'sessionCurrency' => json_decode($session->quotes, true)['currency'] ?? null,
                'basket' => $this->getBasketContent($basket)
            ]);
            return null;
        }

        $before = $this->getCheckoutState($basket);
        $pluginSession = $this->frontendSession->getPlugin();
        $pluginSession->setValue(ExpressCheckoutPaymentMethod::SESSION_PLACING_ORDER, 1);
        $order = null;
        try {
            // A transaction of an abandoned checkout must not be linked to this order.
            $this->paymentService->forgetCheckoutTransaction();
            $this->applyApproval($approval);

            $basket = $this->basketService->getBasket();
            if ($basket->currency !== $approval['currency']
                || (int) $basket->shippingProfileId !== (int) $approval['shippingOptionId']
                || round((float) $basket->basketAmount, 2) !== round((float) $approval['amount'], 2)) {
                $this->getLogger(__METHOD__)->error('Wallee::ExpressTotalMismatch', [
                    'sessionId' => $session->sessionId,
                    'approved' => [$approval['amount'], $approval['currency'], $approval['shippingOptionId']],
                    'basket' => [$basket->basketAmount, $basket->currency, $basket->shippingProfileId]
                ]);
                return null;
            }

            $order = $this->webshopOrderRepository->placeOrder();
            $this->orderService->complete($order);

            return (int) $order->id;
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressOrderFailed', [
                'sessionId' => $session->sessionId,
                'orderId' => is_null($order) ? null : $order->id,
                'message' => $e->getMessage()
            ]);
            return is_null($order) ? null : (int) $order->id;
        } finally {
            $pluginSession->unsetKey(ExpressCheckoutPaymentMethod::SESSION_PLACING_ORDER);
            if (is_null($order)) {
                $this->restoreCheckout($before);
            }
        }
    }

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

    private function getCheckoutState(Basket $basket): array
    {
        return [
            'billingAddressId' => (int) $basket->customerInvoiceAddressId,
            'shippingAddressId' => (int) $basket->customerShippingAddressId,
            'shippingCountryId' => (int) $basket->shippingCountryId,
            'shippingProfileId' => (int) $basket->shippingProfileId,
            'mopId' => (int) $basket->methodOfPaymentId,
            'guestEmail' => $this->sessionStorage->getSessionValue(SessionStorageRepositoryContract::GUEST_EMAIL)
        ];
    }

    private function restoreCheckout(array $before)
    {
        try {
            $basket = $this->basketService->getBasket();
            if ((int) $basket->customerInvoiceAddressId !== $before['billingAddressId']) {
                $this->basketService->setBillingAddressId($before['billingAddressId']);
            }
            if ((int) $basket->customerShippingAddressId !== $before['shippingAddressId']) {
                $this->basketService->setDeliveryAddressId($before['shippingAddressId']);
            }
            $this->sessionStorage->setSessionValue(SessionStorageRepositoryContract::GUEST_EMAIL, $before['guestEmail']);
            if ($before['shippingCountryId'] > 0) {
                $this->checkoutService->setShippingCountryId($before['shippingCountryId']);
            }
            if ($before['shippingProfileId'] > 0) {
                $this->checkoutService->setShippingProfileId($before['shippingProfileId'], true);
            }
            if ((int) $this->basketService->getBasket()->methodOfPaymentId !== $before['mopId']) {
                $this->checkoutService->setMethodOfPaymentId($before['mopId']);
            }
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressCheckoutRestoreFailed', ['message' => $e->getMessage()]);
        }
    }

    private function payOrder(ExpressCheckoutSession $session, string $fingerprint)
    {
        $processing = false;
        try {
            $order = $this->loadOrder($session->orderId);
            $parameters = [
                'spaceId' => $session->spaceId,
                'sessionId' => $session->sessionId,
                'sessionUuid' => $session->sessionUuid,
                'fingerprint' => $fingerprint,
                'order' => $order,
                'successUrl' => $this->paymentService->getSuccessUrl($order),
                'failureUrl' => $this->paymentService->getFailedUrl($order)
            ];
            $processing = true;
            $result = $this->pluginCoreService->call('processExpressSession', $parameters);
            $status = is_array($result) && isset($result['status']) ? $result['status'] : 'unclear';
        } catch (\Throwable $e) {
            $result = ['message' => $e->getMessage()];
            $status = $processing ? 'unclear' : 'rejected';
        }

        if ($status === 'processed') {
            $session->status = ExpressCheckoutSession::STATUS_PROCESSED;
            $session->redirectUrl = $result['redirectUrl'];
            $session->transactionId = (int) ($result['transactionId'] ?? 0);
            $this->sessionRepository->save($session);
            $this->bookPayment($session);
            return;
        }

        $this->getLogger(__METHOD__)->error('Wallee::ExpressPaymentFailed', [
            'orderId' => $session->orderId,
            'status' => $status,
            'result' => $result
        ]);
        $session->status = $status === 'unclear' ? ExpressCheckoutSession::STATUS_UNCLEAR : ExpressCheckoutSession::STATUS_FAILED;
        $this->sessionRepository->save($session);
        if ($session->status === ExpressCheckoutSession::STATUS_FAILED) {
            $this->cancelOrder($session->orderId);
        }
    }

    /**
     * Books the payment of the order. If that fails, the transaction's webhook does it.
     *
     * @param ExpressCheckoutSession $session
     */
    private function bookPayment(ExpressCheckoutSession $session)
    {
        if (empty($session->transactionId)) {
            return;
        }
        try {
            $this->orderAccessHelper->rememberTransaction($session->transactionId);
            $transaction = $this->pluginCoreService->call('getTransaction', [
                'id' => $session->transactionId,
                'spaceId' => $session->spaceId
            ]);
            if (! is_array($transaction) || ! empty($transaction['error'])) {
                throw new \Exception($transaction['error_msg'] ?? 'The transaction was not found.');
            }
            $this->paymentHelper->bookExpressPayment($transaction, $session->orderId);
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressPaymentBookingFailed', [
                'orderId' => $session->orderId,
                'transactionId' => $session->transactionId,
                'message' => $e->getMessage()
            ]);
        }
    }

    /**
     * Cancels an order that was not charged. Its items are still in the basket.
     *
     * @param int $orderId
     */
    private function cancelOrder(int $orderId)
    {
        try {
            $orderRepository = $this->orderRepository;
            $this->unguarded(function () use ($orderRepository, $orderId) {
                return $orderRepository->updateOrder(['statusId' => self::ORDER_STATUS_CANCELLED], $orderId);
            });
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::ExpressOrderCancellationFailed', [
                'orderId' => $orderId,
                'message' => $e->getMessage()
            ]);
        }
    }

    /**
     * Returns the delivery options for each country the shop delivers to.
     *
     * @param Basket $basket
     * @return array The options' ID, label and amount, by the country's ISO code.
     */
    private function getShippingQuotes(Basket $basket): array
    {
        $cacheKey = 'walleeExpressQuotes_' . md5(json_encode([
            $basket->id,
            $this->getBasketFingerprint($basket),
            (bool) $basket->shippingDeleteByCoupon,
            (int) $this->contactRepository->getContactClassId(),
            $this->webstoreHelper->getCurrentWebstoreConfiguration()->webstoreId,
            $this->frontendSession->getLocaleSettings()->language
        ]));
        $quotes = $this->cache->get($cacheKey);
        if (! is_array($quotes)) {
            $quotes = $this->calculateShippingQuotes($basket);
            if (! empty($quotes)) {
                $this->cache->put($cacheKey, $quotes, self::QUOTES_MINUTES);
            }
        }

        return $quotes;
    }

    /**
     * Calculates the delivery options by switching the basket to each country and back.
     *
     * plentymarkets only calculates them for the country the basket really has: it ignores the
     * country passed to getLastWeightedPresetCombinations().
     *
     * @param Basket $basket
     * @return array
     */
    private function calculateShippingQuotes(Basket $basket): array
    {
        $before = $this->getCheckoutState($basket);
        // Without a country, the basket could not be switched back. Switching back to a country
        // whose orders are net makes the shop show net prices.
        if ($before['shippingCountryId'] <= 0 || $this->isNetExport($before['shippingCountryId'])) {
            return [];
        }

        $countryIds = [];
        foreach ($this->countryRepository->getActiveCountriesList() as $country) {
            // The customer would approve a total including VAT, which is not the order's.
            if (! $this->isNetExport((int) $country->id)) {
                $countryIds[$country->isoCode2] = (int) $country->id;
            }
        }

        $total = $this->getTotalWithoutShipping($basket);
        $quotes = [];
        $switched = false;
        try {
            foreach ($countryIds as $isoCode => $countryId) {
                if ($switched || $countryId !== $before['shippingCountryId']) {
                    $switched = true;
                    $this->checkoutService->setShippingCountryId($countryId);
                    $basket = $this->basketService->getBasket();
                }
                // The wallet only adds the delivery costs, so the items must cost the same there.
                if ((int) $basket->shippingCountryId === $countryId && $this->getTotalWithoutShipping($basket) === $total) {
                    $options = $this->getShippingOptions($basket);
                    if (! empty($options)) {
                        $quotes[$isoCode] = $options;
                    }
                }
            }
        } finally {
            if ($switched) {
                $this->restoreCheckout($before);
            }
        }

        return $quotes;
    }

    /**
     * Returns whether plentymarkets takes the VAT off orders delivered to the country. It does so
     * for exports, seen from the shop's own country, unless the merchant has set them to gross or
     * has entered VAT rates for the country.
     *
     * @param int $countryId
     * @return bool
     */
    private function isNetExport(int $countryId): bool
    {
        $shopCountryId = $this->shopCountry->getCountryIdByPlentyId((int) Utils::getPlentyId());
        if (! $this->euCountryService->isExportDelivery($countryId, $shopCountryId)) {
            return false;
        }

        $locationId = $this->vatService->getLocationId($countryId);

        return $this->accountingLocationRepository->getSettings($locationId)->isInvoiceExportNet && ! $this->hasVatRates($locationId, $countryId);
    }

    /**
     * Returns whether the location has VAT rates of its own for the country.
     *
     * @param int $locationId
     * @param int $countryId
     * @return bool
     */
    private function hasVatRates(int $locationId, int $countryId): bool
    {
        try {
            $vat = $this->vatRepository->getVat($locationId, $countryId);
        } catch (\Throwable $e) {
            // Without an answer, the country is not offered.
            $this->getLogger(__METHOD__)->debug('Wallee::ExpressVatRatesNotFound', [
                'locationId' => $locationId,
                'countryId' => $countryId,
                'message' => $e->getMessage()
            ]);
            return false;
        }

        // The location's rates for another country, or only for digital items, do not count.
        return (int) $vat->countryId === $countryId && ! $vat->isRestrictedToDigitalItems;
    }

    /**
     * Returns the delivery options for the basket's country, like
     * IO\Services\CheckoutService::getShippingProfileList() does. That method cannot be used because
     * it leaves out the options that none of the checkout's payment methods allows.
     *
     * @param Basket $basket
     * @return array
     */
    private function getShippingOptions(Basket $basket): array
    {
        $profiles = $this->shippingPresetRepository->getLastWeightedPresetCombinations($basket, (int) $this->contactRepository->getContactClassId(), [
            'countryId' => (int) $basket->shippingCountryId,
            'webstoreId' => $this->webstoreHelper->getCurrentWebstoreConfiguration()->webstoreId,
            'skipCheckForMethodOfPaymentId' => true
        ]);
        $mopId = $this->getMopId();
        $convert = $basket->currency !== $this->currencyExchangeRepository->getDefaultCurrency();

        $options = [];
        foreach ($profiles as $profile) {
            if (! isset($profile['shippingAmount']) || in_array($mopId, $profile['excludedPaymentMethodIds'] ?? [])) {
                continue;
            }
            // Some options carry the name of their service, e.g. customer pickup.
            $names = array_unique(array_filter([trim($profile['parcelServiceName'] ?? ''), trim($profile['parcelServicePresetName'] ?? '')]));
            $amount = $basket->shippingDeleteByCoupon ? 0.0 : (float) $profile['shippingAmount'];
            $options[] = [
                'id' => (string) $profile['parcelServicePresetId'],
                'label' => implode(' ', $names) ?: 'Shipping',
                'amount' => round($convert ? $this->currencyExchangeRepository->convertFromDefaultCurrency($basket->currency, $amount) : $amount, 2)
            ];
        }
        return $options;
    }

    private function getTotalWithoutShipping(Basket $basket): float
    {
        return round((float) $basket->itemSum + (float) $basket->couponDiscount, 2);
    }

    private function getMinimumOrderValue(Basket $basket): float
    {
        $minimum = (float) $this->webstoreHelper->getCurrentWebstoreConfiguration()->minimumOrderValue;

        return $minimum > 0 && $basket->currency !== $this->currencyExchangeRepository->getDefaultCurrency()
            ? $this->currencyExchangeRepository->convertFromDefaultCurrency($basket->currency, $minimum)
            : $minimum;
    }

    /**
     * Identifies the items and discounts of a basket.
     *
     * @param Basket $basket
     * @return string
     */
    private function getBasketFingerprint(Basket $basket): string
    {
        return md5(json_encode($this->getBasketContent($basket)));
    }

    private function getBasketContent(Basket $basket): array
    {
        $content = [$basket->currency, round((float) $basket->couponDiscount, 2)];
        foreach ($basket->basketItems as $item) {
            $content[] = [(int) $item->variationId, (float) $item->quantity, round((float) $item->price, 2)];
        }

        return $content;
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

    private function getOwnSessionUuids(): array
    {
        return array_values(array_filter(explode(',', (string) $this->frontendSession->getPlugin()->getValue(self::SESSION_UUIDS))));
    }

    private function rememberSession(string $sessionUuid)
    {
        $sessionUuids = $this->getOwnSessionUuids();
        $sessionUuids[] = $sessionUuid;
        $this->frontendSession->getPlugin()->setValue(self::SESSION_UUIDS, implode(',', array_slice($sessionUuids, - self::MAX_SESSION_UUIDS)));
    }
}
