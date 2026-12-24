<?php

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\Gender;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemAttribute;
use Wallee\PluginCore\LineItem\LineItemAttributeCollection;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\PaymentMethod\State as PaymentMethodState;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Transaction\CustomersPresence;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionPersistenceInterface;
use Wallee\Helper\OrderItemSkuHelper;

require_once __DIR__ . '/WalleePluginCore.php';

/**
 * The plugin keeps the transaction ID in its session itself, so PluginCore has nothing to store.
 */
class WalleeNoTransactionPersistence implements TransactionPersistenceInterface
{
    public function persist(int $transactionId): void
    {
    }
}

/**
 * Builds the PluginCore transaction context for a plentymarkets order or basket, from the lib
 * call parameters PaymentService passes.
 */
final class WalleeTransactionContextBuilder
{
    public function __construct(private readonly WalleePluginCore $pluginCore)
    {
    }

    /**
     * The context for a placed order (createTransactionFromOrder).
     */
    public function fromOrder(): TransactionContext
    {
        $order = SdkRestApi::getParam('order');
        [$currency, $lineItems, $total] = $this->orderCart($order);

        return $this->context(
            $currency,
            self::customerId(SdkRestApi::getParam('customerId')),
            (string) $order['id'],
            $lineItems,
            $total,
        );
    }

    /**
     * What an order costs: its currency, its line items and its total.
     *
     * @return array{0: CurrencyCode, 1: LineItemCollection, 2: float}
     */
    public function orderCart(array $order): array
    {
        $orderAmount = self::foreignCurrencyAmount($order['amounts']);
        $currency = new CurrencyCode((string) $orderAmount['currency']);
        $netPrices = (bool) $orderAmount['isNet'];
        $itemAttributes = SdkRestApi::getParam('itemAttributes') ?: [];
        $itemIdsByOrderItemId = SdkRestApi::getParam('itemIdsByOrderItemId');
        if (! is_array($itemIdsByOrderItemId)) {
            $itemIdsByOrderItemId = [];
        }

        $lineItems = [];
        $uniqueIdsSeen = [];
        foreach ($order['orderItems'] as $key => $orderItem) {
            $attributes = $itemAttributes[$orderItem['id']] ?? [];

            switch ($orderItem['typeId']) {
                case 1: // variation
                case 2: // item bundle
                case 3: // bundle component
                    $uniqueId = self::uniqueId((string) $orderItem['itemVariationId'], $uniqueIdsSeen, $key);
                    $lineItems[] = $this->orderLineItem($orderItem, $uniqueId, self::productSku($orderItem, $itemIdsByOrderItemId), LineItem::TYPE_PRODUCT, $netPrices, $currency, $attributes, true);
                    break;
                case 4: // promotional coupon
                case 5: // gift card
                    $uniqueId = self::uniqueId('coupon-discount', $uniqueIdsSeen, $key);
                    $lineItems[] = $this->orderLineItem($orderItem, $uniqueId, 'coupon-discount', LineItem::TYPE_DISCOUNT, $netPrices, $currency, $attributes, false);
                    break;
                case 6: // shipping costs, always gross
                    $uniqueId = self::uniqueId('shipping', $uniqueIdsSeen, $key);
                    $lineItems[] = $this->orderLineItem($orderItem, $uniqueId, 'shipping', LineItem::TYPE_SHIPPING, false, $currency, $attributes, false);
                    break;
                case 7: // payment surcharge
                    $uniqueId = self::uniqueId('payment-fee', $uniqueIdsSeen, $key);
                    $lineItems[] = $this->orderLineItem($orderItem, $uniqueId, 'payment-fee', LineItem::TYPE_FEE, $netPrices, $currency, $attributes, false);
                    break;
                case 8: // gift wrap
                    $uniqueId = self::uniqueId('gift-wrap', $uniqueIdsSeen, $key);
                    $lineItems[] = $this->orderLineItem($orderItem, $uniqueId, 'gift-wrap', LineItem::TYPE_FEE, $netPrices, $currency, $attributes, false);
                    break;
            }
        }

        $total = (float) ($netPrices ? $orderAmount['netTotal'] : $orderAmount['grossTotal']);

        return [$currency, self::withAdjustment($lineItems, $total, $currency), $total];
    }

    /**
     * What a basket costs without delivery: the cart an Express Checkout session is created with.
     * The wallet adds the delivery option the customer chooses. Prices include tax.
     *
     * @param array $basket The currency, the coupon discount and the total without delivery.
     */
    public static function expressCart(array $basket, array $basketItems): LineItemCollection
    {
        $currency = new CurrencyCode((string) $basket['currency']);
        [$lineItems] = self::basketProducts($basketItems, $currency, false);
        if ($basket['couponDiscount'] < 0) {
            $lineItems[] = self::couponLineItem($basket['couponDiscount'], $currency);
        }

        return self::withAdjustment($lineItems, (float) $basket['totalWithoutShipping'], $currency);
    }

