<?php
use WhitelabelMachineName\PluginCore\Customer\CompanyDetails;
use WhitelabelMachineName\PluginCore\Customer\Gender;
use WhitelabelMachineName\PluginCore\Customer\PersonalDetails;
use WhitelabelMachineName\PluginCore\Address\Address;
use WhitelabelMachineName\PluginCore\LineItem\LineItem;
use WhitelabelMachineName\PluginCore\LineItem\LineItemAttribute;
use WhitelabelMachineName\PluginCore\LineItem\LineItemAttributeCollection;
use WhitelabelMachineName\PluginCore\LineItem\LineItemCollection;
use WhitelabelMachineName\PluginCore\Tax\Tax;
use WhitelabelMachineName\PluginCore\Transaction\CustomersPresence;
use WhitelabelMachineName\PluginCore\Transaction\TransactionContext;
use WhitelabelMachineName\PluginCore\SharedKernel\Url;
use Wallee\Helper\OrderItemSkuHelper;

require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

// IETF BCP 47 mapping for this plugin's four supported shop languages — hardcoded
// rather than round-tripping through the SDK's LanguageService.
const WHITE_LABEL_MACHINE_NAME_IETF_LANGUAGE_MAP = [
    'de' => 'de-DE',
    'en' => 'en-US',
    'fr' => 'fr-FR',
    'it' => 'it-IT',
];

function walleeCheckForDuplicatePrefix($id, array $seenIds, $key)
{
    if (! in_array($id, $seenIds)) {
        return '';
    }
    return '_duplicate_' . $key;
}

function walleeParseDateOfBirth($value): ?\DateTimeImmutable
{
    if (empty($value)) {
        return null;
    }
    try {
        return new \DateTimeImmutable($value);
    } catch (\Exception $e) {
        return null;
    }
}

function walleeMapGender($value): ?Gender
{
    if (empty($value)) {
        return null;
    }
    return match (strtolower($value)) {
        'male' => Gender::MALE,
        'female' => Gender::FEMALE,
        default => null,
    };
}

function walleeBuildAddress(array $source): Address
{
    $address = new Address();
    $address->city = $source['city'] ?? null;
    $address->country = $source['country'] ?? null;
    $address->phoneNumber = $source['phoneNumber'] ?? null;
    $address->postcode = $source['postCode'] ?? null;
    $address->street = $source['street'] ?? null;
    return $address;
}

function walleeBuildPersonalDetails(array $source): PersonalDetails
{
    return new PersonalDetails(
        dateOfBirth: walleeParseDateOfBirth($source['dateOfBirth'] ?? null),
        emailAddress: $source['emailAddress'] ?? null,
        familyName: $source['familyName'] ?? null,
        gender: walleeMapGender($source['gender'] ?? null),
        givenName: $source['givenName'] ?? null,
    );
}

function walleeBuildCompanyDetails(array $source): ?CompanyDetails
{
    if (empty($source['organisationName'])) {
        return null;
    }
    return new CompanyDetails(organizationName: $source['organisationName']);
}

/**
 * Resolves allowedPaymentMethodConfigurations by fetching every ACTIVE payment method
 * configuration and matching each one's underlying gateway payment-method TYPE
 * (PaymentMethod->paymentMethodId — e.g. "Credit Card", "TWINT"; several configurations
 * can share one) against $paymentMethodId — Plenty's own locally-assigned numeric id for
 * this payment method (plugin.json's {{id}}, deliberately chosen to equal the gateway's
 * own type id for it; see CreatePaymentMethods.php.mustache). This is NOT the
 * configuration's own id — matching against ->id directly (an earlier, incorrect version
 * of this function) always failed to match, silently producing an empty "no restriction"
 * list and showing every payment method on the hosted page instead of just the chosen one.
 */
function walleeResolveAllowedPaymentMethodConfigurations($gatewayBasePath, $apiUserId, $apiUserKey, $spaceId, int $paymentMethodId): array
{
    $paymentMethodService = WalleePluginCoreBootstrap::createPaymentMethodService($gatewayBasePath, $apiUserId, $apiUserKey, $spaceId);
    $activeConfigurations = $paymentMethodService->getPaymentMethods($spaceId, 'ACTIVE');

    $allowed = [];
    foreach ($activeConfigurations as $configuration) {
        if ($configuration->paymentMethodId === $paymentMethodId) {
            $allowed[] = $configuration->id;
        }
    }
    return $allowed;
}

function walleeGetItemAmount($orderItem)
{
    foreach ($orderItem['amounts'] as $amount) {
        if ($amount['isSystemCurrency'] == false) {
            return $amount;
        }
    }
    return $orderItem['amounts'][0];
}

function walleeGetOrderAmount($order)
{
    foreach ($order['amounts'] as $amount) {
        if ($amount['isSystemCurrency'] == false) {
            return $amount;
        }
    }
    return $order['amounts'][0];
}

