<?php
namespace Wallee\Contracts;

use Wallee\Models\Webhook;

interface WebhookRepositoryContract
{

    /**
     * Register a new webhook
     *
     * @param array $data
     * @return Webhook
     */
    public function registerWebhook(array $data): Webhook;

    /**
     * List all webhooks
     *
     * @return Webhook[]
     */
    public function getWebhookList(): array;

    /**
     * Delete a webhook
     *
     * @param int $id
     * @return Webhook
     */
    public function deleteWebhook($id): Webhook;

    /**
     * Returns the last state WebhookProcessor successfully processed for this entity, or
     * null if none is on record (a genuinely never-seen entity).
     *
     * No $spaceId parameter: plugin-core's own WebhookLifecycleHandler::getLastProcessedState()
     * doesn't carry one either (WebhookProcessor calls it before a space-bearing WebhookContext
     * exists), so this inherits the same bounded, already-acknowledged cross-space-entityId-
     * collision limitation as that interface — not something this method can close on its own.
     *
     * @param string $listenerEntityTechnicalName
     * @param int $entityId
     * @return string|null
     */
    public function getLastProcessedState(string $listenerEntityTechnicalName, int $entityId): ?string;

    /**
     * Persists the state WebhookProcessor just finished processing for this entity, so the
     * next webhook for it resumes from here rather than looking unseen.
     *
     * @param string $listenerEntityTechnicalName
     * @param int $entityId
     * @param int $spaceId
     * @param string $state
     * @return void
     */
    public function updateLastProcessedState(string $listenerEntityTechnicalName, int $entityId, int $spaceId, string $state): void;
}