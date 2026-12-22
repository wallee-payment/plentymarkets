<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund;

use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * The standardized input required to create a refund.
 */
class RefundContext
{
    use JsonStringableTrait;

    /**
     * @param int $transactionId
     * @param float|null $amount The amount to refund. Required for an amount-only refund.
     *                         For a line-item refund, leave it null: the amount is computed from
     *                         the line items, and the refund reports the amount refunded in
     *                         {@see Refund::$amount}. When given, it must match the sum of the
     *                         line items.
     * @param string $merchantReference
     * @param Type $type
     * @param string $externalId Your ID for this refund, 1 to 100 characters. Send the same ID when
     *                         you retry the refund, for example after a timeout, so the customer is not
     *                         refunded twice. Use a new one for every other refund: derive it from
     *                         something stable in your shop, such as the credit note's ID.
     * @param RefundLineItemCollection $lineItems The line items to refund; empty for an
     *                         amount-only refund.
     * @param bool $allowAmountOnlyFallback When the amount does not match the line items, refund the
     *                         amount without line items instead of rejecting the refund. Every
     *                         other check still applies first. Has no effect without an amount.
     * @throws \InvalidArgumentException If $externalId is empty or longer than 100 characters.
     */
    public function __construct(
        public readonly int $transactionId,
        public readonly ?float $amount,
        public readonly string $merchantReference,
        public readonly Type $type,
        public readonly string $externalId,
        public readonly RefundLineItemCollection $lineItems = new RefundLineItemCollection(),
        public readonly bool $allowAmountOnlyFallback = false,
    ) {
        $length = mb_strlen($externalId);
        if ($length < 1 || $length > 100) {
            throw new \InvalidArgumentException("externalId must be 1 to 100 characters long. Got $length.");
        }
    }

    /**
     * Returns a copy of this context with every line item removed.
     *
     * Turns a line-item refund into an amount-only refund: the transaction, amount,
     * merchant reference, type, external ID and fallback option are kept as they are.
     */
    public function withoutLineItems(): self
    {
        return new self(
            transactionId: $this->transactionId,
            amount: $this->amount,
            merchantReference: $this->merchantReference,
            type: $this->type,
            externalId: $this->externalId,
            lineItems: new RefundLineItemCollection(),
            allowAmountOnlyFallback: $this->allowAmountOnlyFallback,
        );
    }
}
