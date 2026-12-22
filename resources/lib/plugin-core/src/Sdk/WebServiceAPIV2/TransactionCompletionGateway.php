<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV2;

use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\FailureReasonMapperTrait;
use Wallee\PluginCore\Sdk\LabelMapperTrait;
use Wallee\PluginCore\Sdk\LineItemMapperTrait;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\SearchPaginationTrait;
use Wallee\PluginCore\Transaction\Completion\CaptureRequest;
use Wallee\PluginCore\Transaction\Completion\Exception\CompletionException;
use Wallee\PluginCore\Transaction\Completion\State;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletion;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletionCollection;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletionGatewayInterface;
use Wallee\PluginCore\Transaction\Void\State as VoidState;
use Wallee\PluginCore\Transaction\Void\TransactionVoid;
use Wallee\PluginCore\Transaction\Void\TransactionVoidCollection;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\CompletionLineItemCreate as SdkCompletionLineItemCreate;
use Wallee\Sdk\Model\TransactionCompletion as SdkTransactionCompletion;
use Wallee\Sdk\Model\TransactionCompletionDetails as SdkTransactionCompletionDetails;
use Wallee\Sdk\Model\TransactionVoid as SdkTransactionVoid;
use Wallee\Sdk\Service\TransactionCompletionsService as SdkTransactionCompletionsService;
use Wallee\Sdk\Service\TransactionsService as SdkTransactionsService;
use Wallee\Sdk\Service\TransactionVoidsService as SdkTransactionVoidsService;

/**
 * SDK v2 implementation of the transaction completion gateway.
 *
 * This class interacts with the Wallee SDK to perform capture and void operations.
 */
#[LogContext(domain: 'transaction', subdomain: 'completion')]
class TransactionCompletionGateway implements TransactionCompletionGatewayInterface
{
    use DomainLoggerTrait;
    use FailureReasonMapperTrait;
    use LabelMapperTrait;
    use LineItemMapperTrait;
    use SearchPaginationTrait;

    /**
     * Related entities this API omits from a completion unless they are expanded.
     */
    private const EXPAND = ['labels', 'lineItems'];

    /**
     * Related entities this API omits from a void unless they are expanded.
     */
    private const VOID_EXPAND = ['labels'];

    private SdkTransactionsService $transactionsService;

    public function __construct(
        private readonly SdkProvider $sdkProvider,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
        $this->transactionsService = $this->sdkProvider->getService(SdkTransactionsService::class);
    }

