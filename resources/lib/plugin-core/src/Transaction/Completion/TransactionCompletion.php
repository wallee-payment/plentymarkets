<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Completion;

use Wallee\PluginCore\Charge\Attempt\Label;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * Domain object representing a Transaction Completion (capture).
 *
 * This is a pure PHP object with no SDK dependencies.
 */
class TransactionCompletion
{
    use JsonStringableTrait;

    /**
     * @var int The completion ID.
     */
    public int $id;

    /**
     * @var int The ID of the transaction being captured.
     */
    public int $linkedTransactionId;

    /**
     * @var State The completion state.
     */
    public State $state;

    /**
     * @var array<LineItem>|null The line items to capture (null for full capture).
     */
    public ?array $lineItems = null;

    /**
     * @var string|null The capture's idempotency key: the `externalId` of the
     *      {@see CaptureRequest} that created it. For a full capture, the API
     *      generates one.
     */
    public ?string $externalId = null;

    /**
     * @var LocalizedString|null The localized failure reason from the API.
     */
    public ?LocalizedString $failureReason = null;

    /**
     * @var list<Label> The labels reported for this completion, in the order the
     *      API returned them.
     */
    public array $labels = [];
}
