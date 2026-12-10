<?php
namespace Wallee\Services;

use Plenty\Modules\Cron\Contracts\CronHandler;
use Plenty\Plugin\Log\Loggable;
use Wallee\Contracts\WebhookRepositoryContract;
use Wallee\Helper\PaymentHelper;

class WebhookCronHandler extends CronHandler
{

    use Loggable;

    /**
     *
     * @var PaymentHelper
     */
    private $paymentHelper;

    /**
     *
     * @var PaymentService
     */
    private $paymentService;

    /**
     *
     * @var WalleeSdkService
     */
    private $sdkService;

    /**
     *
     * @var WebhookRepositoryContract
     */
    private $webhookRepository;

    /**
     * PaymentController constructor.
     *
     * Every dependency here is a plain Plenty-native or this-plugin-own class — none of
     * them construct a plugin-core object in their own constructor. That's deliberate:
     * plugin-core (a plugin.json "dependencies" package) is only visible to sandboxed
     * resources/lib/*.php scripts, never to this plugin's own DI container — confirmed
     * both by a real deploy failure ("Target class [...PluginCore\Transaction\
     * TransactionService] does not exist") and by cross-checking a real sibling plugin
     * that references its own vendored SDK exclusively from resources/lib/*.php,
     * never from src/*.php. See the migration spec's D39-D41 for the full investigation.
     *
     * @param PaymentHelper $paymentHelper
     * @param PaymentService $paymentService
     * @param WalleeSdkService $sdkService
     * @param WebhookRepositoryContract $webhookRepository
     */
    public function __construct(
        PaymentHelper $paymentHelper,
        PaymentService $paymentService,
        WalleeSdkService $sdkService,
        WebhookRepositoryContract $webhookRepository
    ) {
        $this->paymentHelper = $paymentHelper;
        $this->paymentService = $paymentService;
        $this->sdkService = $sdkService;
        $this->webhookRepository = $webhookRepository;
    }