    /**
     * Captures an authorized transaction by creating a completion, fully or partially.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID to capture.
     * @param CaptureRequest|null $request The capture details, or null for a full capture.
     * @return TransactionCompletion The resulting completion domain object.
     * @throws CompletionException If the capture fails.
     */
    public function capture(
        int $spaceId,
        int $transactionId,
        ?CaptureRequest $request = null,
    ): TransactionCompletion {
        $isPartial = $request !== null && !$request->lineItems->isEmpty();
        $this->logger->debug('Gateway: Capturing transaction.', [
            'transactionId' => $transactionId,
            'spaceId' => $spaceId,
            'partial' => $isPartial,
        ]);

        try {
            if (!$isPartial) {
                // No specific line items requested: capture the full remaining amount.
                $sdkResult = $this->transactionsService->postPaymentTransactionsIdCompleteOnline($transactionId, $spaceId, self::EXPAND);
            } else {
                $sdkDetails = new SdkTransactionCompletionDetails();
                $sdkDetails->setLastCompletion($request->isFinal);
                // Guaranteed non-null for a partial capture: CaptureRequest rejects
                // a partial request without one, since the API requires it.
                $sdkDetails->setExternalId((string)$request->externalId);
                if ($request->merchantReference !== null) {
                    $sdkDetails->setInvoiceMerchantReference($request->merchantReference);
                }
                $sdkDetails->setLineItems(array_map(
                    static function (LineItem $item): SdkCompletionLineItemCreate {
                        // Only uniqueId, quantity and amount are sent for a capture, so a
                        // capture line item needs nothing else set. Deliberately no
                        // sanitize() call here: it touches name/sku, which are neither
                        // required nor transmitted, and would fail on a minimal item.
                        $sdkItem = new SdkCompletionLineItemCreate();
                        $sdkItem->setUniqueId($item->uniqueId);
                        $sdkItem->setQuantity($item->quantity);
                        $sdkItem->setAmount($item->amountIncludingTax);
                        return $sdkItem;
                    },
                    iterator_to_array($request->lineItems),
                ));

                // V2: postPaymentTransactionsIdCompletePartiallyOnline($id, $space, $transaction_completion_details)
                $sdkResult = $this->transactionsService->postPaymentTransactionsIdCompletePartiallyOnline($transactionId, $spaceId, $sdkDetails, self::EXPAND);
            }

            return $this->mapToTransactionCompletion($sdkResult);
        } catch (\Throwable $e) {
            $this->logger->error('Gateway: Failed to capture transaction.', [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                CompletionException::class,
                'postPaymentTransactionsIdCompleteOnline',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'An error occurred while capturing the transaction.',
            );
        }
    }

    /**
     * Finds a completion by ID.
     *
     * @param int $spaceId The space ID.
     * @param int $completionId The completion ID.
     * @return TransactionCompletion|null The completion, or null if not found.
     * @throws CompletionException If the API request fails (non-404).
     */
    public function find(int $spaceId, int $completionId): ?TransactionCompletion
    {
        try {
            /** @var SdkTransactionCompletionsService $service */
            $service = $this->sdkProvider->getService(SdkTransactionCompletionsService::class);

            // V2: getPaymentTransactionsCompletionsId($id, $space, $expand).
            $sdkCompletion = $service->getPaymentTransactionsCompletionsId($completionId, $spaceId, self::EXPAND);

            // Defensive: treat an empty model (no ID) as not found as well.
            if ($sdkCompletion->getId() === null) {
                $this->logger->debug('Gateway: Completion not found.', [
                    'completionId' => $completionId,
                    'spaceId' => $spaceId,
                ]);
                return null;
            }

            return $this->mapToTransactionCompletion($sdkCompletion);
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->getCode() === 404) {
                $this->logger->debug('Gateway: Completion not found.', [
                    'completionId' => $completionId,
                    'spaceId' => $spaceId,
                ]);
                return null;
            }

            $this->logger->error('Gateway: Failed to find completion.', [
                'exception' => $e,
                'completionId' => $completionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                CompletionException::class,
                'getPaymentTransactionsCompletionsId',
                ['spaceId' => $spaceId, 'completionId' => $completionId],
                'An error occurred while retrieving the completion.',
            );
        }
    }

    /**
     * Finds all completions of a transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return TransactionCompletionCollection The completions, oldest first; empty when there are none.
     * @throws CompletionException If the API request fails.
     */
    public function findByTransaction(int $spaceId, int $transactionId): TransactionCompletionCollection
    {
        try {
            /** @var SdkTransactionCompletionsService $service */
            $service = $this->sdkProvider->getService(SdkTransactionCompletionsService::class);

            $items = [];
            $results = $this->paginateSearch(
                static fn (int $offset): object => $service->getPaymentTransactionsCompletionsSearch(
                    $spaceId,
                    self::EXPAND,
                    SdkProvider::MAX_PAGE_SIZE,
                    $offset,
                    'id',
                    "lineItemVersion.transaction.id:$transactionId",
                ),
            );
            foreach ($results as $result) {
                $items[] = $this->mapToTransactionCompletion($result);
            }

            return new TransactionCompletionCollection(...$items);
        } catch (\Throwable $e) {
            $this->logger->error('Gateway: Failed to find completions of transaction.', [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                CompletionException::class,
                'getPaymentTransactionsCompletionsSearch',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'An error occurred while retrieving the completions.',
            );
        }
    }

    /**
     * Finds all voids of a transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID.
     * @return TransactionVoidCollection The voids, oldest first; empty when there are none.
     * @throws CompletionException If the API request fails.
     */
    public function findVoidsByTransaction(int $spaceId, int $transactionId): TransactionVoidCollection
    {
        try {
            /** @var SdkTransactionVoidsService $service */
            $service = $this->sdkProvider->getService(SdkTransactionVoidsService::class);

            $items = [];
            $results = $this->paginateSearch(
                static fn (int $offset): object => $service->getPaymentTransactionsVoidsSearch(
                    $spaceId,
                    self::VOID_EXPAND,
                    SdkProvider::MAX_PAGE_SIZE,
                    $offset,
                    'id',
                    "transaction.id:$transactionId",
                ),
            );
            foreach ($results as $result) {
                $items[] = $this->mapToTransactionVoid($result);
            }

            return new TransactionVoidCollection(...$items);
        } catch (\Throwable $e) {
            $this->logger->error('Gateway: Failed to find voids of transaction.', [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                CompletionException::class,
                'getPaymentTransactionsVoidsSearch',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'An error occurred while retrieving the voids.',
            );
        }
    }

    /**
     * Gets a completion by ID and throws if not found or failed.
     *
     * @param int $spaceId The space ID.
     * @param int $completionId The completion ID.
     * @return TransactionCompletion The completion.
     * @throws CompletionException If the completion is not found or the request fails.
     */
    public function get(int $spaceId, int $completionId): TransactionCompletion
    {
        $this->logger->debug('Gateway: Reading completion.', [
            'completionId' => $completionId,
            'spaceId' => $spaceId,
        ]);

        try {
            /** @var SdkTransactionCompletionsService $service */
            $service = $this->sdkProvider->getService(SdkTransactionCompletionsService::class);

            // V2: getPaymentTransactionsCompletionsId($id, $space, $expand).
            $sdkCompletion = $service->getPaymentTransactionsCompletionsId($completionId, $spaceId, self::EXPAND);

            // Defensive: treat an empty model (no ID) as not found as well.
            if ($sdkCompletion->getId() === null) {
                throw new CompletionException(
                    "Completion {$completionId} not found in space {$spaceId}.",
                    new LocalizedString('The completion could not be found.'),
                );
            }

            return $this->mapToTransactionCompletion($sdkCompletion);
        } catch (CompletionException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Gateway: Failed to read completion.', [
                'exception' => $e,
                'completionId' => $completionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                CompletionException::class,
                'getPaymentTransactionsCompletionsId',
                ['spaceId' => $spaceId, 'completionId' => $completionId],
                'An error occurred while retrieving the completion.',
            );
        }
    }

    /**
     * Maps an SDK TransactionCompletion to our domain TransactionCompletion.
     *
     * @param SdkTransactionCompletion $sdkCompletion The SDK completion object.
     * @return TransactionCompletion The domain completion object.
     */
    private function mapToTransactionCompletion(SdkTransactionCompletion $sdkCompletion): TransactionCompletion
    {
        $completion = new TransactionCompletion();

        $completion->id = $sdkCompletion->getId();
        $completion->externalId = $sdkCompletion->getExternalId();
        $completion->linkedTransactionId = $sdkCompletion->getLinkedTransaction();
        if ($sdkCompletion->getState()) {
            $completion->state = State::from((string)$sdkCompletion->getState());
        }

        if ($sdkCompletion->getLineItems()) {
            $completion->lineItems = array_map([$this, 'mapToLineItem'], $sdkCompletion->getLineItems());
        }

        $reason = $sdkCompletion->getFailureReason();
        if ($reason !== null) {
            $completion->failureReason = $this->mapSdkFailureReason($reason);
        }

        $completion->labels = $this->mapToLabels($sdkCompletion->getLabels());

        return $completion;
    }

    /**
     * Maps an SDK TransactionVoid to our domain TransactionVoid.
     *
     * @param SdkTransactionVoid $sdkVoid The SDK void object.
     * @return TransactionVoid The domain void object.
     */
    private function mapToTransactionVoid(SdkTransactionVoid $sdkVoid): TransactionVoid
    {
        $void = new TransactionVoid();

        $void->id = $sdkVoid->getId();
        $void->linkedTransactionId = $sdkVoid->getLinkedTransaction();
        if ($sdkVoid->getState()) {
            $void->state = VoidState::from((string)$sdkVoid->getState());
        }

        $reason = $sdkVoid->getFailureReason();
        if ($reason !== null) {
            $void->failureReason = $this->mapSdkFailureReason($reason);
        }

        $void->labels = $this->mapToLabels($sdkVoid->getLabels());

        return $void;
    }

    /**
     * Voids an authorized transaction.
     *
     * @param int $spaceId The space ID.
     * @param int $transactionId The transaction ID to void.
     * @return TransactionVoid The resulting void domain object.
     * @throws CompletionException If the void fails.
     */
    public function void(
        int $spaceId,
        int $transactionId,
    ): TransactionVoid {
        try {
            // Voids the transaction using the SDK's online void method.
            $sdkVoid = $this->transactionsService->postPaymentTransactionsIdVoidOnline(
                $transactionId,
                $spaceId,
                self::VOID_EXPAND,
            );

            return $this->mapToTransactionVoid($sdkVoid);
        } catch (\Throwable $e) {
            $this->logger->error('Gateway: Failed to void transaction.', [
                'exception' => $e,
                'transactionId' => $transactionId,
                'spaceId' => $spaceId,
            ]);
            throw SdkProvider::wrapException(
                $e,
                CompletionException::class,
                'postPaymentTransactionsIdVoidOnline',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'An error occurred while voiding the transaction.',
            );
        }
    }
}
