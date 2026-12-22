<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund;

use Wallee\PluginCore\Refund\LineItem\LineItemReductionCollection;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;

interface RefundGatewayInterface extends RequestHeaderAwareInterface
{
    /**
     * Sends a refund.
     *
     * @param int $spaceId The space ID.
     * @param RefundContext $context The refund to create.
     * @param LineItemReductionCollection $reductions What to take off the line items; empty to
     *        refund the context's amount without line items.
     * @return Refund The refund.
     */
    public function refund(int $spaceId, RefundContext $context, LineItemReductionCollection $reductions): Refund;

    /**
     * Fetches a single refund by its ID.
     *
     * Useful for webhook processing, where the payload carries a refund ID
     * but no transaction ID.
     *
     * @param int $spaceId The space ID.
     * @param int $refundId The refund ID.
     * @return Refund The refund.
     */
    public function findById(int $spaceId, int $refundId): Refund;

    public function findByTransaction(int $spaceId, int $transactionId): RefundCollection;
}
