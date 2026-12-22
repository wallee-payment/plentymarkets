<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Void;

use Wallee\PluginCore\Charge\Attempt\Label;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * Domain object representing a Transaction Void.
 *
 * This object decouples the domain layer from the underlying SDK models and enables
 * localization of void failure reasons for the consumer.
 */
class TransactionVoid
{
    use JsonStringableTrait;

    /**
     * @var LocalizedString|null The localized failure reason provided by the gateway if the void failed.
     */
    public ?LocalizedString $failureReason = null;

    /**
     * @var int The void ID.
     */
    public int $id;

    /**
     * @var list<Label> The labels reported for this void, in the order the
     *      API returned them.
     */
    public array $labels = [];

    /**
     * @var int The ID of the voided transaction.
     */
    public int $linkedTransactionId;

    /**
     * @var State The state of the void operation.
     */
    public State $state;
}
