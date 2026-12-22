<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

use Wallee\PluginCore\Transaction\State as TransactionState;
use Wallee\PluginCore\Webhook\Enum\LifecycleAction;

/**
 * Translates a {@see TransactionState} into the shop-lifecycle action it
 * implies, so platform plugins never have to reason about individual
 * gateway states themselves.
 */
final class TransactionActionResolver
{
    /**
     * Resolves the shop-lifecycle action implied by a transaction state.
     *
     * - {@see LifecycleAction::AUTHORIZE}: payment is authorized (AUTHORIZED)
     *   — time to send the order confirmation.
     * - {@see LifecycleAction::FULFILL}: the payment is captured and the
     *   order may be delivered (FULFILL) — time to generate the invoice and
     *   ship.
     * - {@see LifecycleAction::CANCEL_ORDER}: the order must not be delivered
     *   (FAILED, VOIDED, DECLINE). With DECLINE, the payment was captured.
     * - {@see LifecycleAction::IGNORE}: an intermediate or tracking-only
     *   state (CREATE, PENDING, CONFIRMED, PROCESSING, COMPLETED) that
     *   requires no shop action. COMPLETED is captured, but whether the
     *   order may be delivered is not decided yet: it still becomes FULFILL
     *   or DECLINE.
     *
     * Note: {@see TransactionState::isPaidLike()} groups AUTHORIZED,
     * COMPLETED and FULFILL together, which is too coarse here, so this uses
     * an explicit match instead.
     */
    public function resolve(TransactionState $state): LifecycleAction
    {
        return match ($state) {
            TransactionState::AUTHORIZED => LifecycleAction::AUTHORIZE,
            TransactionState::FULFILL => LifecycleAction::FULFILL,
            TransactionState::FAILED, TransactionState::VOIDED, TransactionState::DECLINE => LifecycleAction::CANCEL_ORDER,
            default => LifecycleAction::IGNORE,
        };
    }
}
