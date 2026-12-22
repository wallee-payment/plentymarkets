<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Refund\LineItem;

use Wallee\PluginCore\SharedKernel\AbstractCollection;

/**
 * Strictly typed, iterable collection of {@see LineItemReduction} entities.
 *
 * @internal
 *
 * @extends AbstractCollection<LineItemReduction>
 */
final class LineItemReductionCollection extends AbstractCollection
{
    public function __construct(LineItemReduction ...$items)
    {
        $this->items = array_values($items);
    }
}
