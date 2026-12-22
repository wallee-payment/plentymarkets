<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction;

use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Token\Exception\MissingTokenException;
use Wallee\PluginCore\Transaction\Exception\TransactionException;

/**
 * Service for handling recurring transactions.
 */
#[LogContext(domain: 'transaction', subdomain: 'recurring')]
class RecurringTransactionService implements RequestHeaderAwareInterface
{
    use RequestHeaderAwareTrait;

    use DomainLoggerTrait;

    /**
     * Marks the API calls that create and charge a renewal, so the Wallee Portal
     * can report subscription usage.
     */
    private const HEADER_SUBSCRIPTION_TRANSACTION = 'x-meta-subscription-transaction';
    public function __construct(
        private TransactionService $transactionService,
        private RecurringTransactionGatewayInterface $recurringGateway,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Processes a recurring payment for an existing transaction.
     *
     * The API calls that create and charge the new transaction carry the
     * `x-meta-subscription-transaction` header, which marks it as a subscription renewal.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction The processed transaction.
     * @throws \Throwable If processing fails.
     */
    public function processRecurringPayment(int $spaceId, int $transactionId): Transaction
    {
        $this->logger->debug("Processing recurring payment.", [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
        ]);

        $originalTransaction = $this->transactionService->getTransaction($spaceId, $transactionId);

        // A token with stored payment credentials is required for recurring charges.
        // The original transaction must have been created with a tokenization mode that creates
        // a token, such as FORCE_CREATION, so the API generates it when the payment completes.
        if (!$originalTransaction->token) {
            $this->logger->error(
                "Transaction has no token. Recurring payments require the original transaction to have been created with a tokenization mode, such as FORCE_CREATION.",
                [
                    'transactionId' => $transactionId,
                ],
            );
            throw new MissingTokenException(
                "Transaction $transactionId has no token. "
                    . "The original transaction must be created with a tokenization mode, such as FORCE_CREATION, "
                    . "to enable recurring payments.",
                new LocalizedString('The transaction has no token available for recurring payments.'),
            );
        }

        if ($originalTransaction->billingAddress === null) {
            throw new TransactionException(
                "Transaction $transactionId has no billing address.",
                new LocalizedString('The transaction is missing a billing address.'),
            );
        }

        $context = TransactionContext::fromTransaction($originalTransaction);

        // Only the renewal's own calls are marked, not the read of the original transaction.
        $newTransaction = $this->transactionService
            ->withHeader(self::HEADER_SUBSCRIPTION_TRANSACTION, '1')
            ->createTransaction($context);

        return $this->recurringGateway
            ->withHeader(self::HEADER_SUBSCRIPTION_TRANSACTION, '1')
            ->processRecurringPayment($spaceId, $newTransaction->id);
    }
}
