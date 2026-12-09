<?php
namespace Wallee\Services;

use Plenty\Modules\Cron\Contracts\CronHandler;
use Plenty\Plugin\Log\Loggable;
use Wallee\Contracts\WebhookRepositoryContract;
use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\Log\LoggerInterface as PluginCoreLoggerInterface;
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Webhook\StateFetcherInterface;
use Wallee\PluginCore\Webhook\StateValidator;
use Wallee\PluginCore\Webhook\WebhookLifecycleHandler;
use Wallee\PluginCore\Webhook\WebhookProcessor;

class WebhookCronHandler extends CronHandler
{

    use Loggable;

    /**
     *
     * @var PaymentService
     */
    private $paymentService;

    /**
     *
     * @var WebhookRepositoryContract
     */
    private $webhookRepository;

    /**
     *
     * @var WalleeWebhookListenerRegistryBuilder
     */
    private $registryBuilder;

    /**
     *
     * @var StateValidator
     */
    private $stateValidator;

    /**
     *
     * @var WebhookLifecycleHandler
     */
    private $lifecycleHandler;

    /**
     *
     * @var StateFetcherInterface
     */
    private $stateFetcher;

    /**
     *
     * @var PluginCoreLoggerInterface
     */
    private $pluginCoreLogger;

    /**
     * PaymentController constructor.
     *
     * WebhookProcessor is deliberately NOT built here — see handle() — so that a
     * construction failure (e.g. a DI resolution problem in one of its dependencies)
     * is caught and logged through this plugin's own logger, rather than however Plenty's
     * cron scheduler happens to handle an exception thrown while resolving this class's
     * constructor arguments, which may never surface anywhere this plugin's log viewer
     * shows.
     *
     * @param PaymentService $paymentService
     * @param WebhookRepositoryContract $webhookRepository
     * @param WalleeWebhookListenerRegistryBuilder $registryBuilder
     * @param StateValidator $stateValidator
     * @param WebhookLifecycleHandler $lifecycleHandler
     * @param StateFetcherInterface $stateFetcher
     * @param PluginCoreLoggerInterface $pluginCoreLogger
     */
    public function __construct(
        PaymentService $paymentService,
        WebhookRepositoryContract $webhookRepository,
        WalleeWebhookListenerRegistryBuilder $registryBuilder,
        StateValidator $stateValidator,
        WebhookLifecycleHandler $lifecycleHandler,
        StateFetcherInterface $stateFetcher,
        PluginCoreLoggerInterface $pluginCoreLogger
    ) {
        $this->paymentService = $paymentService;
        $this->webhookRepository = $webhookRepository;
        $this->registryBuilder = $registryBuilder;
        $this->stateValidator = $stateValidator;
        $this->lifecycleHandler = $lifecycleHandler;
        $this->stateFetcher = $stateFetcher;
        $this->pluginCoreLogger = $pluginCoreLogger;
    }

    public function handle()
    {
        // Ensure the Wallee-side webhook listeners exist. We cannot do it when saving the configuration, so this is the next best place.
        // This is a no-op if the listeners already exist, so it is safe to call on every cron run.
        try {
            $this->paymentService->createWebhook();
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::CronWebhookEnsureFailed', [
                'message' => $e->getMessage(),
            ]);
        }

        try {
            // pluginApp(), not new — Plenty's plugin validator forbids direct object
            // construction outside the sandboxed resources/lib/*.php scripts.
            $webhookProcessor = pluginApp(WebhookProcessor::class, [
                'listenerRegistry' => $this->registryBuilder->build(),
                'stateValidator' => $this->stateValidator,
                'lifecycleHandler' => $this->lifecycleHandler,
                'stateFetcher' => $this->stateFetcher,
                'logger' => $this->pluginCoreLogger,
            ]);
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('Wallee::WebhookProcessorConstructionFailed', [
                'message' => $e->getMessage(),
                'exceptionClass' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return;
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

                $webhookProcessor->process($this->buildRequest($technicalName, $webhook->entityId, $webhook->spaceId));

                $this->getLogger(__METHOD__)->error('Wallee::WebhookProcessedSuccessfully', [
                    'webhookId' => $webhook->id,
                    'entityId' => $webhook->entityId,
                ]);

                // process() returns normally for every outcome that doesn't need a retry
                // (processed, a stale/impossible transition ignored, an already-up-to-date
                // duplicate) and only throws for a genuine failure — matching the old
                // per-branch "return true unless something threw" contract this replaces.
                $this->webhookRepository->deleteWebhook($webhook->id);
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
     * Builds the synthetic request WebhookProcessor expects from a queued row. No
     * x-signature header: the queue row never stored the original payload's signature
     * (by design — see the migration spec's D12), so this always takes
     * DefaultStateFetcher's unsigned path, re-fetching authoritative state from the
     * gateway itself — the same thing the old per-branch getTransaction/
     * getTransactionInvoice/getRefund calls already did.
     *
     * @param string $technicalName
     * @param int $entityId
     * @param int $spaceId
     * @return Request
     */
    private function buildRequest(string $technicalName, int $entityId, int $spaceId): Request
    {
        $body = [
            'listenerEntityTechnicalName' => $technicalName,
            'entityId' => $entityId,
            'spaceId' => $spaceId,
        ];

        return Request::create([], $body, json_encode($body));
    }

    /**
     * Normalizes the queue row's stored technical name to the exact PascalCase form
     * WebhookListenerEnum::fromTechnicalName() expects, returning null for anything this
     * plugin doesn't register a listener for. Normalizes defensively rather than trusting
     * the stored casing: every existing check on this value already lowercased before
     * comparing, which only makes sense if the exact incoming casing was never relied on.
     *
     * @param string $storedTechnicalName
     * @return string|null
     */
    private function resolveTechnicalName(string $storedTechnicalName): ?string
    {
        return match (strtolower($storedTechnicalName)) {
            'transaction' => WebhookListenerEnum::TRANSACTION->getTechnicalName(),
            'transactioninvoice' => WebhookListenerEnum::TRANSACTION_INVOICE->getTechnicalName(),
            'refund' => WebhookListenerEnum::REFUND->getTechnicalName(),
            default => null,
        };
    }
}
