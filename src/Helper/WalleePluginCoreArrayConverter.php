<?php
namespace Wallee\Helper;

use WhitelabelMachineName\PluginCore\Refund\Refund;
use WhitelabelMachineName\PluginCore\Transaction\Invoice\Invoice;
use WhitelabelMachineName\PluginCore\Transaction\Transaction;

/**
 * DI-bound counterpart to resources/lib/WalleePluginCoreBootstrap.php's
 * *ToArray() converters, producing the exact same plain-array shapes PaymentHelper has
 * always consumed. A separate copy, not a shared one: the sandboxed resources/lib/*.php
 * scripts and this plugin's regular, PSR-4-autoloaded src/ classes are two different
 * autoloading worlds, so the Bootstrap file (manually require_once'd by each sandboxed
 * script) isn't reachable from here. Used by the Phase 5 webhook-processing Commands,
 * which — unlike Phases 1-4's lib scripts — run inside WebhookCronHandler's own DI
 * context and resolve plugin-core services directly rather than through a lib script.
 */
class WalleePluginCoreArrayConverter
{

    public static function transactionToArray(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'version' => $transaction->version,
            'state' => $transaction->state->value,
            'merchantReference' => $transaction->merchantReference,
            'currency' => $transaction->currency,
            'customerId' => $transaction->customerId,
            'authorizationAmount' => $transaction->authorizedAmount,
            'refundedAmount' => $transaction->refundedAmount,
            'metaData' => $transaction->metaData,
            'createdOn' => self::formatDateTime($transaction->createdOn),
            'authorizedOn' => self::formatDateTime($transaction->authorizedOn),
            'completedOn' => self::formatDateTime($transaction->completedOn),
            'failedOn' => self::formatDateTime($transaction->failedOn),
            'userFailureMessage' => $transaction->userFailureMessage?->getDefault() ?: null,
        ];
    }

    public static function refundToArray(Refund $refund, ?Transaction $parentTransaction = null): array
    {
        $result = [
            'id' => $refund->id,
            'state' => $refund->state->value,
            'amount' => $refund->amount,
            'externalId' => $refund->externalId,
            'transactionId' => $refund->transactionId,
            'createdOn' => self::formatDateTime($refund->createdOn),
            'failedOn' => self::formatDateTime($refund->failedOn),
        ];

        if ($parentTransaction !== null) {
            $result['transaction'] = self::transactionToArray($parentTransaction);
        }

        return $result;
    }

    /**
     * Mirrors WalleePluginCoreBootstrap::transactionInvoiceToArray() — see
     * that method's docblock for why the linked transaction's state is a separate,
     * caller-supplied parameter rather than something this method fetches itself.
     */
    public static function transactionInvoiceToArray(Invoice $invoice, ?string $linkedTransactionState = null): array
    {
        return [
            'state' => $invoice->state->value,
            'completion' => [
                'lineItemVersion' => [
                    'transaction' => [
                        'id' => $invoice->linkedTransactionId,
                        'state' => $linkedTransactionState,
                    ],
                ],
            ],
        ];
    }

    private static function formatDateTime(?\DateTimeImmutable $dateTime): ?string
    {
        return $dateTime?->format('Y-m-d\TH:i:sP');
    }
}
