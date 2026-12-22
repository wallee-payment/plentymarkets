<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;

/**
 * Interface WebhookManagementGatewayInterface
 *
 * Defines the contract for managing webhook URLs and listeners in the Wallee Portal.
 */
interface WebhookManagementGatewayInterface
{
    /**
     * Creates a webhook listener that links an entity state change to a webhook URL.
     *
     * @param int $spaceId The space ID.
     * @param int $webhookUrlId The ID of the webhook URL definition.
     * @param WebhookListenerEnum $entity The entity (e.g. Transaction).
     * @param array<string> $eventStates The list of states that trigger the event.
     * @param string $name
     * @param bool $notifyEveryChange
     * @return WebhookListener The created Webhook Listener.
     */
    public function createListener(
        int $spaceId,
        int $webhookUrlId,
        WebhookListenerEnum $entity,
        array $eventStates,
        string $name,
        bool $notifyEveryChange = false,
    ): WebhookListener;

    /**
     * Creates a webhook URL definition in the Wallee Portal.
     *
     * @param int $spaceId The space ID where the webhook URL is defined.
     * @param string $url The actual URL endpoint.
     * @param string $name The name for the webhook URL definition.
     * @return WebhookUrl The created Webhook URL.
     */
    public function createUrl(
        int $spaceId,
        string $url,
        string $name,
    ): WebhookUrl;

    /**
     * Deletes a webhook listener.
     *
     * @param int $spaceId The space ID.
     * @param int $listenerId The ID of the listener to delete.
     * @return void
     */
    public function deleteListener(
        int $spaceId,
        int $listenerId,
    ): void;

    /**
     * Deletes a webhook URL definition.
     *
     * @param int $spaceId The space ID.
     * @param int $webhookUrlId The ID of the webhook URL definition to delete.
     * @return void
     */
    public function deleteUrl(
        int $spaceId,
        int $webhookUrlId,
    ): void;

    /**
     * Gets every webhook listener attached to a URL, reading as many pages as the API needs.
     * Listeners that are deleted or being deleted are left out.
     *
     * @param int $spaceId
     * @param int $urlId
     * @return WebhookListenerCollection
     */
    public function getWebhookListeners(
        int $spaceId,
        int $urlId,
    ): WebhookListenerCollection;

    /**
     * Gets every webhook URL of a space in the given state, reading as many pages as the API needs.
     *
     * @param int         $spaceId
     * @param string|null $state   One of the State values; null for every URL that is not deleted or
     *                             being deleted. Pass 'DELETED' to read deleted URLs.
     * @return WebhookUrlCollection
     */
    public function getWebhookUrls(
        int $spaceId,
        ?string $state = 'ACTIVE',
    ): WebhookUrlCollection;

    /**
     * Lists every webhook listener of a space, reading as many pages as the API needs. Listeners
     * that are deleted or being deleted are left out.
     *
     * @param int $spaceId
     * @return WebhookListenerCollection
     */
    public function listListeners(
        int $spaceId,
    ): WebhookListenerCollection;

    /**
     * Updates an existing webhook listener.
     *
     * @param int $spaceId
     * @param int $listenerId
     * @param WebhookListenerEnum $entity
     * @param array<string> $eventStates
     * @return WebhookListener The updated webhook listener.
     */
    public function updateListener(
        int $spaceId,
        int $listenerId,
        WebhookListenerEnum $entity,
        array $eventStates,
    ): WebhookListener;

    /**
     * Updates an existing webhook URL definition.
     *
     * @param int $spaceId The space ID.
     * @param int $webhookUrlId The ID of the webhook URL definition to update.
     * @param string $newUrl The new URL endpoint.
     * @return WebhookUrl The updated webhook URL definition.
     */
    public function updateUrl(
        int $spaceId,
        int $webhookUrlId,
        string $newUrl,
    ): WebhookUrl;
}
