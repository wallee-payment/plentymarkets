<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Invoice;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\SearchFilter;

/**
 * Data Transfer Object for transaction invoice search criteria.
 */
class InvoiceSearchCriteria
{
    use JsonStringableTrait;

    /**
     * @param int|null $limit The maximum number of results to return.
     * @param string|null $sortField The field to sort by.
     * @param string|null $sortOrder The sort order ('ASC' or 'DESC').
     * @param array<array-key, string|int|float|bool|SearchFilter|null> $filters The conditions every result must
     *        match (AND-ed). A `'field' => value` entry means the field equals the value (e.g. ['state' => 'PAID']);
     *        a SearchFilter entry compares with its own operator. Both forms can be mixed, and several
     *        SearchFilter entries may name the same field (e.g. a date range).
     */
    public function __construct(
        public ?int $limit = null,
        public ?string $sortField = 'id',
        public ?string $sortOrder = 'DESC',
        /** @var array<array-key, string|int|float|bool|SearchFilter|null> */
        public array $filters = [],
    ) {
    }
}
