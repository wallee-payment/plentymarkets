<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Webhook\Exception\CommandException;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerRegistry;

/**
 * Class WebhookService
 *
 * Domain service for managing webhook subscriptions and validating payloads.
 */
#[LogContext(domain: 'webhook')]
class WebhookService
{
    use DomainLoggerTrait;

    /**
     * States the Wallee Portal does not notify listeners about. A registry may still
     * hold them, so the webhook processor can record them during catch-up.
     */
    private const UNSUBSCRIBABLE_STATES = ['CREATE'];
    /**
     * WebhookService constructor.
     *
     * @param WebhookManagementGatewayInterface $managementGateway
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly WebhookManagementGatewayInterface $managementGateway,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
    }

    /**
     * Creates a webhook listener.
     *
     * @param int $spaceId
     * @param int $urlId
     * @param WebhookListenerEnum $entity
     * @param array<string> $eventStates
     * @param string $name
     * @param bool $notifyEveryChange
     * @return WebhookListener
     */
    public function createWebhookListener(
        int $spaceId,
        int $urlId,
        WebhookListenerEnum $entity,
        array $eventStates,
        string $name,
        bool $notifyEveryChange = false,
    ): WebhookListener {
        $listener = $this->managementGateway->createListener($spaceId, $urlId, $entity, $eventStates, $name, $notifyEveryChange);
        $this->logger->debug("Created Webhook Listener.", [
            'listenerId' => $listener->id,
            'spaceId' => $spaceId,
        ]);
        return $listener;
    }

    /**
     * Creates a webhook URL.
     *
     * @param int $spaceId
     * @param string $url
     * @param string $name
     * @return WebhookUrl
     */
    public function createWebhookUrl(
        int $spaceId,
        string $url,
        string $name,
    ): WebhookUrl {
        $webhookUrl = $this->managementGateway->createUrl($spaceId, $url, $name);
        $this->logger->debug("Created Webhook URL.", [
            'urlId' => $webhookUrl->id,
            'spaceId' => $spaceId,
        ]);
        return $webhookUrl;
    }

    /**
     * Deletes a webhook listener.
     *
     * @param int $spaceId
     * @param int $listenerId
     * @return void
     */
    public function deleteWebhookListener(
        int $spaceId,
        int $listenerId,
    ): void {
        $this->managementGateway->deleteListener($spaceId, $listenerId);
    }

    /**
     * Deletes all listeners attached to a specific webhook URL.
     *
     * @param int $spaceId
     * @param int $webhookUrlId
     * @return int The number of deleted listeners.
     */
    public function deleteWebhookListenersForUrl(
        int $spaceId,
        int $webhookUrlId,
    ): int {
        $this->logger->debug("Deleting listeners for Webhook URL.", [
            'webhookUrlId' => $webhookUrlId,
            'spaceId' => $spaceId,
        ]);

        $listeners = $this->getWebhookListeners($spaceId, $webhookUrlId);
        $count = 0;

        foreach ($listeners as $listener) {
            $this->deleteWebhookListener($spaceId, $listener->id);
            $count++;
        }

        return $count;
    }

    /**
     * Deletes a webhook URL and optionally its listeners.
     *
     * @param int $spaceId
     * @param int $webhookUrlId
     * @param bool $cascade If true, deletes all listeners attached to this URL first.
     * @return int The number of deleted listeners.
     * @throws \Throwable
     */
    public function deleteWebhookUrl(
        int $spaceId,
        int $webhookUrlId,
        bool $cascade = false,
    ): int {
        $this->logger->debug("Deleting Webhook URL.", [
            'webhookUrlId' => $webhookUrlId,
            'spaceId' => $spaceId,
            'cascade' => $cascade,
        ]);

        $deletedCount = 0;
        if ($cascade) {
            $deletedCount = $this->deleteWebhookListenersForUrl($spaceId, $webhookUrlId);
        }

        $this->managementGateway->deleteUrl($spaceId, $webhookUrlId);

        return $deletedCount;
    }

    /**
     * Finds an existing listener for the given entity in the provided list.
     *
     * @param WebhookListenerEnum $entity
     * @param WebhookListenerCollection $listeners
     * @return WebhookListener|null
     */
    private function findListenerForEntity(
        WebhookListenerEnum $entity,
        WebhookListenerCollection $listeners,
    ): ?WebhookListener {
        foreach ($listeners as $listener) {
            if ($listener->entityId === $entity->value) {
                return $listener;
            }
        }
        return null;
    }