    /**
     * The context for a basket before the order exists (createTransactionFromBasket, PWA).
     */
    public function fromBasket(): TransactionContext
    {
        $basket = SdkRestApi::getParam('basket');
        $currency = new CurrencyCode((string) $basket['currency']);
        $netPrices = $basket['basketAmountNet'] == $basket['basketAmount'];

        [$lineItems, $maxTaxRate] = self::basketProducts(SdkRestApi::getParam('basketItems'), $currency, $netPrices);
        if ($basket['shippingAmount'] > 0) {
            $lineItem = self::lineItem('shipping', 'shipping', 'Shipping', 1, $basket['shippingAmount'], LineItem::TYPE_SHIPPING, $currency, false);
            if ($basket['shippingAmount'] - $basket['shippingAmountNet'] > 0) {
                $lineItem->addTax(new Tax('TAX', (float) $maxTaxRate));
            }
            $lineItems[] = $lineItem;
        }
        if ($basket['couponDiscount'] < 0) {
            $lineItems[] = self::couponLineItem($basket['couponDiscount'], $currency);
        }
        if ($basket['paymentAmount'] > 0) {
            $lineItems[] = self::lineItem('payment-fee', 'payment-fee', 'Payment Fee', 1, $basket['paymentAmount'], LineItem::TYPE_FEE, $currency, false);
        }

        $total = (float) $basket['basketAmount'];

        return $this->context(
            $currency,
            self::customerId($basket['customerId'] ?? null),
            (string) $basket['orderId'],
            self::withAdjustment($lineItems, $total, $currency),
            $total,
        );
    }

    /**
     * The products of a basket.
     *
     * @return array{0: list<LineItem>, 1: float|int} The line items and the highest tax rate.
     */
    private static function basketProducts(array $basketItems, CurrencyCode $currency, bool $netPrices): array
    {
        $lineItems = [];
        $uniqueIdsSeen = [];
        $maxTaxRate = 0;
        foreach ($basketItems as $key => $basketItem) {
            $uniqueId = self::uniqueId((string) $basketItem['plenty_basket_row_item_variation_id'], $uniqueIdsSeen, $key);

            $hasTax = isset($basketItem['vat']) && ! empty($basketItem['vat']);
            $unitPrice = ($netPrices && $hasTax) ? $basketItem['price'] / (1 + $basketItem['vat'] / 100) : $basketItem['price'];
            $lineItem = self::lineItem($uniqueId, (string) $basketItem['itemId'], $basketItem['name'], (int) $basketItem['quantity'], $unitPrice * $basketItem['quantity'], LineItem::TYPE_PRODUCT, $currency, true);
            if ($hasTax) {
                $lineItem->addTax(new Tax('Tax', (float) $basketItem['vat']));
                $maxTaxRate = max($maxTaxRate, $basketItem['vat']);
            }
            $lineItems[] = $lineItem;
        }
        return [$lineItems, $maxTaxRate];
    }

    private static function couponLineItem($couponDiscount, CurrencyCode $currency): LineItem
    {
        return self::lineItem('coupon-discount', 'coupon-discount', 'Coupon Discount', 1, $couponDiscount, LineItem::TYPE_DISCOUNT, $currency, false);
    }

    /**
     * Creates or updates the transaction for the context, with the failed URL carrying the
     * transaction's ID. A new transaction is created when there is no usable one yet.
     */
    public function upsert(TransactionContext $context): Transaction
    {
        $transactionService = $this->pluginCore->getTransactionService();
        $persistence = new WalleeNoTransactionPersistence();
        $failedUrl = (string) SdkRestApi::getParam('failedUrl');

        // The failed URL names the transaction, which a new one only has once it is created.
        $context->failedUrl = new Url($context->transactionId !== null
            ? $failedUrl . '/' . $context->transactionId
            : (string) SdkRestApi::getParam('checkoutUrl'));
        $transaction = $transactionService->upsert($context, $persistence);

        if ($transaction->id !== $context->transactionId) {
            $context->transactionId = $transaction->id;
            $context->failedUrl = new Url($failedUrl . '/' . $transaction->id);
            $transaction = $transactionService->upsert($context, $persistence);
        }

        return $transaction;
    }

