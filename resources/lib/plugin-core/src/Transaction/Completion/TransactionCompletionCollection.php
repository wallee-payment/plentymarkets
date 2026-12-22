<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Completion;

use Wallee\PluginCore\SharedKernel\AbstractCollection;

/**
 * Strictly typed, iterable collection of {@see TransactionCompletion} entities.
 *
 * @extends AbstractCollection<TransactionCompletion>
 */
final class TransactionCompletionCollection extends AbstractCollection
{
    public function __construct(TransactionCompletion ...$items)
    {
        $this->items = array_values($items);
    }

    public function first(): ?TransactionCompletion
    {
        return $this->items[0] ?? null;
    }
}
