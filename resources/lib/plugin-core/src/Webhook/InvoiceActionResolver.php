<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

use Wallee\PluginCore\Transaction\Invoice\State as InvoiceState;
use Wallee\PluginCore\Webhook\Enum\InvoiceAction;

/**
 * Translates an {@see InvoiceState} into the shop action it implies, so platform
 * plugins never have to reason about individual invoice states themselves.
 */
final class InvoiceActionResolver
{
    /**
     * Resolves the shop action implied by an invoice state.
     *
     * - {@see InvoiceAction::MARK_PAID}: the invoice is paid (PAID), or there is
     *   nothing to collect through it (NOT_APPLICABLE).
     * - {@see InvoiceAction::MARK_UNPAID}: the invoice was given up without being
     *   paid (DERECOGNIZED).
     * - {@see InvoiceAction::IGNORE}: any other state (CREATE, OPEN, OVERDUE,
     *   CANCELED), which requires no shop action.
     */
    public function resolve(InvoiceState $state): InvoiceAction
    {
        return match ($state) {
            InvoiceState::PAID, InvoiceState::NOT_APPLICABLE => InvoiceAction::MARK_PAID,
            InvoiceState::DERECOGNIZED => InvoiceAction::MARK_UNPAID,
            default => InvoiceAction::IGNORE,
        };
    }
}
