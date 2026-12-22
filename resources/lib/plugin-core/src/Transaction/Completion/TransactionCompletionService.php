<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Completion;

use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Transaction\Completion\Exception\CompletionException;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\Void\TransactionVoid;
use Wallee\PluginCore\Transaction\Void\TransactionVoidCollection;

/**
 * Service for handling transaction completions (Capture, Void).
 */
#[LogContext(domain: 'transaction', subdomain: 'completion')]
class TransactionCompletionService
{
    use DomainLoggerTrait;
    public function __construct(
        private readonly TransactionCompletionGatewayInterface $completionGateway,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Captures an authorized transaction, in full or in part.
     *
     * Omit $request to capture the full remaining authorized amount. Pass one
     * carrying a {@see \Wallee\PluginCore\LineItem\LineItemCollection}
     * to capture only specific line items — a shipment that fulfills part of an
     * order, for instance. A capture line item needs only `uniqueId`, `quantity`
     * and `amountIncludingTax` set; nothing else is transmitted.
     *
     * A partial capture is safe to retry with the same `externalId`: when that
     * capture already exists, it is returned instead of a second one being made.
     * A partial capture that the API answers with a different, earlier capture
     * throws instead, because nothing was captured for this request. That happens
     * when the transaction has already been captured, which with most payment
     * methods is after the first capture.
     *
     * A full capture of a transaction that has already been captured returns that
     * earlier capture. Its line items tell what was actually captured.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID to capture.
     * @param CaptureRequest|null $request What to capture, or null for the full amount.
     * @return TransactionCompletion The resulting completion.
     * @throws TransactionException If the capture fails, or if the transaction has
     *         already been captured by a different partial capture.
     */
    public function capture(
        int $spaceId,
        int $transactionId,
        ?CaptureRequest $request = null,
    ): TransactionCompletion {
        $externalId = $request !== null && !$request->lineItems->isEmpty() ? $request->externalId : null;
        $isPartial = $externalId !== null;

        $this->logger->debug("Capturing transaction.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
            'partial' => $isPartial,
        ]);

        try {
            $result = $this->completionGateway->capture($spaceId, $transactionId, $request);
        } catch (\Throwable $e) {
            // The API may reject a retry of a capture that already succeeded,
            // because the transaction is no longer authorized. The capture exists,
            // so return it rather than reporting a failure.
            $existing = $externalId !== null ? $this->findCaptureByExternalId($spaceId, $transactionId, $externalId) : null;
            if ($existing !== null) {
                $this->logger->info("Capture already exists; returning it.", [
                    'transactionId' => $transactionId,
                    'spaceId' => $spaceId,
                    'completionId' => $existing->id,
                ]);

                return $existing;
            }

            $this->logger->error("Capture failed.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'partial' => $isPartial,
                'exception' => $e,
            ]);
            throw new TransactionException(
                "Unable to capture transaction $transactionId in space $spaceId: " . $e->getMessage(),
                new LocalizedString("Unable to capture transaction."),
                $e,
            );
        }

        // The API answers a capture of an already captured transaction with the
        // earlier capture. For a partial capture, that means nothing was captured.
        if ($isPartial && $result->externalId !== $externalId) {
            $this->logger->error("Capture rejected: the transaction has already been captured.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'completionId' => $result->id,
            ]);
            throw new TransactionException(
                "Unable to capture transaction $transactionId in space $spaceId: it has already been "
                . "captured by completion {$result->id}, so nothing was captured for external ID $externalId.",
                new LocalizedString("The transaction has already been captured."),
            );
        }

        $this->logger->debug("Transaction captured successfully.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
            'completionId' => $result->id,
            'state' => $result->state->value,
            'partial' => $isPartial,
        ]);

        return $result;
    }

    /**
     * Whether the given transaction can be captured or voided right now.
     *
     * Check this before calling {@see capture()} or {@see void()}: a completion is
     * only accepted against an AUTHORIZED transaction. The final capture moves the
     * transaction out of that state, so a transaction that has been fully captured
     * reports false here.
     *
     * @param Transaction $transaction The transaction to test.
     * @return bool True when a capture or void can be attempted.
     */
    public function canComplete(Transaction $transaction): bool
    {
        return $transaction->state->allowsCompletion();
    }

    /**
     * Finds a completion by ID.
     *
     * A missing completion is an ordinary outcome, reported as null rather than as
     * an exception, so callers do not have to catch to handle the common path.
     * Chiefly used to verify an asynchronous completion webhook against the API.
     *
     * @param int $spaceId The space ID.
     * @param int $completionId The completion ID.
     * @return TransactionCompletion|null The completion, or null when it does not exist.
     * @throws CompletionException If the lookup itself fails.
     */
    public function find(int $spaceId, int $completionId): ?TransactionCompletion
    {
        return $this->completionGateway->find($spaceId, $completionId);
    }

    /**
     * Reads a completion by ID, throwing when it cannot be read.
     *
     * @param int $spaceId The space ID.
     * @param int $completionId The completion ID.
     * @return TransactionCompletion The completion.
     * @throws CompletionException If the completion cannot be read, including when
     *         no completion with that ID exists.
     */
    public function get(int $spaceId, int $completionId): TransactionCompletion
    {
        return $this->completionGateway->get($spaceId, $completionId);
    }

    /**
     * Reads all completions of a transaction, whatever their state.
     *
     * Use it to show the captures of an order. A failed capture is listed too, so
     * check each completion's state.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return TransactionCompletionCollection The completions, oldest first; empty when there are none.
     * @throws CompletionException If the completions cannot be read.
     */
    public function getCompletions(int $spaceId, int $transactionId): TransactionCompletionCollection
    {
        return $this->completionGateway->findByTransaction($spaceId, $transactionId);
    }

    /**
     * Reads all voids of a transaction, whatever their state.
     *
     * A failed void is listed too, so check each void's state.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return TransactionVoidCollection The voids, oldest first; empty when there are none.
     * @throws CompletionException If the voids cannot be read.
     */
    public function getVoids(int $spaceId, int $transactionId): TransactionVoidCollection
    {
        return $this->completionGateway->findVoidsByTransaction($spaceId, $transactionId);
    }

    /**
     * Voids an authorized transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID to void.
     * @return TransactionVoid The resulting void domain object.
     * @throws TransactionException If the void fails.
     */
    public function void(
        int $spaceId,
        int $transactionId,
    ): TransactionVoid {
        try {
            $this->logger->debug("Voiding transaction.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);

            $void = $this->completionGateway->void(
                $spaceId,
                $transactionId,
            );

            $this->logger->debug("Transaction voided successfully.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'state' => $void->state->value,
            ]);

            return $void;
        } catch (\Throwable $e) {
            $this->logger->error("Void failed.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
            throw new TransactionException(
                "Unable to void transaction $transactionId in space $spaceId: " . $e->getMessage(),
                new LocalizedString("Unable to void transaction."),
                $e,
            );
        }
    }

    /**
     * Looks for the capture made with the given external ID, without failing.
     */
    private function findCaptureByExternalId(
        int $spaceId,
        int $transactionId,
        string $externalId,
    ): ?TransactionCompletion {
        try {
            foreach ($this->completionGateway->findByTransaction($spaceId, $transactionId) as $completion) {
                if ($completion->externalId === $externalId) {
                    return $completion;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning("Could not look for an existing capture.", [
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
        }

        return null;
    }
}