    private function context(CurrencyCode $currency, ?string $customerId, string $merchantReference, LineItemCollection $lineItems, float $total): TransactionContext
    {
        $paymentMethod = SdkRestApi::getParam('paymentMethod');
        $transactionId = SdkRestApi::getParam('transactionId');

        $context = new TransactionContext();
        $context->spaceId = $this->pluginCore->getSpaceId();
        $context->transactionId = empty($transactionId) ? null : (int) $transactionId;
        $context->currencyCode = $currency;
        $context->customerId = $customerId;
        $context->merchantReference = $merchantReference;
        $context->successUrl = new Url((string) SdkRestApi::getParam('successUrl'));
        $context->lineItems = $lineItems;
        $context->expectedGrandTotal = $total;
        $context->autoConfirmationEnabled = false;
        $context->chargeRetryEnabled = false;
        $context->customersPresence = CustomersPresence::VIRTUAL_PRESENT;
        $context->metaData = ['plentyPaymentMethodId' => (string) (int) $paymentMethod['id']];
        $context->allowedPaymentMethodConfigurations = $this->allowedPaymentMethodConfigurations((int) $paymentMethod['paymentKey']);

        $language = $this->ietfLanguage((string) SdkRestApi::getParam('language'));
        if ($language !== null) {
            $context->language = $language;
        }

        [$context->billingAddress, $context->billingPersonalDetails, $context->billingCompanyDetails] = self::address(SdkRestApi::getParam('billingAddress'));
        [$context->shippingAddress, $context->shippingPersonalDetails, $context->shippingCompanyDetails] = self::address(SdkRestApi::getParam('shippingAddress'));

        return $context;
    }

    /**
     * The IETF code of the primary language for an ISO 639-1 code, e.g. 'de' to 'de-DE'.
     */
    private function ietfLanguage(string $iso2Code): ?string
    {
        return $this->pluginCore->getGlobalDataService()->getLanguages()->findPrimary($iso2Code)?->ietfCode;
    }

    /**
     * The customer's plentymarkets contact ID, or null for a guest: saved payment methods are
     * linked to the customer ID, so guests must not share a placeholder such as '' or '0'.
     */
    private static function customerId($value): ?string
    {
        $customerId = trim((string) $value);
        return ($customerId === '' || $customerId === '0') ? null : $customerId;
    }

    /**
     * The active configurations of a payment method, so the payment page only offers those.
     *
     * @return list<int>
     */
    private function allowedPaymentMethodConfigurations(int $paymentMethodId): array
    {
        $ids = [];
        $configurations = $this->pluginCore->getPaymentMethodService()->getPaymentMethods(
            $this->pluginCore->getSpaceId(),
            PaymentMethodState::ACTIVE->value,
            paymentMethodId: $paymentMethodId,
        );
        foreach ($configurations as $configuration) {
            $ids[] = $configuration->id;
        }
        return $ids;
    }

    private function orderLineItem(array $orderItem, string $uniqueId, string $sku, string $type, bool $netPrices, CurrencyCode $currency, array $attributes, bool $shippingRequired): LineItem
    {
        $amount = self::foreignCurrencyAmount($orderItem['amounts']);
        $unitPrice = $netPrices ? $amount['priceNet'] : $amount['priceGross'];

        $lineItem = self::lineItem($uniqueId, $sku, (string) $orderItem['orderItemName'], (int) $orderItem['quantity'], $unitPrice * $orderItem['quantity'], $type, $currency, $shippingRequired);
        if (isset($orderItem['vatRate']) && ! empty($orderItem['vatRate'])) {
            $lineItem->addTax(new Tax('Tax', (float) $orderItem['vatRate']));
        }

        $lineItemAttributes = [];
        foreach ($attributes as $attribute) {
            $label = (string) $attribute['label'];
            $value = (string) $attribute['value'];
            if ($label === '' && $value !== '') {
                $label = $value;
            }
            $label = mb_substr($label, 0, 512, 'UTF-8');
            if ($label === '' || $value === '') {
                continue;
            }
            $lineItemAttributes[] = new LineItemAttribute('property' . $attribute['key'], $label, $value);
        }
        if (! empty($lineItemAttributes)) {
            $lineItem->attributes = new LineItemAttributeCollection(...$lineItemAttributes);
        }

        return $lineItem;
    }

    /**
     * The unique ID for a line item: the given one, or with the item's position appended when an
     * earlier line item already uses it (e.g. a coupon and a gift card, or a variation ordered
     * twice with different options). The first one keeps the plain ID refunds refer to.
     *
     * @param list<string> $seen The unique IDs used so far; the given one is added.
     */
    private static function uniqueId(string $uniqueId, array &$seen, $position): string
    {
        $result = in_array($uniqueId, $seen, true) ? $uniqueId . '_duplicate_' . $position : $uniqueId;
        $seen[] = $uniqueId;
        return $result;
    }

