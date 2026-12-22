<?php

declare(strict_types=1);

namespace Wallee\PluginCore\LineItem\Exception;

use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\AbstractDomainException;

/**
 * Thrown when a line item has no unique ID: the API identifies every line by it.
 */
class MissingUniqueIdException extends AbstractDomainException
{
    /**
     * @param int $position The line item's position in the collection, counted from 1.
     * @param string $name The line item's name, to tell which line it is.
     */
    public function __construct(int $position, string $name)
    {
        parent::__construct(
            "Line item {$position} ('{$name}') has no unique ID.",
            new LocalizedString('A line item has no unique ID.'),
        );
    }
}
