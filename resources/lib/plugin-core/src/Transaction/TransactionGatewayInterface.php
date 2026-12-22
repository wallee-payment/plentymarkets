<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction;

use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\PaymentMethod\PaymentMethodCollection;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\LineItemVersion\TransactionLineItemVersion;

interface TransactionGatewayInterface extends RequestHeaderAwareInterface
{
    /**
     * Explicitly confirms a transaction on the server side.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction The confirmed transaction.
     * @throws TransactionException If the confirmation fails.
     */
    public function confirm(int $spaceId, int $transactionId): Transaction;

    /**
     * Creates a new transaction.
     *
     * @param TransactionContext $context The transaction context.
     * @return Transaction The created transaction.
     */
    public function create(TransactionContext $context): Transaction;

    /**
     * Finds a transaction by ID.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction|null The transaction, or null if not found.
     */
    public function find(int $spaceId, int $transactionId): ?Transaction;

    /**
     * Gets a transaction by ID and throws if failed.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return Transaction The transaction.
     */
    public function get(int $spaceId, int $transactionId): Transaction;

    /**
     * Gets available payment methods for a transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return PaymentMethodCollection The available payment methods.
     */
    public function getAvailablePaymentMethods(int $spaceId, int $transactionId): PaymentMethodCollection;

    /**
     * Gets the payment URL for a transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return PaymentUrl The payment URL value object.
     */
    public function getPaymentUrl(int $spaceId, int $transactionId): PaymentUrl;

    /**
     * Updates an existing transaction, unless it was last sent exactly the same data.
     *
     * The data last sent is known only when a cache is configured; without one, every
     * update is sent. An update whose context has {@see TransactionContext::$orderPlaced}
     * set is always sent.
     *
     * @param Transaction $transaction The transaction as just read.
     * @param TransactionContext $context The transaction context.
     * @return Transaction The updated transaction, or the given one if nothing was sent.
     */
    public function update(Transaction $transaction, TransactionContext $context): Transaction;

    /**
     * Replaces the line items of an AUTHORIZED transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @param LineItemCollection $lineItems The complete new list of line items.
     * @return TransactionLineItemVersion The resulting change, with its state.
     * @throws TransactionException If the API rejects the change or cannot be reached.
     */
    public function updateLineItems(int $spaceId, int $transactionId, LineItemCollection $lineItems): TransactionLineItemVersion;

    /**
     * Searches for transactions matching the criteria.
     *
     * @param int $spaceId The space ID.
     * @param TransactionSearchCriteria $criteria The search criteria.
     * @return TransactionCollection The matching transactions.
     */
    public function search(int $spaceId, TransactionSearchCriteria $criteria): TransactionCollection;
}
