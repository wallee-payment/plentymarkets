<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Transaction\Invoice;

use Wallee\PluginCore\State\ValidatesStateTransitions;

enum State: string
{
    use ValidatesStateTransitions;

    case CREATE = 'CREATE';
    case OPEN = 'OPEN';
    case OVERDUE = 'OVERDUE';
    case CANCELED = 'CANCELED';
    case PAID = 'PAID';
    case DERECOGNIZED = 'DERECOGNIZED';
    case NOT_APPLICABLE = 'NOT_APPLICABLE';

    /**
     * Whether the shop should hold back a new capture request because of this invoice.
     *
     * Every capture creates an invoice. While it is OPEN or OVERDUE, a capture has
     * already gone through and its invoice is waiting for payment, so requesting another
     * capture for the same order would capture twice. PAID, CANCELED, DERECOGNIZED and
     * NOT_APPLICABLE are settled.
     *
     * This is a safeguard for the shop: the Wallee Portal itself does not
     * refuse a capture because of an invoice.
     */
    public function blocksCapture(): bool
    {
        return match ($this) {
            self::OPEN, self::OVERDUE => true,
            default => false,
        };
    }

    public static function getTransitionMap(): array
    {
        return [
            'initial' => [
                self::CREATE->value,
            ],
            'transitions' => [
                self::CREATE->value     => [self::OPEN->value, self::NOT_APPLICABLE->value, self::OVERDUE->value, self::PAID->value],
                self::OPEN->value       => [self::OVERDUE->value, self::PAID->value, self::DERECOGNIZED->value, self::CANCELED->value],
                self::OVERDUE->value    => [self::PAID->value, self::DERECOGNIZED->value, self::CANCELED->value],
            ],
            'final' => [
                self::CANCELED->value,
                self::PAID->value,
                self::DERECOGNIZED->value,
                self::NOT_APPLICABLE->value,
            ],
            'any_to' => [
                self::DERECOGNIZED->value,
                self::CANCELED->value,
            ],
            'sequence' => [
                self::CREATE->value,
                self::OPEN->value,
                self::OVERDUE->value,
                self::PAID->value,
            ],
        ];
    }
}
