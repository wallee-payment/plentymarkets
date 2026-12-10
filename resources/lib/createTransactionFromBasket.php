<?php
use WhitelabelMachineName\PluginCore\Customer\CompanyDetails;
use WhitelabelMachineName\PluginCore\Customer\Gender;
use WhitelabelMachineName\PluginCore\Customer\PersonalDetails;
use WhitelabelMachineName\PluginCore\Address\Address;
use WhitelabelMachineName\PluginCore\LineItem\LineItem;
use WhitelabelMachineName\PluginCore\LineItem\LineItemCollection;
use WhitelabelMachineName\PluginCore\Tax\Tax;
use WhitelabelMachineName\PluginCore\Transaction\CustomersPresence;
use WhitelabelMachineName\PluginCore\Transaction\TransactionContext;
use WhitelabelMachineName\PluginCore\SharedKernel\Url;

require_once __DIR__ . '/WalleePluginCoreBootstrap.php';

// IETF BCP 47 mapping for this plugin's four supported shop languages — hardcoded
// rather than round-tripping through the SDK's LanguageService (see the migration
// plan: no need for that lookup, the mapping is static).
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

/**
 * Builds the TransactionContext for this request. $failedUrl is passed in explicitly
 * rather than always read fresh from SdkRestApi, so the caller can supply the
 * ID-suffixed URL once the transaction's real ID is known (see below).
 * $allowedPaymentMethodConfigurations is likewise resolved once by the caller and passed
 * in, rather than being re-resolved on every call — this function runs twice per request
 * for a fresh transaction, and the resolution is a gateway round-trip that doesn't change
 * between those two calls.
 */
