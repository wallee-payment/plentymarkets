<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund;

use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\Exception\RefundException;
use Wallee\PluginCore\Refund\LineItem\LineItemReductionCollection;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\Invoice\InvoiceSearchCriteria;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionService;

/**
 * Manages the processing and validation of refund requests.
 *
 * This service ensures that refunds follow the API's rules: they must not exceed
 * what is left on the transaction nor leave a negative total behind, and they must
 * be consistent with the line item reductions specified.
 */
#[LogContext(domain: 'refund')]
class RefundService implements RequestHeaderAwareInterface
{
    use RequestHeaderAwareTrait;
    use DomainLoggerTrait;
    /**
     * @param RefundGatewayInterface $gateway Interface to the persistence or API layer for refunds.
     * @param TransactionService $transactionService Used to fetch the parent transaction for validation.
     * @param InvoiceService $invoiceService Used to find what was captured, when no refund exists yet.
     * @param LoggerInterface $logger The system logger.
     */
    public function __construct(
        private RefundGatewayInterface $gateway,
        private TransactionService $transactionService,
        private InvoiceService $invoiceService,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Creates a refund for a transaction.
     *
     * Safe to retry with the same {@see RefundContext::$externalId}: when the transaction
     * already has a refund with that ID, that refund is returned, whatever its state, and
     * nothing is checked or sent.
     *
     * To refund line items, name each one with its returned quantity, the amount to give
     * back or both (see {@see RefundLineItem}), and leave `$context->amount` null: the
     * amount is computed from the line items and reported on the returned refund. Use the
     * unique IDs of {@see getRefundableLineItems()}. Returned products bring their share
     * of the order's discounts with them, so the customer gets back what they paid.
     *
     * An amount-only refund (no line items) needs an amount, at most
     * {@see getRefundableAmount()}.
     *
     * The refund is checked against what is left on the transaction and rejected when:
     * - the transaction is not captured;
     * - there are no line items and no amount;
     * - the amount, or the sum of the line items, is not greater than zero;
     * - the amount exceeds the total left, or the refund would leave a negative total;
     * - a line item is not left, is named twice, or asks for more than its quantity or
     *   amount left.
     *
     * These checks assume the transaction was captured once: with several captures,
     * the API checks the refund against a single capture and may decide otherwise,
     * and its rejection throws a RefundException.
     *
     * When an amount is given with line items, it must match their sum at the currency's
     * precision; otherwise the refund is rejected, whatever the size of the gap. With
     * {@see RefundContext::$allowAmountOnlyFallback} on, the amount is refunded without
     * line items instead, and a warning is logged: the API then records only the amount,
     * not which items came back. Every other check above still applies first, so a request
     * that breaks one is rejected and never sent as an amount-only refund.
     *
     * @param int $spaceId
     * @param RefundContext $context
     * @return Refund
     * @throws InvalidRefundException
     * @throws \Throwable If the transaction, its refunds or its invoice cannot be read, or the transaction reports no currency.
     */
    public function createRefund(int $spaceId, RefundContext $context): Refund
    {
        $this->logger->debug("Starting refund process.", [
            'transactionId' => $context->transactionId,
            'spaceId' => $spaceId,
        ]);

        // A retry of a refund that already went through: checking it again would reject it
        // when nothing is left to refund.
        $refunds = $this->getRefunds($spaceId, $context->transactionId);
        foreach ($refunds as $refund) {
            if ($refund->externalId === $context->externalId) {
                $this->logger->info("The transaction already has a refund with this external ID: returning it.", [
                    'transactionId' => $context->transactionId,
                    'refundId' => $refund->id,
                    'externalId' => $context->externalId,
                ]);

                return $refund;
            }
        }

        // Load the original transaction to verify refund possibility.
        $originalTransaction = $this->transactionService->getTransaction($spaceId, $context->transactionId);

        // Validate the refund context against what is left on the transaction.
        $base = $this->resolveBase($spaceId, $originalTransaction, $refunds);
        $reductions = $this->validateRefund($originalTransaction, $base, $context);

        // Execute the refund operation via the gateway.
        return $this->gateway->refund($spaceId, $context, $reductions);
    }

    /**
     * Returns what a refund of these line items gives back to the customer, without refunding.
     *
     * For example, to show the amount before the merchant confirms the refund. It is the amount
     * {@see createRefund()} refunds for the same line items, discount shares included.
     *
     * @param int $spaceId
     * @param int $transactionId
     * @param RefundLineItemCollection $lineItems The line items to refund.
     * @return float The amount, including tax.
     * @throws InvalidRefundException If {@see createRefund()} would reject these line items.
     * @throws \Throwable If the transaction, its refunds or its invoice cannot be read, or the transaction reports no currency.
     */
    public function calculateRefundAmount(int $spaceId, int $transactionId, RefundLineItemCollection $lineItems): float
    {
        $transaction = $this->transactionService->getTransaction($spaceId, $transactionId);
        $this->assertCaptured($transaction);
        $base = $this->resolveBase($spaceId, $transaction, $this->getRefunds($spaceId, $transactionId));
        $calculator = new RefundCalculator($base, $transaction->requireCurrency(), $transactionId);
        $amount = $calculator->calculateAmount($calculator->calculateReductions($lineItems));
        $calculator->assertRefundable($amount);

        return $amount;
    }

    /**
     * Returns the amount that can still be refunded on a transaction.
     *
     * That is what was captured, less every refund that has not failed (pending ones
     * included). It is 0 before the transaction is captured.
     *
     * @param int $spaceId
     * @param int $transactionId
     * @return float The amount, including tax, in the transaction's currency.
     * @throws RefundException If the latest refund that has not failed does not report its reduced line items.
     * @throws \Throwable If the transaction, its refunds or its invoice cannot be read, or the transaction reports no currency.
     */
    public function getRefundableAmount(int $spaceId, int $transactionId): float
    {
        $transaction = $this->transactionService->getTransaction($spaceId, $transactionId);

        return $this->resolveBase($spaceId, $transaction, $this->getRefunds($spaceId, $transactionId))
            ->getTotalIncludingTax($transaction->requireCurrency());
    }

    /**
     * Returns the line items that are still refundable for a transaction.
     *
     * These are the line items left after the latest refund that has not failed
     * (pending ones included); when there is no such refund, those of the
     * transaction's invoice, which after a partial capture holds only what was
     * captured. Before the transaction is captured there are none.
     * Refunds are checked against the same line items.
     *
     * Discount lines and lines with a zero amount are included.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The parent transaction ID.
     * @return LineItemCollection The line items still available for refunding.
     * @throws RefundException If the latest refund that has not failed does not report its reduced line items.
     * @throws \Throwable If the transaction, its refunds or its invoice cannot be read, or the transaction reports no currency.
     */
    public function getRefundableLineItems(int $spaceId, int $transactionId): LineItemCollection
    {
        $transaction = $this->transactionService->getTransaction($spaceId, $transactionId);

        return $this->resolveBase($spaceId, $transaction, $this->getRefunds($spaceId, $transactionId));
    }

    /**
     * Resolves what is left on a transaction to refund: the base every refund is checked against.
     *
     * The base is the first of these that exists:
     * 1. the reduced line items of the latest refund that has not failed (pending,
     *    scheduled, manual-check and newly created refunds count);
     * 2. the line items of the newest invoice of the transaction that is not canceled;
     * 3. the line items of the transaction.
     *
     * A transaction that is not captured has nothing left to refund.
     *
     * A read failure is passed on: falling back to a less accurate base could
     * overstate what is left.
     *
     * @param RefundCollection $refunds The refunds of the transaction.
     * @throws RefundException If the latest refund that has not failed does not report its reduced line items.
     */
    private function resolveBase(
        int $spaceId,
        Transaction $transaction,
        RefundCollection $refunds,
    ): LineItemCollection {
        if (!$transaction->state->allowsRefund()) {
            return new LineItemCollection();
        }

        $latestRefund = null;
        foreach ($refunds as $refund) {
            if ($refund->state === State::FAILED) {
                continue;
            }
            if ($latestRefund === null || $this->isMoreRecent($refund, $latestRefund)) {
                $latestRefund = $refund;
            }
        }

        if ($latestRefund !== null) {
            // Without the reduced state, the remaining items are unknown; reporting an empty
            // list would present that as "nothing left to refund".
            if ($latestRefund->reducedLineItems === null) {
                throw new RefundException(
                    "Refund {$latestRefund->id} of transaction {$transaction->id} in space {$spaceId} reports no reduced line items.",
                    new LocalizedString("Unable to determine the remaining refundable items."),
                );
            }

            return $latestRefund->reducedLineItems;
        }

        $invoice = $this->invoiceService->search($spaceId, new InvoiceSearchCriteria(
            limit: 1,
            sortField: 'id',
            sortOrder: 'DESC',
            filters: [
                'completion.lineItemVersion.transaction.id' => $transaction->id,
                new SearchFilter('state', SearchOperator::NOT_EQUALS, 'CANCELED'),
            ],
        ))->first();

        if ($invoice !== null) {
            return $invoice->lineItems;
        }

        return new LineItemCollection(...$transaction->lineItems);
    }

    /**
     * Whether $candidate is a more recent refund than $current, preferring
     * the creation timestamp and falling back to the sequential ID.
     */
    private function isMoreRecent(Refund $candidate, Refund $current): bool
    {
        $candidateTime = $candidate->createdOn?->getTimestamp();
        $currentTime = $current->createdOn?->getTimestamp();
        if ($candidateTime !== null && $currentTime !== null && $candidateTime !== $currentTime) {
            return $candidateTime > $currentTime;
        }

        return $candidate->id > $current->id;
    }

    /**
     * Fetches all refunds associated with a specific transaction.
     *
     * @param int $spaceId The identity space.
     * @param int $transactionId The parent transaction ID.
     * @return RefundCollection List of existing refunds.
     */
    /**
     * Finds a single refund by its own ID.
     *
     * Chiefly used from a webhook handler: a refund notification carries a refund
     * ID but no transaction ID, so this is what resolves the rest of the record.
     *
     * @param int $spaceId The space ID.
     * @param int $refundId The refund ID.
     * @return Refund The refund.
     * @throws RefundException If the refund cannot be read.
     */
    public function findById(int $spaceId, int $refundId): Refund
    {
        return $this->gateway->findById($spaceId, $refundId);
    }

    public function getRefunds(int $spaceId, int $transactionId): RefundCollection
    {
        return $this->gateway->findByTransaction($spaceId, $transactionId);
    }

    /**
     * @throws InvalidRefundException If the transaction is not captured.
     */
    private function assertCaptured(Transaction $transaction): void
    {
        if (!$transaction->state->allowsRefund()) {
            throw new InvalidRefundException(
                "Transaction {$transaction->id} is {$transaction->state->value}: only a captured transaction can be refunded.",
                new LocalizedString("Only a captured transaction can be refunded."),
            );
        }
    }

    /**
     * Validates the refund request against what is left on the transaction.
     *
     * @param Transaction $originalTransaction
     * @param LineItemCollection $base What is left to refund, see {@see resolveBase()}.
     * @param RefundContext $context
     * @throws InvalidRefundException
     * @return LineItemReductionCollection What to take off the line items. Empty for an amount-only
     *              refund, also when the amount does not match the line items and the caller
     *              allowed the amount-only fallback.
     */
    private function validateRefund(
        Transaction $originalTransaction,
        LineItemCollection $base,
        RefundContext $context,
    ): LineItemReductionCollection {
        $this->assertCaptured($originalTransaction);

        // Every amount is compared at the currency's precision, so float noise never matters.
        $currencyCode = $originalTransaction->requireCurrency();
        $transactionId = $originalTransaction->id;

        if ($context->amount === null && $context->lineItems->isEmpty()) {
            throw new InvalidRefundException(
                "Refund for transaction {$transactionId} has neither line items nor an amount: an amount-only refund needs an amount.",
                new LocalizedString("An amount-only refund needs an amount."),
            );
        }

        // Without an amount, the line items decide it: the checks below apply to their sum instead.
        if ($context->amount !== null
            && $currencyCode->round($context->amount) <= 0.0
        ) {
            throw new InvalidRefundException(
                sprintf(
                    "Refund amount %s for transaction %d must be greater than zero.",
                    $currencyCode->format($context->amount),
                    $transactionId,
                ),
                new LocalizedString("Refund amount must be greater than zero."),
            );
        }

        $remainingAmount = $base->getTotalIncludingTax($currencyCode);
        $reductions = new LineItemReductionCollection();
        $calculatedTotalReduction = 0.0;

        // Every rule runs before the consistency check, so a broken request is rejected
        // rather than turned into an amount-only refund.
        if (!$context->lineItems->isEmpty()) {
            $calculator = new RefundCalculator($base, $currencyCode, $transactionId);
            $reductions = $calculator->calculateReductions($context->lineItems);
            $calculatedTotalReduction = $calculator->calculateAmount($reductions);

            $calculator->assertRefundable($calculatedTotalReduction);
        }

        // The amount may not exceed what is left, which also keeps an amount-only refund
        // from leaving a negative total behind.
        $refundAmount = $context->amount ?? $calculatedTotalReduction;
        if ($currencyCode->round($refundAmount) > $remainingAmount) {
            $this->logger->error("Validation failed: refund amount exceeds the remaining amount.", [
                'transactionId' => $context->transactionId,
                'requestedAmount' => $refundAmount,
                'remainingAmount' => $remainingAmount,
            ]);
            throw new InvalidRefundException(
                "Refund amount {$refundAmount} exceeds the remaining amount {$remainingAmount} for transaction {$context->transactionId}.",
                new LocalizedString("Refund amount exceeds the remaining amount."),
            );
        }

        // Consistency Check: a given amount must match the sum of the line item reductions.
        // Without an amount there is nothing to compare: the API computes it.
        if ($context->amount === null
            || $context->lineItems->isEmpty()
            || $currencyCode->areAmountsEqual($calculatedTotalReduction, $context->amount)
        ) {
            return $reductions;
        }

        // A gap of any size means the amount and the line items disagree. Only the caller
        // can say which one is right.
        if (!$context->allowAmountOnlyFallback) {
            throw new InvalidRefundException(
                sprintf(
                    "Consistency Error: Total provided refund amount (%s) does not match the sum of line item reductions (%s) for transaction %d. "
                    . "Leave the amount out to refund the line items, or allow the amount-only fallback to refund the amount without line items.",
                    $currencyCode->format($context->amount),
                    $currencyCode->format($calculatedTotalReduction),
                    $transactionId,
                ),
                new LocalizedString("Total refund amount does not match the sum of line item reductions."),
            );
        }

        $this->logger->warning("Refund amount does not match the line items: refunding the amount without line items, as allowed.", [
            'transactionId' => $transactionId,
            'amount' => $context->amount,
            'lineItemTotal' => $calculatedTotalReduction,
            'gap' => $currencyCode->round($context->amount - $calculatedTotalReduction),
        ]);

        return new LineItemReductionCollection();
    }
}
