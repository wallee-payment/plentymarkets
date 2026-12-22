<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook\Enum;

use Wallee\PluginCore\Webhook\InvoiceActionResolver;

/**
 * Represents the shop actions an invoice state implies.
 *
 * Resolved from a Transaction\Invoice\State by {@see InvoiceActionResolver}.
 */
enum InvoiceAction
{
    /** A tracking-only or intermediate state; no shop action is needed. */
    case IGNORE;

    /** The invoice is settled; the shop should mark the order as paid. */
    case MARK_PAID;

    /**
     * The invoice will not be paid; the shop should stop treating the order as paid or
     * awaiting payment. The goods may already have been delivered.
     */
    case MARK_UNPAID;
}
