<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\LineItemVersion;

use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * The result of changing an authorized transaction's line items.
 */
readonly class TransactionLineItemVersion
{
    use JsonStringableTrait;

    /**
     * @param int $id The ID of this line item version.
     * @param int $linkedTransactionId The ID of the transaction the line items belong to.
     * @param State $state Whether the new line items already apply.
     * @param float $amount The total of the new line items, including tax.
     * @param LocalizedString|null $failureReason Why the change failed, or null when none was reported.
     */
    public function __construct(
        public int $id,
        public int $linkedTransactionId,
        public State $state,
        public float $amount,
        public ?LocalizedString $failureReason = null,
    ) {
    }
}
