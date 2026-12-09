<?php
namespace Wallee\Services;

use Plenty\Modules\Cron\Contracts\CronHandler;
use Plenty\Plugin\Log\Loggable;
use Wallee\Contracts\WebhookRepositoryContract;
use WhitelabelMachineName\PluginCore\Http\Request;
use WhitelabelMachineName\PluginCore\Log\LoggerInterface as PluginCoreLoggerInterface;
use WhitelabelMachineName\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use WhitelabelMachineName\PluginCore\Webhook\StateFetcherInterface;
use WhitelabelMachineName\PluginCore\Webhook\StateValidator;
use WhitelabelMachineName\PluginCore\Webhook\WebhookLifecycleHandler;
use WhitelabelMachineName\PluginCore\Webhook\WebhookProcessor;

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
     * @var WebhookProcessor
     */
    private $webhookProcessor;

    /**
     * PaymentController constructor.
     *
     * WebhookProcessor is assembled here, not injected directly, because its
     * WebhookListenerRegistry has to be built with real listeners first (see
     * WalleeWebhookListenerRegistryBuilder) — there is nothing to bind()
     * it to, since plugin-core ships no default implementation of its own.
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
        // pluginApp(), not new — Plenty's plugin validator forbids direct object
        // construction outside the sandboxed resources/lib/*.php scripts.
        $this->webhookProcessor = pluginApp(WebhookProcessor::class, [$registryBuilder->build(), $stateValidator, $lifecycleHandler, $stateFetcher, $pluginCoreLogger]);
    }

    public function handle()
    {
        // Ensure the Wallee-side webhook listeners exist. We cannot do it when saving the configuration, so this is the next best place.
        // This is a no-op if the listeners already exist, so it is safe to call on every cron run.
        try {
            $this->paymentService->createWebhook();
        } catch (\Exception $e) {
            $this->getLogger(__METHOD__)->error('Wallee::CronWebhookEnsureFailed', [
                'message' => $e->getMessage(),
            ]);
        }

        $twoDaysAgo = time() - (2 * 24 * 60 * 60);

        foreach ($this->webhookRepository->getWebhookList() as $webhook) {
            try {
                // If a webhook has been in the queue for more than 2 days, it is considered stale
                // (e.g. from an old or inactive developer space) and is removed to prevent queue bloat.
                if ($webhook->createdAt < $twoDaysAgo) {
                    $this->getLogger(__METHOD__)->info(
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
                    continue;
                }

                $this->getLogger(__METHOD__)->info(
                    'Wallee::processWebhook',
                    [
                        'id' => $webhook->id,
                        'listenerEntityTechnicalName' => $webhook->listenerEntityTechnicalName,
                        'entityId' => $webhook->entityId,
                        'spaceId' => $webhook->spaceId,
                    ],
                );

                $this->webhookProcessor->process($this->buildRequest($technicalName, $webhook->entityId, $webhook->spaceId));

                // process() returns normally for every outcome that doesn't need a retry
                // (processed, a stale/impossible transition ignored, an already-up-to-date
                // duplicate) and only throws for a genuine failure — matching the old
                // per-branch "return true unless something threw" contract this replaces.
                $this->webhookRepository->deleteWebhook($webhook->id);
            } catch (\Exception $e) {
                $this->getLogger(__METHOD__)->error('The webhook processing failed.', $e);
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
