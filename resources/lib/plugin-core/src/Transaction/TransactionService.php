<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\LineItem\Exception\LineItemConsistencyException;
use Wallee\PluginCore\LineItem\Exception\MissingUniqueIdException;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethod;
use Wallee\PluginCore\PaymentMethod\PaymentMethodCollection;
use Wallee\PluginCore\PaymentMethod\PaymentMethodSorting;
use Wallee\PluginCore\SharedKernel\RetryableOperation;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\Exception\TransactionNotConfirmableException;
use Wallee\PluginCore\Transaction\Exception\TransactionTotalNegativeException;
use Wallee\PluginCore\Transaction\LineItemVersion\TransactionLineItemVersion;

/**
 * Manages the lifecycle of payment transactions.
 *
 * This service orchestrates transaction creation, updates, and state retrieval.
 * It ensures that line items remain consistent with the expected totals and handles
 * the idempotent "upsert" logic required for seamless session management in shop integrations.
 */
#[LogContext(domain: 'transaction', subdomain: 'checkout')]
class TransactionService implements RequestHeaderAwareInterface
{
    use RequestHeaderAwareTrait;
    use DomainLoggerTrait;

    /**
     * Number of times a confirmation is attempted while it keeps failing with a retryable error.
     */
    private const CONFIRM_ATTEMPTS = 3;

    /**
     * Number of times an update is attempted while it keeps conflicting with another request.
     */
    private const UPDATE_ATTEMPTS = 5;

    /**
     * Base pause between retry attempts, in milliseconds.
     */
    private const RETRY_DELAY_MS = 400;

