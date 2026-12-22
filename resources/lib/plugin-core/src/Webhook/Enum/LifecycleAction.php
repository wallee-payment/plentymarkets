<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook\Enum;

/**
 * The shop-lifecycle action a gateway state transition implies, independent
 * of which specific state triggered it.
 *
 * Resolvers (e.g. {@see \Wallee\PluginCore\Webhook\TransactionActionResolver})
 * translate a domain state into one of these cases, so platform plugins
 * never have to reason about individual gateway states themselves.
 */
enum LifecycleAction
{
    /** Payment is authorized; the shop should send the order confirmation. */
    case AUTHORIZE;

    /**
     * The order must not be delivered: the payment failed, was voided, or was declined
     * after the capture. The shop should cancel the order.
     */
    case CANCEL_ORDER;

    /** The payment is captured and the order may be delivered; the shop should generate the invoice and ship. */
    case FULFILL;

    /** A tracking-only or intermediate state; no shop action is needed. */
    case IGNORE;
}
