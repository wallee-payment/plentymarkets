<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction;

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\Token\Token;
use Wallee\PluginCore\Transaction\Exception\TransactionException;

/**
 * Domain object representing a Transaction.
 */
class Transaction
{
    use JsonStringableTrait;

    /**
     * @var int The transaction ID.
     */
    public int $id;

    /**
     * @var string|null The language the customer sees, as an IETF BCP 47 tag (e.g. 'de-CH').
     */
    public ?string $language = null;

    /**
     * @var int The space ID.
     */
    public int $spaceId;

    /**
     * @var string|null The merchant reference.
     */
    public ?string $merchantReference = null;

    /**
     * @var array<string, string> The shop-defined key/value data stored on the transaction,
     *      with every value as the string the API returns. Empty when none was stored.
     */
    public array $metaData = [];

    /**
     * @var string|null The customer ID.
     */
    public ?string $customerId = null;

    /**
     * @var CurrencyCode|null The currency, or null when the API reported none. Use
     *      {@see requireCurrency()} where you cannot continue without it.
     */
    public ?CurrencyCode $currency = null;

    /**
     * @var State The strict state enum.
     */
    public State $state;

    /**
     * @var int The version number required for optimistic locking (Read-Modify-Write).
     */
    public ?int $version = null;

    /**
     * @var float|null The authorized amount (Validation).
     */
    public ?float $authorizedAmount = null;

    /**
     * @var float|null The amount already refunded (Validation).
     */
    public ?float $refundedAmount = null;

    /**
     * @var list<LineItem> The line items (Validation).
     */
    public array $lineItems = [];

    /**
     * @var LocalizedString|null The localized failure reason from the API.
     */
    public ?LocalizedString $failureReason = null;

    /**
     * @var LocalizedString|null The localized user-facing failure message.
     */
    public ?LocalizedString $userFailureMessage = null;

    /**
     * @var Address|null The billing address.
     */
    public ?Address $billingAddress = null;

    /**
     * @var Address|null The shipping address.
     */
    public ?Address $shippingAddress = null;

    /**
     * @var PersonalDetails|null The billing contact's personal identity data.
     * Its email address is also the transaction's customer email address.
     */
    public ?PersonalDetails $billingPersonalDetails = null;

    /**
     * @var CompanyDetails|null The billing contact's corporate identity data.
     */
    public ?CompanyDetails $billingCompanyDetails = null;

    /**
     * @var PersonalDetails|null The shipping recipient's personal identity data.
     */
    public ?PersonalDetails $shippingPersonalDetails = null;

    /**
     * @var CompanyDetails|null The shipping recipient's corporate identity data.
     */
    public ?CompanyDetails $shippingCompanyDetails = null;

    /**
     * @var \DateTimeImmutable|null The date/time when the transaction was created.
     */
    public ?\DateTimeImmutable $createdOn = null;

    /**
     * @var \DateTimeImmutable|null The date/time when the transaction was authorized.
     */
    public ?\DateTimeImmutable $authorizedOn = null;

    /**
     * @var \DateTimeImmutable|null The date/time when the transaction was completed.
     */
    public ?\DateTimeImmutable $completedOn = null;

    /**
     * @var \DateTimeImmutable|null The date/time when the transaction failed.
     */
    public ?\DateTimeImmutable $failedOn = null;

    /**
     * @var \DateTimeImmutable|null The date/time when the transaction started processing.
     */
    public ?\DateTimeImmutable $processingOn = null;

    /**
     * @var Token|null The token used for the transaction.
     */
    public ?Token $token = null;

    /**
     * @var TransactionPaymentMethod|null The immutable snapshot of the payment method and
     * connector this transaction was processed with, as they were at processing time — not
     * the merchant's current payment method configuration. Null when the API reported no
     * payment connector configuration, e.g. before a payment method has been selected.
     */
    public ?TransactionPaymentMethod $paymentMethod = null;

    /**
     * @var TransactionEnvironment|null The immutable snapshot of the environment this
     * transaction was processed in (space view and language), as it was at processing
     * time — not the shop's current settings.
     */
    public ?TransactionEnvironment $environment = null;

    /**
     * Returns the currency, for code that cannot continue without it.
     *
     * @throws TransactionException If the API reported no currency.
     */
    public function requireCurrency(): CurrencyCode
    {
        return $this->currency ?? throw new TransactionException(
            "Transaction {$this->id} reports no currency.",
            new LocalizedString("The transaction has no currency."),
        );
    }
}
