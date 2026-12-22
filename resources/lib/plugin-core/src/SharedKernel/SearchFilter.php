<?php

declare(strict_types=1);

namespace Wallee\PluginCore\SharedKernel;

/**
 * One condition of a search: a field, how to compare it, and the value to compare it with.
 *
 * All filters of a search must match (they are AND-ed). Several filters may name the same
 * field, e.g. a date range as GREATER_THAN_OR_EQUAL plus LESS_THAN.
 *
 * Date values are compared as ISO 8601 date-times including their UTC offset.
 */
final class SearchFilter
{
    /**
     * @param string $field The field to compare, e.g. 'merchantReference' or 'transaction.id'.
     * @param SearchOperator $operator How to compare it.
     * @param string|int|float|bool|\DateTimeInterface|null $value The value to compare with. Required for every
     *        operator except IS_NULL and IS_NOT_NULL, which take none.
     * @throws \InvalidArgumentException If the field is empty, or the value does not suit the operator.
     */
    public function __construct(
        public readonly string $field,
        public readonly SearchOperator $operator,
        public readonly string|int|float|bool|\DateTimeInterface|null $value = null,
    ) {
        if (trim($field) === '') {
            throw new \InvalidArgumentException('A search filter needs a field name.');
        }

        if (!$operator->takesValue()) {
            if ($value !== null) {
                throw new \InvalidArgumentException(
                    "Search operator {$operator->value} on '{$field}' takes no value.",
                );
            }
            return;
        }

        if ($value === null) {
            throw new \InvalidArgumentException(
                "Search operator {$operator->value} on '{$field}' needs a value; use IS_NULL or IS_NOT_NULL to match a missing one.",
            );
        }

        if (($operator === SearchOperator::CONTAINS || $operator === SearchOperator::NOT_CONTAINS) && !is_string($value)) {
            throw new \InvalidArgumentException(
                "Search operator {$operator->value} on '{$field}' needs a string value.",
            );
        }

        if ($this->isOrdering($operator) && is_bool($value)) {
            throw new \InvalidArgumentException(
                "Search operator {$operator->value} on '{$field}' cannot compare a boolean.",
            );
        }
    }

    private function isOrdering(SearchOperator $operator): bool
    {
        return match ($operator) {
            SearchOperator::GREATER_THAN,
            SearchOperator::GREATER_THAN_OR_EQUAL,
            SearchOperator::LESS_THAN,
            SearchOperator::LESS_THAN_OR_EQUAL => true,
            default => false,
        };
    }
}
