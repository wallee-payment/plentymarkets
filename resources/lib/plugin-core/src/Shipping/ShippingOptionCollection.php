<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Shipping;

use Wallee\PluginCore\SharedKernel\AbstractCollection;

/**
 * Strictly typed, iterable collection of {@see ShippingOption} value objects.
 *
 * @extends AbstractCollection<ShippingOption>
 */
final class ShippingOptionCollection extends AbstractCollection
{
    public function __construct(ShippingOption ...$items)
    {
        $this->items = array_values($items);
    }

    /**
     * Finds the option with the given identifier.
     *
     * @param string $id The option identifier to look up, matched exactly. Shipping option IDs
     *        are opaque shop-defined strings, so no case folding is applied — 'DHL' and 'dhl' may
     *        legitimately be two different methods.
     * @return ShippingOption|null The matching option, or null when this collection has none.
     */
    public function findById(string $id): ?ShippingOption
    {
        foreach ($this->items as $option) {
            if ($option->id === $id) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Finds the option the customer currently has chosen in the wallet.
     *
     * A quoted set that the customer has not acted on yet has no selected option, which is an
     * ordinary outcome reported as null. Should more than one option be flagged as selected — a
     * shop bug, or an API surprise — the first is returned, because a single answer is what every
     * caller needs and picking one deterministically beats failing at read time.
     *
     * @return ShippingOption|null The selected option, or null when none is selected.
     */
    public function findSelected(): ?ShippingOption
    {
        foreach ($this->items as $option) {
            if ($option->selected) {
                return $option;
            }
        }

        return null;
    }
}