    private static function lineItem(string $uniqueId, string $sku, string $name, int $quantity, float $amount, string $type, CurrencyCode $currency, bool $shippingRequired): LineItem
    {
        $lineItem = new LineItem();
        $lineItem->uniqueId = $uniqueId;
        $lineItem->sku = $sku;
        $lineItem->name = $name;
        $lineItem->quantity = $quantity;
        $lineItem->amountIncludingTax = $currency->round($amount);
        $lineItem->unitPriceIncludingTax = $quantity != 0 ? $lineItem->amountIncludingTax / $quantity : 0.0;
        $lineItem->type = $type;
        $lineItem->shippingRequired = $shippingRequired;
        return $lineItem;
    }

    /**
     * Adds an adjustment line item when the line items do not add up to the plentymarkets total,
     * e.g. for order level discounts that are not order items.
     *
     * PluginCore balances only small rounding differences (10 minor units by default), so the
     * plugin keeps adding its own adjustment as before.
     */
    private static function withAdjustment(array $lineItems, float $total, CurrencyCode $currency): LineItemCollection
    {
        $lineItemTotal = 0.0;
        foreach ($lineItems as $lineItem) {
            $lineItemTotal += $lineItem->amountIncludingTax;
        }

        $difference = $total - $lineItemTotal;
        if ($currency->round($lineItemTotal) > $currency->round($total)) {
            $lineItems[] = self::lineItem('adjustment', 'adjustment', 'Adjustment', 1, $difference, LineItem::TYPE_DISCOUNT, $currency, false);
        } elseif ($lineItemTotal < $total) {
            $lineItems[] = self::lineItem('adjustment', 'adjustment', 'Adjustment', 1, $difference, LineItem::TYPE_FEE, $currency, false);
        }

        return new LineItemCollection(...$lineItems);
    }

    /**
     * Maps a plentymarkets address (as PaymentService::getAddress() builds it) onto PluginCore's
     * address, personal details and company details.
     *
     * @return array{0: Address, 1: PersonalDetails, 2: CompanyDetails|null}
     */
    private static function address(array $source): array
    {
        $address = new Address();
        $address->city = self::stringOrNull($source['city'] ?? null);
        $address->country = self::stringOrNull($source['country'] ?? null);
        $address->phoneNumber = self::stringOrNull($source['phoneNumber'] ?? null);
        $address->postcode = self::stringOrNull($source['postCode'] ?? null);
        $address->street = self::stringOrNull($source['street'] ?? null);

        $gender = match (strtolower((string) ($source['gender'] ?? ''))) {
            'male' => Gender::MALE,
            'female' => Gender::FEMALE,
            default => null,
        };
        $dateOfBirth = $source['dateOfBirth'] ?? null;
        $personalDetails = new PersonalDetails(
            dateOfBirth: (is_string($dateOfBirth) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOfBirth))
                ? new \DateTimeImmutable($dateOfBirth . ' 00:00:00', new \DateTimeZone('UTC'))
                : null,
            emailAddress: self::stringOrNull(mb_substr((string) ($source['emailAddress'] ?? ''), 0, 254, 'UTF-8')),
            familyName: self::stringOrNull($source['familyName'] ?? null),
            gender: $gender,
            givenName: self::stringOrNull($source['givenName'] ?? null),
        );

        $organization = self::stringOrNull($source['organisationName'] ?? null);
        $companyDetails = $organization !== null ? new CompanyDetails(organizationName: $organization) : null;

        return [$address, $personalDetails, $companyDetails];
    }

    private static function productSku(array $orderItem, array $itemIdsByOrderItemId): string
    {
        if (isset($orderItem['id']) && ! empty($itemIdsByOrderItemId[$orderItem['id']])) {
            return (string) $itemIdsByOrderItemId[$orderItem['id']];
        }
        if (! empty($orderItem['itemId'])) {
            return (string) $orderItem['itemId'];
        }
        if (class_exists(OrderItemSkuHelper::class)) {
            $itemId = OrderItemSkuHelper::resolveItemIdFromOrderItemArray($orderItem);
            if (! empty($itemId)) {
                return (string) $itemId;
            }
        }
        if (! empty($orderItem['itemVariationId'])) {
            return (string) $orderItem['itemVariationId'];
        }
        return isset($orderItem['id']) ? (string) $orderItem['id'] : 'product';
    }

    /**
     * plentymarkets lists amounts per currency; the one in the order's currency is the one not
     * in the system currency, when there are several.
     */
    private static function foreignCurrencyAmount(array $amounts): array
    {
        foreach ($amounts as $amount) {
            if ($amount['isSystemCurrency'] == false) {
                return $amount;
            }
        }
        return $amounts[0];
    }

    private static function stringOrNull($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = (string) $value;
        return $value === '' ? null : $value;
    }
}
