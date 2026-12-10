<?php
namespace Wallee\Services;

use Wallee\Contracts\WebhookRepositoryContract;
use WhitelabelMachineName\PluginCore\Webhook\DefaultWebhookLifecycleHandler;
use WhitelabelMachineName\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use WhitelabelMachineName\PluginCore\Webhook\WebhookContext;

/**
 * Persists WebhookProcessor's per-entity "last processed state" via WebhookRepository
 * (the separate WebhookEntityState table — see that model's docblock for why it isn't
 * the transient Webhook queue table).
 *
 * Locking (getLockableResources()) is deliberately left at the DefaultWebhookLifecycleHandler
 * base's default of no-op/empty: Plenty's cron scheduler is confirmed to serialize
 * WebhookCronHandler runs (no two runs ever overlap), so the race condition a lock would
 * guard against cannot occur here.
 */
class WalleeWebhookLifecycleHandler extends DefaultWebhookLifecycleHandler
{

    /**
     *
     * @var WebhookRepositoryContract
     */
    private $webhookRepository;

    /**
     *
     * @param WebhookRepositoryContract $webhookRepository
     */
    public function __construct(WebhookRepositoryContract $webhookRepository)
    {
        $this->webhookRepository = $webhookRepository;
    }

    public function getLastProcessedState(WebhookListenerEnum $listener, int $entityId): string
    {
        $state = $this->webhookRepository->getLastProcessedState($listener->getTechnicalName(), $entityId);

        // Per the interface's documented contract: an entity never seen before must report
        // the state machine's own initial state (e.g. 'CREATE'), not null — otherwise
        // StateValidator's "Initial State" branch would reject a legitimate first webhook,
        // and a hard cutover with no backfill would leave every in-flight entity stuck.
        return $state ?? $this->findDefaultInitialState($listener);
    }

    public function postProcess(WebhookListenerEnum $listener, WebhookContext $context, mixed $commandResult): void
    {
        $this->webhookRepository->updateLastProcessedState(
            $listener->getTechnicalName(),
            $context->entityId,
            $context->spaceId,
            $context->remoteState,
        );

        parent::postProcess($listener, $context, $commandResult);
    }
}