function walleeCollectTransactionContext($gatewayBasePath, $apiUserId, $apiUserKey, ?int $transactionId, string $failedUrl, array $allowedPaymentMethodConfigurations): TransactionContext
{
    $spaceId = (int) SdkRestApi::getParam('spaceId');
    $basket = SdkRestApi::getParam('basket');

    $context = new TransactionContext();
    $context->spaceId = $spaceId;
    $context->transactionId = $transactionId;
    $context->currencyCode = $basket['currency'];
    $context->customerId = (string) $basket['customerId']; // FIXME: only set customer id if customer has account.
    $context->merchantReference = (string) $basket['orderId'];
    $context->successUrl = new Url(SdkRestApi::getParam('successUrl'));
    $context->failedUrl = new Url($failedUrl);
    $context->language = WHITE_LABEL_MACHINE_NAME_IETF_LANGUAGE_MAP[SdkRestApi::getParam('language')] ?? 'en-US';

    $basketNetPrices = $basket['basketAmountNet'] == $basket['basketAmount'];
    $lineItems = [];
    $seenVariationIds = [];
    $maxTaxRate = 0;

    foreach (SdkRestApi::getParam('basketItems') as $key => $basketItem) {
        $prefixIfDuplicated = walleeCheckForDuplicatePrefix($basketItem['plenty_basket_row_item_variation_id'], $seenVariationIds, $key);
        $seenVariationIds[] = $basketItem['plenty_basket_row_item_variation_id'];

        $lineItem = new LineItem();
        $lineItem->uniqueId = $basketItem['plenty_basket_row_item_variation_id'] . $prefixIfDuplicated;
        $lineItem->sku = (string) $basketItem['itemId'];
        $lineItem->name = $basketItem['name'];
        $lineItem->quantity = (float) $basketItem['quantity'];
        $lineItem->shippingRequired = true;
        $lineItem->type = LineItem::TYPE_PRODUCT;

        $vat = $basketItem['vat'] ?? null;
        if ($basketNetPrices && ! empty($vat)) {
            $lineItem->amountIncludingTax = round(($basketItem['price'] / (1 + $vat / 100)) * $basketItem['quantity'], 2);
        } else {
            $lineItem->amountIncludingTax = round($basketItem['price'] * $basketItem['quantity'], 2);
        }
        if (! empty($vat)) {
            $lineItem->addTax(new Tax('Tax', (float) $vat));
            if ($vat > $maxTaxRate) {
                $maxTaxRate = $vat;
            }
        }
        $lineItem->unitPriceIncludingTax = $lineItem->quantity > 0 ? round($lineItem->amountIncludingTax / $lineItem->quantity, 2) : $lineItem->amountIncludingTax;

        $lineItems[] = $lineItem;
    }

    if ($basket['shippingAmount'] > 0) {
        $lineItem = new LineItem();
        $lineItem->uniqueId = 'shipping';
        $lineItem->sku = 'shipping';
        $lineItem->name = 'Shipping';
        $lineItem->quantity = 1;
        $lineItem->amountIncludingTax = round($basket['shippingAmount'], 2);
        $lineItem->unitPriceIncludingTax = $lineItem->amountIncludingTax;
        $lineItem->type = LineItem::TYPE_SHIPPING;
        $taxAmount = $basket['shippingAmount'] - $basket['shippingAmountNet'];
        if ($taxAmount > 0) {
            $lineItem->addTax(new Tax('TAX', (float) $maxTaxRate));
        }
        $lineItems[] = $lineItem;
    }

    if ($basket['couponDiscount'] < 0) {
        $lineItem = new LineItem();
        $lineItem->uniqueId = 'coupon-discount';
        $lineItem->sku = 'coupon-discount';
        $lineItem->name = 'Coupon Discount';
        $lineItem->quantity = 1;
        $lineItem->amountIncludingTax = round($basket['couponDiscount'], 2);
        $lineItem->unitPriceIncludingTax = $lineItem->amountIncludingTax;
        $lineItem->type = LineItem::TYPE_DISCOUNT;
        $lineItems[] = $lineItem;
    }

    if ($basket['paymentAmount'] > 0) {
        $lineItem = new LineItem();
        $lineItem->uniqueId = 'payment-fee';
        $lineItem->sku = 'payment-fee';
        $lineItem->name = 'Payment Fee';
        $lineItem->quantity = 1;
        $lineItem->amountIncludingTax = round($basket['paymentAmount'], 2);
        $lineItem->unitPriceIncludingTax = $lineItem->amountIncludingTax;
        $lineItem->type = LineItem::TYPE_FEE;
        $lineItems[] = $lineItem;
    }

    $context->lineItems = new LineItemCollection(...$lineItems);
    // No manual "adjustment" line item here — LineItemConsistencyService (inside
    // TransactionService::upsert()/createTransaction()) reconciles expectedGrandTotal
    // against the line item sum automatically.
    $context->expectedGrandTotal = round($basket['basketAmount'], 2);

    $basketBillingAddress = SdkRestApi::getParam('billingAddress');
    $context->billingAddress = walleeBuildAddress($basketBillingAddress);
    $context->billingPersonalDetails = walleeBuildPersonalDetails($basketBillingAddress);
    $context->billingCompanyDetails = walleeBuildCompanyDetails($basketBillingAddress);

    $basketShippingAddress = SdkRestApi::getParam('shippingAddress');
    $context->shippingAddress = walleeBuildAddress($basketShippingAddress);
    $context->shippingPersonalDetails = walleeBuildPersonalDetails($basketShippingAddress);
    $context->shippingCompanyDetails = walleeBuildCompanyDetails($basketShippingAddress);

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

// When the transaction ID isn't known yet (first call of this checkout session), the
// failedUrl can't carry it; it is corrected on the write below once the ID is known.
$failedUrlBase = SdkRestApi::getParam('failedUrl');
$failedUrl = $knownTransactionId !== null ? $failedUrlBase . '/' . $knownTransactionId : $failedUrlBase;

$context = walleeCollectTransactionContext($gatewayBasePath, $apiUserId, $apiUserKey, $knownTransactionId, $failedUrl, $allowedPaymentMethodConfigurations);
$result = $transactionService->upsert($context, $persistence);

if ($knownTransactionId === null) {
    // The transaction was just created, so its ID couldn't be in failedUrl above — write
    // it again now that the ID is known, exactly matching the legacy two-pass behavior.
    $context = walleeCollectTransactionContext($gatewayBasePath, $apiUserId, $apiUserKey, $result->id, $failedUrlBase . '/' . $result->id, $allowedPaymentMethodConfigurations);
    $result = $transactionService->upsert($context, $persistence);
}

return WalleePluginCoreBootstrap::transactionToArray($result);
