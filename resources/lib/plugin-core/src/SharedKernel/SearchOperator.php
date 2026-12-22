<?php

declare(strict_types=1);

namespace Wallee\PluginCore\SharedKernel;

/**
 * How a search filter compares a field with its value.
 */
enum SearchOperator: string
{
    /**
     * Whether the operator compares against a value (every operator except IS_NULL and IS_NOT_NULL).
     */
    public function takesValue(): bool
    {
        return $this !== self::IS_NULL && $this !== self::IS_NOT_NULL;
    }
    case CONTAINS = 'CONTAINS';
    case EQUALS = 'EQUALS';
    case EQUALS_IGNORE_CASE = 'EQUALS_IGNORE_CASE';
    case GREATER_THAN = 'GREATER_THAN';
    case GREATER_THAN_OR_EQUAL = 'GREATER_THAN_OR_EQUAL';
    case IS_NOT_NULL = 'IS_NOT_NULL';
    case IS_NULL = 'IS_NULL';
    case LESS_THAN = 'LESS_THAN';
    case LESS_THAN_OR_EQUAL = 'LESS_THAN_OR_EQUAL';
    case NOT_CONTAINS = 'NOT_CONTAINS';
    case NOT_EQUALS = 'NOT_EQUALS';
    case NOT_EQUALS_IGNORE_CASE = 'NOT_EQUALS_IGNORE_CASE';
}