    public function handle()
    {
        $this->getLogger(__METHOD__)->error('Wallee::WebhookCronHandlerStarted', []);

        // Ensure the Wallee-side webhook listeners exist. We cannot do it when saving the configuration, so this is the next best place.
        // This is a no-op if the listeners already exist, so it is safe to call on every cron run.
        try {
            $this->paymentService->createWebhook();
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::CronWebhookEnsureFailed', [
                'message' => $e->getMessage(),
            ]);
        }

        $twoDaysAgo = time() - (2 * 24 * 60 * 60);

        $queuedWebhooks = $this->webhookRepository->getWebhookList();
        // error(), not info() — Plenty's log viewer only guarantees a message renders at
        // error level; info/debug silently fail to display without a registered
        // translation, confirmed by direct observation on a real deployment. Every
        // log call below uses error() for the same reason, not because these are errors.
        $this->getLogger(__METHOD__)->error('Wallee::WebhookQueueSize', [
            'count' => count($queuedWebhooks),
        ]);

        foreach ($queuedWebhooks as $webhook) {
            try {
                // If a webhook has been in the queue for more than 2 days, it is considered stale
                // (e.g. from an old or inactive developer space) and is removed to prevent queue bloat.
                if ($webhook->createdAt < $twoDaysAgo) {
                    $this->getLogger(__METHOD__)->error(
                        'Wallee::DeletingStaleWebhook',
                        [
                            'webhookId' => $webhook->id,
                            'createdAt' => $webhook->createdAt,
                        ],
                    );
                    $this->webhookRepository->deleteWebhook($webhook->id);
                    continue;
                }

                $technicalName = $this->resolveTechnicalName($webhook->listenerEntityTechnicalName);
                if ($technicalName === null) {
                    // Not one of the three entities this plugin registers listeners for —
                    // leave the row queued, same as the old if/elseif's silent fall-through.
                    $this->getLogger(__METHOD__)->error('Wallee::UnrecognizedWebhookTechnicalName', [
                        'webhookId' => $webhook->id,
                        'listenerEntityTechnicalName' => $webhook->listenerEntityTechnicalName,
                    ]);
                    continue;
                }

                $this->getLogger(__METHOD__)->error(
                    'Wallee::processWebhook',
                    [
                        'id' => $webhook->id,
                        'listenerEntityTechnicalName' => $webhook->listenerEntityTechnicalName,
                        'entityId' => $webhook->entityId,
                        'spaceId' => $webhook->spaceId,
                    ],
                );

                // Re-fetch the authoritative current state from the gateway (via a sandboxed
                // lib script - see fetchEntity()) rather than trusting the queued payload.
                $entityArray = $this->fetchEntity($technicalName, $webhook->entityId, $webhook->spaceId);
                $remoteState = $entityArray['state'];

                $lastProcessedState = $this->webhookRepository->getLastProcessedState($technicalName, $webhook->entityId);

                // getTransitionPath() itself needs plugin-core's WebhookListener enum and
                // StateValidator, so it also has to run inside the sandbox - a second,
                // tiny lib-script call, not foldable into fetchEntity() above since the
                // gateway fetch and the transition computation are independent concerns.
                $transitionResult = $this->sdkService->call('getWebhookTransitionPath', [
                    'listenerEntityTechnicalName' => $technicalName,
                    'lastProcessedState' => $lastProcessedState,
                    'remoteState' => $remoteState,
                ]);
                $transitionPath = $transitionResult['transitionPath'] ?? null;

                if ($transitionPath === null && $lastProcessedState === null) {
                    // No prior recorded state for this entity at all - expected for every
                    // transaction that already existed before WebhookEntityState persistence
                    // went live (D32/D41), since it has no history for anything older than
                    // that. plugin-core's StateValidator only accepts a true "initial" state
                    // (e.g. CREATE) when there's no baseline, which would otherwise drop the
                    // webhook here without ever calling PaymentHelper - silently leaving the
                    // order unpaid. Treat the current remote state as the bootstrap point
                    // instead, matching the pre-Phase-5 behavior of always applying whatever
                    // the gateway currently reports.
                    $transitionPath = [$remoteState];
                }

                if ($transitionPath === null) {
                    // Genuinely impossible/backward transition with a real prior state on
                    // record - nothing to apply and retrying won't change that.
                    $this->getLogger(__METHOD__)->error('Wallee::ImpossibleWebhookTransition', [
                        'webhookId' => $webhook->id,
                        'listenerEntityTechnicalName' => $technicalName,
                        'entityId' => $webhook->entityId,
                        'lastProcessedState' => $lastProcessedState,
                        'remoteState' => $remoteState,
                    ]);
                    $this->webhookRepository->deleteWebhook($webhook->id);
                    continue;
                }

                if (empty($transitionPath)) {
                    // Already at the target state - a duplicate delivery.
                    $this->getLogger(__METHOD__)->error('Wallee::DuplicateWebhookIgnored', [
                        'webhookId' => $webhook->id,
                        'listenerEntityTechnicalName' => $technicalName,
                        'entityId' => $webhook->entityId,
                        'state' => $remoteState,
                    ]);
                    $this->webhookRepository->deleteWebhook($webhook->id);
                    continue;
                }

                // The three PaymentHelper update methods always act on the full current
                // snapshot (not a specific intermediate state), so one call applies the
                // whole transition path regardless of how many states it spans.
                $result = $this->applyEntityUpdate($technicalName, $entityArray);

                if ($result) {
                    $this->webhookRepository->updateLastProcessedState($technicalName, $webhook->entityId, $webhook->spaceId, $remoteState);
                    $this->getLogger(__METHOD__)->error('Wallee::WebhookProcessedSuccessfully', [
                        'webhookId' => $webhook->id,
                        'entityId' => $webhook->entityId,
                        'transitionPath' => $transitionPath,
                    ]);
                    $this->webhookRepository->deleteWebhook($webhook->id);
                } else {
                    // Matches the pre-plugin-core behavior: a falsy PaymentHelper result
                    // leaves the row queued for retry on the next tick.
                    $this->getLogger(__METHOD__)->error('Wallee::WebhookUpdateReturnedFalse', [
                        'webhookId' => $webhook->id,
                        'listenerEntityTechnicalName' => $technicalName,
                        'entityId' => $webhook->entityId,
                    ]);
                }
            } catch (\Throwable $e) {
                $this->getLogger(__METHOD__)->error('Wallee::WebhookProcessingFailed', [
                    'webhookId' => $webhook->id,
                    'listenerEntityTechnicalName' => $webhook->listenerEntityTechnicalName,
                    'entityId' => $webhook->entityId,
                    'spaceId' => $webhook->spaceId,
                    'message' => $e->getMessage(),
                    'exceptionClass' => get_class($e),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }
    }

    /**
     * Fetches the current snapshot of the given entity via the matching sandboxed lib
     * script - the same scripts getInvoiceDocument/getRefundDocument/etc. already use -
     * returning it as a plain array (never a plugin-core object; those can't cross back
     * out of the sandbox into this DI-bound class).
     *
     * @param string $technicalName
     * @param int $entityId
     * @param int $spaceId
     * @return array
     */
    private function fetchEntity(string $technicalName, int $entityId, int $spaceId): array
    {
        $method = match ($technicalName) {
            'Transaction' => 'getTransaction',
            'TransactionInvoice' => 'getTransactionInvoice',
            'Refund' => 'getRefund',
        };

        return $this->sdkService->call($method, [
            'id' => $entityId,
            'spaceId' => $spaceId,
        ]);
    }

    /**
     * Applies the already-fetched entity snapshot via the matching pre-existing
     * PaymentHelper method - the same dispatch the pre-plugin-core WebhookCronHandler used.
     *
     * @param string $technicalName
     * @param array $entityArray
     * @return mixed
     */
    private function applyEntityUpdate(string $technicalName, array $entityArray)
    {
        return match ($technicalName) {
            'Transaction' => $this->paymentHelper->updatePlentyPayment($entityArray),
            'TransactionInvoice' => $this->paymentHelper->updateInvoice($entityArray),
            'Refund' => $this->paymentHelper->updateRefund($entityArray),
        };
    }

    /**
     * Normalizes the queue row's stored technical name to the exact PascalCase form
     * plugin-core's WebhookListener enum uses ('Transaction', 'TransactionInvoice',
     * 'Refund'), returning null for anything this plugin doesn't register a listener for.
     * Hardcoded rather than read from the enum itself - Wallee\PluginCore\
     * Webhook\Enum\WebhookListener can't be referenced from this DI-bound class (see the
     * constructor's docblock) - these three strings are WebhookListener::TRANSACTION/
     * TRANSACTION_INVOICE/REFUND ->getTechnicalName()'s fixed return values, confirmed
     * directly against plugin-core's source.
     *
     * @param string $storedTechnicalName
     * @return string|null
     */
    private function resolveTechnicalName(string $storedTechnicalName): ?string
    {
        return match (strtolower($storedTechnicalName)) {
            'transaction' => 'Transaction',
            'transactioninvoice' => 'TransactionInvoice',
            'refund' => 'Refund',
            default => null,
        };
    }
}