    /**
     * @param TransactionGatewayInterface $gateway Interface to the SDK or persistence layer.
     * @param LineItemConsistencyService $consistencyService Ensures totals and taxes match line item sums.
     * @param LoggerInterface $logger The system logger.
     */
    public function __construct(
        private TransactionGatewayInterface $gateway,
        private readonly LineItemConsistencyService $consistencyService,
        private readonly Settings $settings,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Confirms a PENDING transaction.
     *
     * This only confirms; it does not change the transaction's data. A shop that has to send its
     * final order data first runs {@see upsert()} right before, and checks that the returned
     * transaction has the ID it holds: a different ID means the transaction could not be updated
     * and a new one was created, which must not be confirmed in its place.
     *
     * A transaction that is already CONFIRMED is returned as it is, which makes repeating the call
     * safe. This includes the case where a confirmation went through but its response was lost.
     * The transaction is read again before every attempt, and a retryable failure, such as a lost
     * connection, is retried a few times.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction The confirmed transaction, read again after the confirmation.
     * @throws TransactionNotConfirmableException If the transaction is neither PENDING nor CONFIRMED.
     * @throws TransactionException If the confirmation fails, with the last failure once the attempts run out.
     */
    public function confirmTransaction(int $spaceId, int $transactionId): Transaction
    {
        return $this->retrying(self::CONFIRM_ATTEMPTS)->run(
            function () use ($spaceId, $transactionId): Transaction {
                $transaction = $this->gateway->get($spaceId, $transactionId);

                if ($transaction->state === State::CONFIRMED) {
                    return $transaction;
                }

                if ($transaction->state !== State::PENDING) {
                    throw new TransactionNotConfirmableException(
                        $transaction->state,
                        "Transaction {$transactionId} in space {$spaceId} is {$transaction->state->value} and cannot be confirmed.",
                        new LocalizedString("Transaction could not be confirmed."),
                    );
                }

                $this->gateway->confirm($spaceId, $transactionId);

                return $this->gateway->get($spaceId, $transactionId);
            },
            null,
            function (\Throwable $e, int $attempt) use ($spaceId, $transactionId): void {
                $this->logger->debug("Transaction confirmation failed with a retryable error.", [
                    'transactionId' => $transactionId,
                    'spaceId' => $spaceId,
                    'attempt' => $attempt,
                    'reason' => $e->getMessage(),
                ]);
            },
        );
    }

    /**
     * Synchronizes a local transaction context with the remote gateway.
     *
     * This method ensures that all line items are sanitized (e.g. handling negative totals)
     * and satisfy the gateway's consistency requirements before transmission.
     *
     * @param TransactionContext $context The transaction settings and line items.
     * @return Transaction The persisted transaction object.
     * @throws TransactionException If the gateway rejects the creation.
     */
    public function createTransaction(TransactionContext $context): Transaction
    {
        return $this->create($context, prepare: true);
    }

    /**
     * Creates a new transaction, preparing the context first unless the caller already did.
     *
     * @throws TransactionException If preparation or creation fails.
     */
    private function create(TransactionContext $context, bool $prepare): Transaction
    {
        try {
            $this->logger->debug("Creating new transaction.", [
                'merchantReference' => $context->merchantReference,
                'spaceId' => $context->spaceId,
            ]);

            if ($prepare) {
                $this->prepareContext($context);
            }

            $result = $this->gateway->create($context);

            $this->logger->debug("Transaction created.", [
                'transactionId' => $result->id,
                'state' => $result->state->value,
                'spaceId' => $context->spaceId,
            ]);
            return $result;
        } catch (\Throwable $e) {
            $this->logger->error("Transaction creation failed.", [
                'spaceId' => $context->spaceId,
                'exception' => $e,
            ]);
            if ($e instanceof TransactionException) {
                throw $e;
            }
            throw new TransactionException(
                "Unable to create transaction in space {$context->spaceId}: " . $e->getMessage(),
                new LocalizedString("Unable to create transaction."),
                $e,
            );
        }
    }

    /**
     * Retrieves and optionally sorts payment methods available for a transaction.
     *
     * Sorting is performed locally to ensure a consistent user experience regardless
     * of the order returned by the remote API.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The unique transaction identifier.
     * @param PaymentMethodSorting $sortBy Logic used to order the results.
     * @return PaymentMethodCollection List of available methods.
     */
    public function getAvailablePaymentMethods(int $spaceId, int $transactionId, PaymentMethodSorting $sortBy = PaymentMethodSorting::DEFAULT): PaymentMethodCollection
    {
        $this->logger->debug("Fetching available payment methods.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        $methods = $this->gateway->getAvailablePaymentMethods($spaceId, $transactionId)->all();

        if ($sortBy === PaymentMethodSorting::NAME) {
            $this->logger->debug("Sorting payment methods by name.");
            usort(
                $methods,
                function (PaymentMethod $a, PaymentMethod $b) {
                    // Primary: merchant-configured display order
                    $orderComparison = $a->sortOrder <=> $b->sortOrder;
                    if ($orderComparison !== 0) {
                        return $orderComparison;
                    }

                    // Secondary tie-breaker: alphabetical by default title
                    return strcasecmp($a->title->getDefault(), $b->title->getDefault(), );
                },
            );
        }

        $this->logger->debug("Found payment methods.", [
            'count' => count($methods),
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        return new PaymentMethodCollection(...$methods);
    }

    /**
     * Gets the user-facing failure message for a transaction.
     *
     * Returns the transaction's userFailureMessage when present, otherwise the provided default.
     * Any error during retrieval is logged and the default message is returned, so this method
     * is safe to call from frontend controllers without additional try/catch handling.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @param string $shopLocale The shop's locale (e.g. 'de-DE' or 'en_US') for resolving the localized message.
     * @param string $defaultMessage Returned when the transaction has no failure message or fetching fails.
     * @return string
     */
    public function getFailureMessage(
        int $spaceId,
        int $transactionId,
        string $shopLocale,
        string $defaultMessage,
    ): string {
        try {
            $transaction = $this->getTransaction(
                $spaceId,
                $transactionId,
            );
            if ($transaction->userFailureMessage !== null) {
                return $transaction->userFailureMessage->localize(
                    $shopLocale,
                ) ?? $defaultMessage;
            }
        } catch (\Throwable $e) {
            $this->logger->debug(
                "Failed to retrieve failure message for Transaction.",
                [
                    'transactionId' => $transactionId,
                    'spaceId' => $spaceId,
                    'reason' => $e->getMessage(),
                ],
            );
        }
        return $defaultMessage;
    }

    /**
     * Retrieves the URL where the customer should be redirected to complete payment.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The unique transaction identifier.
     * @return PaymentUrl The payment URL value object.
     */
    public function getPaymentUrl(int $spaceId, int $transactionId): PaymentUrl
    {
        $this->logger->debug("Fetching payment URL.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);
        return $this->gateway->getPaymentUrl($spaceId, $transactionId);
    }

    /**
     * Retrieves the latest state of a transaction from the gateway.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The unique transaction identifier.
     * @return Transaction The domain object representing the transaction.
     */
    public function getTransaction(int $spaceId, int $transactionId): Transaction
    {
        $this->logger->debug("Fetching transaction.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);
        return $this->gateway->get($spaceId, $transactionId);
    }

    /**
     * Looks up a transaction that may not exist.
     *
     * Use this instead of getTransaction() when a missing transaction is an expected
     * outcome (an ID taken from a session, a URL or a stale order) rather than an error.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The unique transaction identifier.
     * @return Transaction|null The transaction, or null when it does not exist.
     * @throws TransactionException If the transaction cannot be read for any other reason.
     */
    public function findTransaction(int $spaceId, int $transactionId): ?Transaction
    {
        $this->logger->debug("Finding transaction.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);
        return $this->gateway->find($spaceId, $transactionId);
    }

    /**
     * Searches for transactions matching the provided criteria.
     *
     * @param int $spaceId The identity space.
     * @param TransactionSearchCriteria $criteria Filters and pagination settings.
     * @return TransactionCollection List of matching transactions.
     */
    public function searchTransactions(int $spaceId, TransactionSearchCriteria $criteria): TransactionCollection
    {
        return $this->gateway->search($spaceId, $criteria);
    }

    /**
     * Idempotently creates or updates a transaction session.
     *
     * This method attempts to update an existing session if valid (PENDING state).
     * An update that conflicts with another request is retried with the transaction's
     * fresh version. If the conflict persists, the existing transaction is kept unchanged.
     *
     * Only if the transaction is no longer PENDING, cannot be found, or the update
     * fails for any other reason does it fall back to creating a fresh one.
     *
     * Creates and updates prepare the context the same way: a negative total is capped
     * at zero and a rounding difference is balanced with an adjustment line item. A
     * context that fails this (a difference above the threshold) throws and is never
     * sent, neither as an update nor as a fallback creation.
     *
     * @param TransactionContext $context The desired transaction state.
     * @param TransactionPersistenceInterface $persistenceStrategy Logic for saving the resulting ID.
     * @return Transaction The resulting active transaction.
     * @throws TransactionException If the context cannot be prepared, or both update and fallback creation fail.
     */
    public function upsert(TransactionContext $context, TransactionPersistenceInterface $persistenceStrategy): Transaction
    {
        $result = null;

        if ($context->transactionId === null) {
            $result = $this->createTransaction($context);
        } else {
            // Prepared once, before any update attempt: retries and the fallback below send
            // the same prepared context. A context that cannot be prepared is the caller's
            // error, so it is reported as such instead of falling back to a new transaction.
            try {
                $this->prepareContext($context);
            } catch (\Throwable $e) {
                $this->logger->error("Transaction update rejected: invalid transaction context.", [
                    'transactionId' => $context->transactionId,
                    'spaceId' => $context->spaceId,
                    'exception' => $e,
                ]);
                if ($e instanceof TransactionException) {
                    throw $e;
                }
                throw new TransactionException(
                    "Unable to update transaction {$context->transactionId} in space {$context->spaceId}: " . $e->getMessage(),
                    new LocalizedString("Unable to update transaction."),
                    $e,
                );
            }

            try {
                $result = $this->updatePendingTransaction($context);
            } catch (\Throwable $e) {
                // Fallback Recovery
                // The transaction is no longer usable (not PENDING, not found, or the update
                // failed for a reason other than a conflict), so we start a new session.
                $this->logger->notice("Update failed; falling back to CREATE.", [
                    'transactionId' => $context->transactionId,
                    'spaceId' => $context->spaceId,
                    // Expected, self-healing path: the fallback below recovers from it,
                    // so the reason is enough and a raw Throwable would misrepresent it.
                    'reason' => $e->getMessage(),
                ]);
                $context->transactionId = null;
                $result = $this->create($context, prepare: false);
            }
        }

        // Persistence Management
        // If a new ID was generated during this process, we must inform the persistence layer.
        if ($result->id !== $context->transactionId) {
            try {
                $persistenceStrategy->persist($result->id);
                $this->logger->debug("Persisted new transaction via strategy.", [
                    'transactionId' => $result->id,
                ]);
            } catch (\Throwable $e) {
                // Persistence failure is critical as it breaks session continuity.
                $this->logger->critical("Transaction created but persistence strategy failed.", [
                    'transactionId' => $result->id,
                    'exception' => $e,
                ]);
                throw new TransactionException(
                    "System Error: Could not save transaction session for transaction {$result->id}: " . $e->getMessage(),
                    new LocalizedString("System Error: Could not save transaction session."),
                    $e,
                );
            }
        }

        return $result;
    }

    /**
     * Replaces the line items of an authorized transaction, for an order that was changed
     * before its capture.
     *
     * Pass the complete new list, not only the differences. The transaction's amount becomes
     * the new total, and a full capture afterwards takes that amount. As at checkout, a small
     * rounding difference between the line items and the total is corrected with an
     * adjustment line.
     *
     * The change may still be in progress when this returns, so check the result's state:
     * the new line items apply once it is SUCCESSFUL, and no capture is accepted before.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @param LineItemCollection $lineItems The complete new list of line items.
     * @param float $expectedGrandTotal The order's new total, including tax.
     * @return TransactionLineItemVersion The resulting change, with its state.
     * @throws TransactionException If the transaction is not AUTHORIZED, the line items do not
     *         match the total, or the change is rejected, for example because the new total is
     *         higher than the authorization allows.
     */
    public function updateLineItems(
        int $spaceId,
        int $transactionId,
        LineItemCollection $lineItems,
        float $expectedGrandTotal,
    ): TransactionLineItemVersion {
        $transaction = $this->gateway->get($spaceId, $transactionId);

        if ($transaction->state !== State::AUTHORIZED) {
            throw new TransactionException(
                "Line items of transaction {$transactionId} in space {$spaceId} cannot be changed: it is {$transaction->state->value}, not AUTHORIZED.",
                new LocalizedString("The line items of this transaction can no longer be changed."),
            );
        }

        try {
            $lineItems = $this->prepareLineItems(
                $lineItems,
                $expectedGrandTotal,
                $transaction->requireCurrency(),
                $spaceId,
                $transactionId,
            );
        } catch (LineItemConsistencyException|MissingUniqueIdException $e) {
            throw new TransactionException(
                "Unable to change the line items of transaction {$transactionId} in space {$spaceId}: " . $e->getMessage(),
                new LocalizedString("Unable to change the line items."),
                $e,
            );
        }

        $version = $this->gateway->updateLineItems($spaceId, $transactionId, $lineItems);

        $this->logger->debug("Transaction line items changed.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
            'lineItemVersionId' => $version->id,
            'state' => $version->state->value,
            'amount' => $version->amount,
        ]);

        return $version;
    }

    /**
     * Updates the existing PENDING transaction, retrying updates that conflict with another request.
     *
     * Each attempt re-reads the transaction so the update carries its current version.
     * In privacy mode, a transaction that holds personal data is not updated: the update
     * would keep that data.
     * The context must already be prepared (see prepareContext()); every attempt sends it as is.
     *
     * @param TransactionContext $context The desired transaction state.
     * @return Transaction The updated transaction, or the original if the conflict persisted.
     * @throws TransactionException If the transaction is not PENDING / not found, or holds
     *         personal data that privacy mode does not send.
     * @throws \Throwable If the update fails for any reason other than a conflict.
     */
    private function updatePendingTransaction(TransactionContext $context): Transaction
    {
        $existingTransaction = null;

        try {
            return $this->retrying(self::UPDATE_ATTEMPTS)->run(
                function () use ($context, &$existingTransaction): Transaction {
                    // State Verification
                    // We fetch the remote state to ensure initialization is only attempted on PENDING transactions.
                    $existingTransaction = $this->gateway->find($context->spaceId, $context->transactionId);

                    if (!$existingTransaction || $existingTransaction->state !== State::PENDING) {
                        // We throw to trigger the fallback logic below if the transaction is no longer mutable.
                        throw new TransactionException(
                            "Transaction {$context->transactionId} in space {$context->spaceId} not PENDING or not found.",
                            new LocalizedString("Transaction not PENDING or not found."),
                        );
                    }

                    if ($this->withholdsPersonalData($context) && self::holdsPersonalData($existingTransaction)) {
                        throw new TransactionException(
                            "Transaction {$context->transactionId} in space {$context->spaceId} holds personal data, which privacy mode does not send.",
                            new LocalizedString("Transaction holds personal data."),
                        );
                    }

                    // Atomic Update
                    // The version just read prevents concurrent overwrites (Optimistic Locking).
                    return $this->gateway->update($existingTransaction, $context);
                },
                static fn (\Throwable $e): bool => $e instanceof TransactionException && $e->isConflict(),
                function (\Throwable $e, int $attempt) use ($context): void {
                    $this->logger->info("Update conflicted with another request: retrying with fresh version.", [
                        'transactionId' => $context->transactionId,
                        'spaceId' => $context->spaceId,
                        'attempts' => $attempt,
                        'reason' => $e->getMessage(),
                    ]);
                },
            );
        } catch (TransactionException $e) {
            // Anything but a persisting conflict is for the caller to handle.
            if (!$e->isConflict() || $existingTransaction === null) {
                throw $e;
            }

            $this->logger->warning("Update still conflicting with another request after all attempts: keeping existing transaction.", [
                'transactionId' => $existingTransaction->id,
                'spaceId' => $context->spaceId,
                'attempts' => self::UPDATE_ATTEMPTS,
                'reason' => $e->getMessage(),
            ]);

            return $existingTransaction;
        }
    }

    /**
     * Builds the retry loop, pausing through {@see pause()}.
     *
     * @param int $attempts Total number of tries, the first one included.
     */
    private function retrying(int $attempts): RetryableOperation
    {
        return new RetryableOperation(
            $attempts,
            self::RETRY_DELAY_MS,
            fn (int $delayMs) => $this->pause($delayMs),
        );
    }

    /**
     * Waits before the next attempt.
     *
     * @param int $delayMs The pause, in milliseconds.
     */
    protected function pause(int $delayMs): void
    {
        usleep($delayMs * 1000);
    }

    /**
     * Prepares the context for creating or updating a transaction: caps a negative total at
     * zero, balances line items that are off the expected total by a rounding difference,
     * makes the line items' unique IDs unique, withholds personal data in privacy mode, and
     * validates the result.
     *
     * Runs once per create or update: update retries and the upsert fallback reuse its result.
     *
     * @throws LineItemConsistencyException If the line items are too far off the expected total.
     * @throws MissingUniqueIdException If a line item has no unique ID.
     * @throws TransactionException If validation fails.
     */
    private function prepareContext(TransactionContext $context): void
    {
        // Negative Total Sanitization
        // If the overall total is negative (common with aggressive discounts), we normalize it to zero
        // and adjust line items to satisfy the SDK's non-negative requirement.
        if (isset($context->expectedGrandTotal) && $context->expectedGrandTotal < -0.00000001) {
            $context->lineItems = $this->consistencyService->sanitizeNegativeLineItems(
                $context->lineItems->all(),
                $context->currencyCode,
            );
            $context->expectedGrandTotal = 0.0;
        }

        // Consistency Enforcement
        // Many payment gateways require that the sum of line items exactly matches the grand total.
        // We use the consistency service to handle potential rounding discrepancies.
        $context->lineItems = $this->prepareLineItems(
            $context->lineItems,
            $context->expectedGrandTotal,
            $context->currencyCode,
            $context->spaceId,
            $context->transactionId,
        );

        if ($this->withholdsPersonalData($context)) {
            $this->withholdPersonalData($context);
        }

        $this->validateContext($context);
    }

    /**
     * Makes the line items match the shop's total and gives each one a unique ID.
     *
     * @throws LineItemConsistencyException If the difference to the total is too large to correct.
     * @throws MissingUniqueIdException If a line item has no unique ID.
     */
    private function prepareLineItems(
        LineItemCollection $lineItems,
        float $expectedGrandTotal,
        CurrencyCode $currencyCode,
        int $spaceId,
        ?int $transactionId,
    ): LineItemCollection {
        return $this->consistencyService
            ->ensureConsistency($lineItems->all(), $expectedGrandTotal, $currencyCode, $spaceId, $transactionId)
            // After the consistency step, so an adjustment line it adds gets a unique ID too.
            ->withUniqueIds();
    }

    /**
     * Whether this create or update must carry no personal data: privacy mode is on and
     * the order has not been placed yet.
     */
    private function withholdsPersonalData(TransactionContext $context): bool
    {
        return $this->settings->isPrivacyModeEnabled() && !$context->orderPlaced;
    }

    /**
     * Reduces the context to what privacy mode sends: each address's country, and no
     * personal details, company details or customer ID. The shop's address objects are
     * replaced, not modified.
     */
    private function withholdPersonalData(TransactionContext $context): void
    {
        if (isset($context->billingAddress)) {
            $context->billingAddress = self::countryOnly($context->billingAddress);
        }
        if ($context->shippingAddress !== null) {
            $context->shippingAddress = self::countryOnly($context->shippingAddress);
        }
        $context->billingPersonalDetails = null;
        $context->shippingPersonalDetails = null;
        $context->billingCompanyDetails = null;
        $context->shippingCompanyDetails = null;
        $context->customerId = null;
    }

    private static function countryOnly(Address $address): Address
    {
        $countryOnly = new Address();
        $countryOnly->country = $address->country;

        return $countryOnly;
    }

    /**
     * Whether a stored transaction holds personal data: a customer ID, or any address,
     * personal or company field other than the country.
     *
     * An update keeps the data it does not send, and a customer ID cannot be removed once it is
     * set, so in privacy mode a transaction that holds such data is replaced by a new one
     * instead of being updated.
     */
    private static function holdsPersonalData(Transaction $transaction): bool
    {
        if (trim($transaction->customerId ?? '') !== '') {
            return true;
        }

        $parts = [
            $transaction->billingPersonalDetails,
            $transaction->shippingPersonalDetails,
            $transaction->billingCompanyDetails,
            $transaction->shippingCompanyDetails,
        ];
        foreach ([$transaction->billingAddress, $transaction->shippingAddress] as $address) {
            if ($address !== null) {
                $fields = get_object_vars($address);
                unset($fields['country']);
                $parts[] = $fields;
            }
        }

        foreach ($parts as $part) {
            if ($part === null) {
                continue;
            }
            foreach (is_array($part) ? $part : get_object_vars($part) as $value) {
                if ($value !== null && $value !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Validates that the transaction context satisfies basic business invariants.
     *
     * @param TransactionContext $context The context to validate.
     * @throws TransactionException If business rules are violated.
     */
    private function validateContext(TransactionContext $context): void
    {
        // Floating point epsilon for safe comparisons
        // Digital payments use decimals that can cause precision issues. We use an epsilon to avoid
        // false positives on zero comparisons.
        $epsilon = 0.00000001;

        // Negative Total Check
        // While discounts can be negative, the final transaction total must always be >= 0.
        if ($context->expectedGrandTotal < -$epsilon) {
            throw new TransactionTotalNegativeException();
        }
    }
}