    /**
     * Returns the ID of the active webhook URL to synchronize, creating one if needed.
     *
     * An active URL with the same address always wins. With $matchByName, an address that
     * changed is followed: the single active URL named $name gets the new address, keeping
     * its listeners. Several active URLs with that name are ambiguous, so none is changed.
     *
     * @param int $spaceId
     * @param string $url
     * @param string $name
     * @param bool $matchByName
     * @return int
     */
    private function getOrCreateWebhookUrl(
        int $spaceId,
        string $url,
        string $name,
        bool $matchByName,
    ): int {
        $sameName = [];
        foreach ($this->getWebhookUrls($spaceId, 'ACTIVE') as $existingUrl) {
            if ($existingUrl->url === $url) {
                return $existingUrl->id;
            }
            if ($existingUrl->name === $name) {
                $sameName[] = $existingUrl;
            }
        }

        if ($matchByName && count($sameName) === 1) {
            $moved = $sameName[0];
            $this->updateWebhookUrl($spaceId, $moved->id, $url);
            $this->logger->info("Webhook URL address changed: updated in place, keeping its listeners.", [
                'spaceId' => $spaceId,
                'webhookUrlId' => $moved->id,
                'name' => $name,
                'oldUrl' => $moved->url,
                'newUrl' => $url,
            ]);

            return $moved->id;
        }

        if ($matchByName && count($sameName) > 1) {
            $this->logger->warning("Several active webhook URLs share this name: none updated, creating a new one.", [
                'spaceId' => $spaceId,
                'name' => $name,
                'webhookUrlIds' => array_map(static fn (WebhookUrl $existing): int => $existing->id, $sameName),
                'newUrl' => $url,
            ]);
        }

        return $this->createWebhookUrl($spaceId, $url, $name)->id;
    }

    /**
     * Gets all webhook listeners for a specific URL, leaving out deleted ones.
     *
     * @param int $spaceId
     * @param int $urlId
     * @return WebhookListenerCollection
     */
    public function getWebhookListeners(
        int $spaceId,
        int $urlId,
    ): WebhookListenerCollection {
        return $this->managementGateway->getWebhookListeners($spaceId, $urlId);
    }

    /**
     * Gets the webhook URL definitions of the space in the given state.
     *
     * @param int $spaceId
     * @param string|null $state One of the State values; null for every URL that is not deleted or
     *        being deleted. Pass 'DELETED' to read deleted URLs.
     * @return WebhookUrlCollection
     */
    public function getWebhookUrls(
        int $spaceId,
        ?string $state = 'ACTIVE',
    ): WebhookUrlCollection {
        return $this->managementGateway->getWebhookUrls($spaceId, $state);
    }

    /**
     * Installs a webhook by creating the URL and the Listener.
     *
     * @param int $spaceId
     * @param WebhookConfig $config
     * @return WebhookUrl The created webhook URL, so callers can reference it without re-querying.
     */
    public function installWebhook(
        int $spaceId,
        WebhookConfig $config,
    ): WebhookUrl {
        $this->logger->debug("Installing Webhook.", [
            'name' => $config->name,
            'entity' => $config->entity->name,
            'spaceId' => $spaceId,
        ]);

        $webhookUrl = $this->createWebhookUrl($spaceId, $config->url, $config->name);
        $this->createWebhookListener($spaceId, $webhookUrl->id, $config->entity, $config->eventStates, $config->name);

        return $webhookUrl;
    }

    /**
     * Lists all webhook listeners in the space, leaving out deleted ones.
     *
     * @param int $spaceId
     * @return WebhookListenerCollection
     */
    public function listListeners(
        int $spaceId,
    ): WebhookListenerCollection {
        return $this->managementGateway->listListeners($spaceId);
    }

