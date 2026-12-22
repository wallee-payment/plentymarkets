<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Void;

use Wallee\PluginCore\SharedKernel\AbstractCollection;

/**
 * Strictly typed, iterable collection of {@see TransactionVoid} entities.
 *
 * @extends AbstractCollection<TransactionVoid>
 */
final class TransactionVoidCollection extends AbstractCollection
{
    public function __construct(TransactionVoid ...$items)
    {
        $this->items = array_values($items);
    }

    public function first(): ?TransactionVoid
    {
        return $this->items[0] ?? null;
    }
}
