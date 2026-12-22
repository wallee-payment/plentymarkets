<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV2;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Refund\Exception\RefundException;
use Wallee\PluginCore\Refund\LineItem\LineItemReductionCollection;
use Wallee\PluginCore\Refund\Refund;
use Wallee\PluginCore\Refund\RefundCollection;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\RefundGatewayInterface;
use Wallee\PluginCore\Refund\State as StateEnum;
use Wallee\PluginCore\Sdk\DateTimeMapperTrait;
use Wallee\PluginCore\Sdk\FailureReasonMapperTrait;
use Wallee\PluginCore\Sdk\LabelMapperTrait;
use Wallee\PluginCore\Sdk\LineItemMapperTrait;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\SearchPaginationTrait;
use Wallee\PluginCore\Sdk\StateMapperTrait;
use Wallee\Sdk\Model\LineItemReductionCreate as SdkLineItemReductionCreate;
use Wallee\Sdk\Model\Refund as SdkRefund;
use Wallee\Sdk\Model\RefundCreate as SdkRefundCreate;
use Wallee\Sdk\Model\RefundType as SdkRefundType;
use Wallee\Sdk\Service\RefundsService as SdkRefundService;

#[LogContext(domain: 'refund')]
class RefundGateway implements RefundGatewayInterface
{
    use RequestHeaderAwareTrait;
    use DomainLoggerTrait;
    use DateTimeMapperTrait;
    use FailureReasonMapperTrait;
    use LabelMapperTrait;
    use LineItemMapperTrait;
    use SearchPaginationTrait;
    use StateMapperTrait;
    /**
     * Related entities this API omits from a refund unless they are expanded.
     */
    private const EXPAND = ['labels', 'lineItems', 'reducedLineItems', 'transaction'];

    public function __construct(
        private SdkProvider $sdkProvider,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    public function findByTransaction(int $spaceId, int $transactionId): RefundCollection
    {
        // V2 Search: using query string 'transaction.id:<id>'
        // SEARCH for refunds linked to the transaction using the 'query' filter.
        $query = "transaction.id:$transactionId";

        try {
            // A transaction can carry more refunds than one page holds, so page
            // through the search rather than trusting the first response to be whole.
            $refunds = [];

            $sdkRefunds = $this->paginateSearch(
                function (int $offset) use ($spaceId, $query): object {
                    return $this->sdkProvider->getService(SdkRefundService::class)->getPaymentRefundsSearch(
                        $spaceId,
                        self::EXPAND,
                        SdkProvider::MAX_PAGE_SIZE,
                        $offset,
                        null,
                        $query,
                    );
                },
            );

            foreach ($sdkRefunds as $sdkRefund) {
                $refunds[] = $this->mapToRefund($sdkRefund, $transactionId);
            }

            return new RefundCollection(...$refunds);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Failed to find refunds for transaction.',
                [
                    'errorMessage' => $e->getMessage(),
                    'exception' => $e,
                    'spaceId' => $spaceId,
                    'transactionId' => $transactionId,
                ],
            );
            throw SdkProvider::wrapException(
                $e,
                RefundException::class,
                'getPaymentRefundsSearch',
                ['spaceId' => $spaceId, 'transactionId' => $transactionId],
                'An error occurred while retrieving refunds.',
            );
        }
    }

