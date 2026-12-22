<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV2;

use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;

/**
 * Builds the search `query` and `order` strings from a search criteria's filters and sorting.
 *
 * Terms are separated by spaces, which the API reads as AND. Strings and dates are always
 * quoted, since a bare value may not contain whitespace or special characters ('-', ':', '+').
 */
final class SearchQueryBuilder
{
    /**
     * @param array<array-key, mixed> $filters `'field' => value` entries (equality) and SearchFilter
     *        entries, all AND-ed.
     * @return string The query, empty when there are no filters.
     * @throws \InvalidArgumentException If an entry is neither keyed by a field name nor a SearchFilter,
     *         or a value cannot be quoted.
     */
    public static function query(array $filters): string
    {
        $terms = [];
        foreach ($filters as $key => $entry) {
            if ($entry instanceof SearchFilter) {
                $terms[] = self::term($entry->field, $entry->operator, $entry->value);
                continue;
            }
            if (!is_string($key)) {
                throw new \InvalidArgumentException(
                    "Search filter #{$key} is neither a SearchFilter nor keyed by a field name.",
                );
            }
            if ($entry !== null && !is_scalar($entry) && !$entry instanceof \DateTimeInterface) {
                throw new \InvalidArgumentException("Search filter '{$key}' has a value that is not a scalar or a date.");
            }
            // A 'field' => null entry asks for a missing value.
            $terms[] = $entry === null
                ? self::term($key, SearchOperator::IS_NULL, null)
                : self::term($key, SearchOperator::EQUALS, $entry);
        }

        return implode(' ', $terms);
    }

    /**
     * @return string|null 'field:DIRECTION', DESC unless 'ASC' is asked for; null without a sort field.
     */
    public static function order(?string $sortField, ?string $sortOrder): ?string
    {
        if ($sortField === null) {
            return null;
        }

        return $sortField . ':' . (strtoupper($sortOrder ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC');
    }

    private static function term(string $field, SearchOperator $operator, string|int|float|bool|\DateTimeInterface|null $value): string
    {
        [$negate, $comparator] = match ($operator) {
            SearchOperator::EQUALS, SearchOperator::EQUALS_IGNORE_CASE => [false, ':'],
            SearchOperator::NOT_EQUALS, SearchOperator::NOT_EQUALS_IGNORE_CASE => [true, ':'],
            SearchOperator::GREATER_THAN => [false, ':>'],
            SearchOperator::GREATER_THAN_OR_EQUAL => [false, ':>='],
            SearchOperator::LESS_THAN => [false, ':<'],
            SearchOperator::LESS_THAN_OR_EQUAL => [false, ':<='],
            SearchOperator::CONTAINS => [false, ':~'],
            SearchOperator::NOT_CONTAINS => [true, ':~'],
            SearchOperator::IS_NULL => [false, ':*'],
            SearchOperator::IS_NOT_NULL => [true, ':*'],
        };

        $term = ($negate ? '-' : '') . $field . $comparator;

        return $operator->takesValue() ? $term . self::value($field, $value) : $term;
    }

    private static function value(string $field, string|int|float|bool|\DateTimeInterface|null $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }

        $text = $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : (string)$value;
        if (!str_contains($text, '"')) {
            return '"' . $text . '"';
        }
        if (!str_contains($text, "'")) {
            return "'" . $text . "'";
        }

        throw new \InvalidArgumentException(
            "Search value for '{$field}' contains both single and double quotes and cannot be searched for.",
        );
    }
}