function walleeResolveProductSku($orderItem, array $itemIdsByOrderItemId)
{
    if (isset($orderItem['id']) && ! empty($itemIdsByOrderItemId[$orderItem['id']] ?? null)) {
        return $itemIdsByOrderItemId[$orderItem['id']];
    }
    if (! empty($orderItem['itemId'] ?? null)) {
        return $orderItem['itemId'];
    }
    $itemIdFromSku = null;
    if (class_exists(OrderItemSkuHelper::class)) {
        $itemIdFromSku = OrderItemSkuHelper::resolveItemIdFromOrderItemArray($orderItem);
    }
    if (! empty($itemIdFromSku)) {
        return $itemIdFromSku;
    }
    if (! empty($orderItem['itemVariationId'] ?? null)) {
        return $orderItem['itemVariationId'];
    }
    return $orderItem['id'] ?? 'product';
}

function walleeBuildLineItem($orderItem, string $uniqueId, string $sku, string $type, bool $netPrices, array $itemAttributes, string $prefixIfDuplicated): LineItem
{
    $itemAmount = walleeGetItemAmount($orderItem);

    $lineItem = new LineItem();
    $lineItem->uniqueId = $uniqueId . $prefixIfDuplicated;
    $lineItem->sku = $sku;
    $lineItem->name = $orderItem['orderItemName'];
    $lineItem->quantity = (float) $orderItem['quantity'];
    $lineItem->shippingRequired = true;
    $lineItem->type = $type;

    $lineItem->amountIncludingTax = $netPrices
        ? round($itemAmount['priceNet'] * $orderItem['quantity'], 2)
        : round($itemAmount['priceGross'] * $orderItem['quantity'], 2);
    $lineItem->unitPriceIncludingTax = $lineItem->quantity > 0 ? round($lineItem->amountIncludingTax / $lineItem->quantity, 2) : $lineItem->amountIncludingTax;

    $vatRate = $orderItem['vatRate'] ?? null;
    if (! empty($vatRate)) {
        $lineItem->addTax(new Tax('Tax', (float) $vatRate));
    }

    $attributes = [];
    foreach ($itemAttributes as $itemAttribute) {
        $label = $itemAttribute['label'];
        $value = $itemAttribute['value'];
        if (empty($label) && ! empty($value)) {
            $label = $value;
        }
        if (empty($label) || empty($value)) {
            continue;
        }
        $attributes[] = new LineItemAttribute('property_' . $itemAttribute['key'], $label, $value);
    }
    if (! empty($attributes)) {
        $lineItem->attributes = new LineItemAttributeCollection(...$attributes);
    }

    return $lineItem;
}