    public function refund(int $spaceId, RefundContext $context, LineItemReductionCollection $reductions): Refund
    {
        $this->logger->debug("Preparing refund.", [
            'transactionId' => $context->transactionId,
            'amount' => $context->amount,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkRefundCreate = new SdkRefundCreate();
            $sdkRefundCreate->setTransaction($context->transactionId);
            // Without an amount, the API computes it from the line item reductions.
            if ($context->amount !== null) {
                $sdkRefundCreate->setAmount($context->amount);
            }
            $sdkRefundCreate->setMerchantReference($context->merchantReference);
            // The API answers a repeated external ID with the original refund.
            $sdkRefundCreate->setExternalId($context->externalId);
            $sdkRefundCreate->setType(match ($context->type->value) {
                'MERCHANT_INITIATED_ONLINE' => SdkRefundType::MERCHANT_INITIATED_ONLINE,
                'MERCHANT_INITIATED_OFFLINE' => SdkRefundType::MERCHANT_INITIATED_OFFLINE,
                'CUSTOMER_INITIATED_AUTOMATIC' => SdkRefundType::CUSTOMER_INITIATED_AUTOMATIC,
                'CUSTOMER_INITIATED_MANUAL' => SdkRefundType::CUSTOMER_INITIATED_MANUAL,
                default => SdkRefundType::MERCHANT_INITIATED_ONLINE,
            });

            if (!$reductions->isEmpty()) {
                $sdkReductions = [];
                foreach ($reductions as $reduction) {
                    $this->logger->debug("Adding refund line item reduction.", [
                        'uniqueId' => $reduction->uniqueId,
                        'quantity' => $reduction->quantity,
                        'unitPrice' => $reduction->unitPrice,
                    ]);

                    $sdkReduction = new SdkLineItemReductionCreate();
                    $sdkReduction->setLineItemUniqueId($reduction->uniqueId);
                    $sdkReduction->setQuantityReduction($reduction->quantity);
                    $sdkReduction->setUnitPriceReduction($reduction->unitPrice);
                    $sdkReductions[] = $sdkReduction;
                }
                $sdkRefundCreate->setReductions($sdkReductions);
            }

            $this->logger->debug("Refund Create Payload", [
                'amount' => $sdkRefundCreate->getAmount(),
                'reductions_count' => count($sdkRefundCreate->getReductions() ?? []),
            ]);

            $sdkRefund = $this->sdkProvider->getService(SdkRefundService::class)->postPaymentRefunds($spaceId, $sdkRefundCreate, self::EXPAND);

            $this->logger->debug("Refund created successfully.", [
                'refundId' => $sdkRefund->getId(),
                'state' => $sdkRefund->getState(),
                'transactionId' => $context->transactionId,
                'spaceId' => $spaceId,
            ]);

            return $this->mapToRefund($sdkRefund, $context->transactionId);
        } catch (\Throwable $e) {
            $this->logger->error("Refund failed.", [
                'transactionId' => $context->transactionId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
            $exception = SdkProvider::wrapException(
                $e,
                RefundException::class,
                'postPaymentRefunds',
                ['spaceId' => $spaceId, 'transactionId' => $context->transactionId],
                'An error occurred while processing the refund.',
            );


            throw $exception;
        }
    }

    public function findById(int $spaceId, int $refundId): Refund
    {
        $this->logger->debug("Reading refund.", [
            'refundId' => $refundId,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkRefund = $this->sdkProvider->getService(SdkRefundService::class)->getPaymentRefundsId(
                $refundId,
                $spaceId,
                self::EXPAND,
            );
            return $this->mapToRefund($sdkRefund, (int)$sdkRefund->getTransaction()?->getId());
        } catch (\Throwable $e) {
            $this->logger->error(
                'Failed to read refund.',
                [
                    'errorMessage' => $e->getMessage(),
                    'exception' => $e,
                    'refundId' => $refundId,
                    'spaceId' => $spaceId,
                ],
            );
            throw SdkProvider::wrapException(
                $e,
                RefundException::class,
                'getPaymentRefundsId',
                ['spaceId' => $spaceId, 'refundId' => $refundId],
                'An error occurred while retrieving the refund.',
            );
        }
    }

    private function mapToRefund(SdkRefund $sdkRefund, int $transactionId): Refund
    {
        $refund = new Refund();
        $refund->id = (int)$sdkRefund->getId();
        $refund->amount = (float)$sdkRefund->getAmount();
        $refund->transactionId = $transactionId;
        $refund->externalId = $sdkRefund->getExternalId();
        // A refund is always in the currency of its transaction; the API reports it only
        // when the transaction is expanded.
        $currency = $sdkRefund->getTransaction()?->getCurrency();
        $refund->currency = $currency !== null ? new CurrencyCode($currency) : null;

        // Unknown: PENDING, so the refund is not reported as successful.
        $refund->state = $this->mapApiState(
            StateEnum::class,
            $sdkRefund->getState(),
            StateEnum::PENDING,
            'refund',
            ['refundId' => $sdkRefund->getId(), 'transactionId' => $transactionId],
        );

        $reason = $sdkRefund->getFailureReason();
        if ($reason !== null) {
            $refund->failureReason = $this->mapSdkFailureReason($reason);
        }

        $refund->createdOn = $this->toDateTimeImmutable($sdkRefund->getCreatedOn());
        $refund->failedOn = $this->toDateTimeImmutable($sdkRefund->getFailedOn());

        // The SDK's line items carry the reductions applied by this refund.
        $sdkLineItems = $sdkRefund->getLineItems();
        if (!empty($sdkLineItems)) {
            $refund->lineItems = new LineItemCollection(...array_map([$this, 'mapToLineItem'], $sdkLineItems));
        }

        // The reduced line items carry the post-refund cart state. An empty list is a real
        // answer (nothing left to refund), distinct from null (not reported).
        $sdkReducedLineItems = $sdkRefund->getReducedLineItems();
        if ($sdkReducedLineItems !== null) {
            $refund->reducedLineItems = new LineItemCollection(...array_map([$this, 'mapToLineItem'], $sdkReducedLineItems));
        }

        $refund->labels = $this->mapToLabels($sdkRefund->getLabels());

        return $refund;
    }

}