    /**
     * Synchronizes webhook listeners in the given space against the entities configured in the registry.
     *
     * Resolves (or creates) the webhook URL, then iterates over the registry to ensure that a listener
     * exists for every configured entity, listening to its registered states. CREATE is left out, since
     * listeners cannot subscribe to it, and an entity registered only for CREATE gets no listener.
     * When $force is true, any pre-existing listener for an entity is deleted and recreated to pick up
     * state list changes.
     *
     * @param int $spaceId
     * @param string $url The endpoint URL the Wallee Portal should call.
     * @param string $namePrefix Prefix used for both the URL name and listener names (e.g. 'Magento 2').
     * @param WebhookListenerRegistry $registry The registry holding configured entities and states.
     * @param bool $force When true, recreates listeners that already exist.
     * @param bool $payloadSignatureEnabled Not applied: listeners keep the setting made in the Wallee
     *        Portal.
     * @param bool $matchUrlByName When no active URL has the given address, reuse the single active URL named
     *        $namePrefix and move it to the new address, keeping its listeners. Turn it on only when $namePrefix
     *        is unique to this installation (e.g. it includes the store ID): installations sharing a name in one
     *        space would otherwise move each other's URL. Off by default: a changed address gets a new URL.
     * @return void
     */
    public function synchronizeWebhooks(
        int $spaceId,
        string $url,
        string $namePrefix,
        WebhookListenerRegistry $registry,
        bool $force = false,
        bool $payloadSignatureEnabled = true,
        bool $matchUrlByName = false,
    ): void {
        $this->logger->debug("Synchronizing webhooks.", [
            'spaceId' => $spaceId,
            'url' => $url,
            'payloadSignatureEnabled' => $payloadSignatureEnabled,
            'matchUrlByName' => $matchUrlByName,
        ]);

        $urlId = $this->getOrCreateWebhookUrl($spaceId, $url, $namePrefix, $matchUrlByName);
        $existingListeners = $this->getWebhookListeners($spaceId, $urlId);

        $created = 0;
        $recreated = 0;
        $skipped = 0;

        foreach ($registry->getAllListeners() as $entityValue => $stateMap) {
            $entity = WebhookListenerEnum::from((int) $entityValue);
            $states = array_values(array_diff(array_map('strval', array_keys($stateMap)), self::UNSUBSCRIBABLE_STATES));
            if ($states === []) {
                continue;
            }

            $existing = $this->findListenerForEntity($entity, $existingListeners);
            if ($existing !== null) {
                if (!$force) {
                    $skipped++;
                    continue;
                }
                $this->deleteWebhookListener($spaceId, $existing->id);
                $recreated++;
            } else {
                $created++;
            }

            $this->createWebhookListener(
                $spaceId,
                $urlId,
                $entity,
                $states,
                $namePrefix . ' ' . $entity->getTechnicalName(),
                $registry->getNotifyEveryChange($entity),
            );
        }

        $this->logger->info("Webhook sync completed.", [
            'spaceId' => $spaceId,
            'url' => $url,
            'created' => $created,
            'recreated' => $recreated,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Uninstalls a webhook by removing the Listener and the URL.
     *
     * @param int $spaceId
     * @param int $webhookUrlId
     * @param int $listenerId
     * @return void
     */
    public function uninstallWebhook(
        int $spaceId,
        int $webhookUrlId,
        int $listenerId,
    ): void {
        $this->logger->debug("Uninstalling Webhook.", [
            'webhookUrlId' => $webhookUrlId,
            'listenerId' => $listenerId,
            'spaceId' => $spaceId,
        ]);

        try {
            $this->deleteWebhookListener($spaceId, $listenerId);
        } catch (\Throwable $e) {
            $this->logger->error("Failed to delete Webhook Listener.", [
                'listenerId' => $listenerId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
            throw new CommandException(
                "Failed to delete Webhook Listener {$listenerId} in space {$spaceId}.",
                new LocalizedString('Failed to uninstall webhook listener.'),
                $e,
            );
        }

        try {
            $this->deleteWebhookUrl($spaceId, $webhookUrlId);
        } catch (\Throwable $e) {
            $this->logger->error("Failed to delete Webhook URL.", [
                'webhookUrlId' => $webhookUrlId,
                'spaceId' => $spaceId,
                'exception' => $e,
            ]);
            throw $e;
        }

        $this->logger->debug("Webhook uninstalled successfully.");
    }

    /**
     * Updates a webhook listener.
     *
     * @param int $spaceId
     * @param int $listenerId
     * @param WebhookListenerEnum $entity
     * @param array<string> $eventStates
     * @return WebhookListener The updated webhook listener.
     */
    public function updateWebhookListener(
        int $spaceId,
        int $listenerId,
        WebhookListenerEnum $entity,
        array $eventStates,
    ): WebhookListener {
        $this->logger->debug("Updating Webhook Listener.", [
            'listenerId' => $listenerId,
            'spaceId' => $spaceId,
        ]);
        $updatedListener = $this->managementGateway->updateListener($spaceId, $listenerId, $entity, $eventStates);
        $this->logger->debug("Webhook Listener updated successfully.");

        return $updatedListener;
    }

    /**
     * Updates the URL of an existing webhook.
     *
     * @param int $spaceId
     * @param int $webhookUrlId
     * @param string $newUrl
     * @return WebhookUrl The updated webhook URL definition.
     */
    public function updateWebhookUrl(
        int $spaceId,
        int $webhookUrlId,
        string $newUrl,
    ): WebhookUrl {
        $this->logger->debug("Updating Webhook URL.", [
            'webhookUrlId' => $webhookUrlId,
            'spaceId' => $spaceId,
            'newUrl' => $newUrl,
        ]);
        $updatedUrl = $this->managementGateway->updateUrl($spaceId, $webhookUrlId, $newUrl);
        $this->logger->debug("Webhook URL updated successfully.");

        return $updatedUrl;
    }
}