function walleeCollectTransactionContext($gatewayBasePath, $apiUserId, $apiUserKey, ?int $transactionId, string $failedUrl, array $allowedPaymentMethodConfigurations): TransactionContext
{
    $spaceId = (int) SdkRestApi::getParam('spaceId');
    $order = SdkRestApi::getParam('order');
    $orderAmount = walleeGetOrderAmount($order);

    $context = new TransactionContext();
    $context->spaceId = $spaceId;
    $context->transactionId = $transactionId;
    $context->currencyCode = $orderAmount['currency'];
    $context->customerId = (string) SdkRestApi::getParam('customerId'); // FIXME: only set customer id if customer has account.
    $context->merchantReference = (string) $order['id'];
    $context->successUrl = new Url(SdkRestApi::getParam('successUrl'));
    $context->failedUrl = new Url($failedUrl);
    $context->language = WHITE_LABEL_MACHINE_NAME_IETF_LANGUAGE_MAP[SdkRestApi::getParam('language')] ?? 'en-US';

    $netPrices = (bool) $orderAmount['isNet'];
    $itemAttributes = SdkRestApi::getParam('itemAttributes');
    $itemIdsByOrderItemId = SdkRestApi::getParam('itemIdsByOrderItemId');
    if (! is_array($itemIdsByOrderItemId)) {
        $itemIdsByOrderItemId = [];
    }

    $lineItems = [];
    $seenVariationIds = [];

    foreach ($order['orderItems'] as $key => $orderItem) {
        $prefixIfDuplicated = walleeCheckForDuplicatePrefix($orderItem['itemVariationId'], $seenVariationIds, $key);
        $seenVariationIds[] = $orderItem['itemVariationId'];

        $attributes = $itemAttributes[$orderItem['id']] ?? [];

        if (in_array($orderItem['typeId'], [1, 2, 3], true)) {
            // VARIATION / ITEM_BUNDLE / BUNDLE_COMPONENT
            $sku = walleeResolveProductSku($orderItem, $itemIdsByOrderItemId);
            $lineItems[] = walleeBuildLineItem($orderItem, $orderItem['itemVariationId'], $sku, LineItem::TYPE_PRODUCT, $netPrices, $attributes, $prefixIfDuplicated);
        } elseif (in_array($orderItem['typeId'], [4, 5], true)) {
            // PROMOTIONAL_COUPON / GIFT_CARD
            $lineItems[] = walleeBuildLineItem($orderItem, 'coupon-discount', 'coupon-discount', LineItem::TYPE_DISCOUNT, $netPrices, $attributes, $prefixIfDuplicated);
        } elseif ($orderItem['typeId'] == 6) {
            // SHIPPING_COSTS — always priced gross, matching the legacy behavior.
            $lineItems[] = walleeBuildLineItem($orderItem, 'shipping', 'shipping', LineItem::TYPE_SHIPPING, false, $attributes, $prefixIfDuplicated);
        } elseif ($orderItem['typeId'] == 7) {
            // PAYMENT_SURCHARGE
            $lineItems[] = walleeBuildLineItem($orderItem, 'payment-fee', 'payment-fee', LineItem::TYPE_FEE, $netPrices, $attributes, $prefixIfDuplicated);
        } elseif ($orderItem['typeId'] == 8) {
            // GIFT_WRAP
            $lineItems[] = walleeBuildLineItem($orderItem, 'gift-wrap', 'gift-wrap', LineItem::TYPE_FEE, $netPrices, $attributes, $prefixIfDuplicated);
        }
    }

    $context->lineItems = new LineItemCollection(...$lineItems);
    // No manual "adjustment" line item — LineItemConsistencyService reconciles
    // expectedGrandTotal against the line item sum automatically.
    $context->expectedGrandTotal = round($netPrices ? $orderAmount['netTotal'] : $orderAmount['grossTotal'], 2);

    $orderBillingAddress = SdkRestApi::getParam('billingAddress');
    $context->billingAddress = walleeBuildAddress($orderBillingAddress);
    $context->billingPersonalDetails = walleeBuildPersonalDetails($orderBillingAddress);
    $context->billingCompanyDetails = walleeBuildCompanyDetails($orderBillingAddress);

    $orderShippingAddress = SdkRestApi::getParam('shippingAddress');
    $context->shippingAddress = walleeBuildAddress($orderShippingAddress);
    $context->shippingPersonalDetails = walleeBuildPersonalDetails($orderShippingAddress);
    $context->shippingCompanyDetails = walleeBuildCompanyDetails($orderShippingAddress);

    $paymentMethod = SdkRestApi::getParam('paymentMethod');
    $context->metaData = ['plentyPaymentMethodId' => (string) (int) $paymentMethod['id']];
    $context->allowedPaymentMethodConfigurations = $allowedPaymentMethodConfigurations;

    $context->autoConfirmationEnabled = false;
    $context->chargeRetryEnabled = false;
    $context->customersPresence = CustomersPresence::VIRTUAL_PRESENT;

    return $context;
}

$gatewayBasePath = SdkRestApi::getParam('gatewayBasePath');
$apiUserId = SdkRestApi::getParam('apiUserId');
$apiUserKey = SdkRestApi::getParam('apiUserKey');

$transactionService = WalleePluginCoreBootstrap::createTransactionService($gatewayBasePath, $apiUserId, $apiUserKey, SdkRestApi::getParam('spaceId'));
$persistence = WalleePluginCoreBootstrap::createTransactionPersistence();

$knownTransactionId = SdkRestApi::getParam('transactionId');
$knownTransactionId = ! empty($knownTransactionId) ? (int) $knownTransactionId : null;

$spaceId = (int) SdkRestApi::getParam('spaceId');
$paymentMethodId = (int) SdkRestApi::getParam('paymentMethod')['paymentKey'];
$allowedPaymentMethodConfigurations = walleeResolveAllowedPaymentMethodConfigurations($gatewayBasePath, $apiUserId, $apiUserKey, $spaceId, $paymentMethodId);

$failedUrlBase = SdkRestApi::getParam('failedUrl');
$failedUrl = $knownTransactionId !== null ? $failedUrlBase . '/' . $knownTransactionId : $failedUrlBase;

$context = walleeCollectTransactionContext($gatewayBasePath, $apiUserId, $apiUserKey, $knownTransactionId, $failedUrl, $allowedPaymentMethodConfigurations);
$result = $transactionService->upsert($context, $persistence);

if ($knownTransactionId === null) {
    // The transaction was just created, so failedUrl above couldn't carry its ID yet —
    // send the final data again now that the ID is known (mirrors the legacy two-pass
    // create-then-update behavior).
    $context = walleeCollectTransactionContext($gatewayBasePath, $apiUserId, $apiUserKey, $result->id, $failedUrlBase . '/' . $result->id, $allowedPaymentMethodConfigurations);
    $result = $transactionService->upsert($context, $persistence);
}

// confirmTransaction() only transitions PENDING -> CONFIRMED; it does not resend data,
// so the upsert() above (not this call) is what carries the final order data to the gateway.
$confirmed = $transactionService->confirmTransaction($result->spaceId, $result->id);

return WalleePluginCoreBootstrap::transactionToArray($confirmed);
