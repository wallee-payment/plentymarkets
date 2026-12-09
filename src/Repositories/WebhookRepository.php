<?php
namespace Wallee\Repositories;

use Wallee\Contracts\WebhookRepositoryContract;
use Wallee\Models\Webhook;
use Wallee\Models\WebhookEntityState;
use Plenty\Modules\Plugin\DataBase\Contracts\DataBase;

class WebhookRepository implements WebhookRepositoryContract
{

    public function registerWebhook(array $data): Webhook
    {
        /**
         *
         * @var DataBase $database
         */
        $database = pluginApp(DataBase::class);

        $webhookList = $database->query(Webhook::class)
            ->where('listenerEntityTechnicalName', '=', $data['listenerEntityTechnicalName'])
            ->where('entityId', '=', $data['entityId'])
            // Cross-space entityId collisions would otherwise silently merge into the
            // same queued row and get processed under the wrong space context.
            ->where('spaceId', '=', $data['spaceId'])
            ->get();
        if (! empty($webhookList)) {
            return current($webhookList);
        }

        $webhook = pluginApp(Webhook::class);

        $webhook->listenerEntityTechnicalName = $data['listenerEntityTechnicalName'];
        $webhook->entityId = $data['entityId'];
        $webhook->spaceId = $data['spaceId'];
        $webhook->createdAt = time();

        $database->save($webhook);

        return $webhook;
    }

    public function getLastProcessedState(string $listenerEntityTechnicalName, int $entityId): ?string
    {
        $database = pluginApp(DataBase::class);

        $states = $database->query(WebhookEntityState::class)
            ->where('listenerEntityTechnicalName', '=', $listenerEntityTechnicalName)
            ->where('entityId', '=', $entityId)
            ->get();

        if (empty($states)) {
            return null;
        }

        return current($states)->lastProcessedState;
    }

    public function updateLastProcessedState(string $listenerEntityTechnicalName, int $entityId, int $spaceId, string $state): void
    {
        /**
         *
         * @var DataBase $database
         */
        $database = pluginApp(DataBase::class);

        $states = $database->query(WebhookEntityState::class)
            ->where('listenerEntityTechnicalName', '=', $listenerEntityTechnicalName)
            ->where('entityId', '=', $entityId)
            ->where('spaceId', '=', $spaceId)
            ->get();

        $entityState = empty($states) ? pluginApp(WebhookEntityState::class) : current($states);

        $entityState->listenerEntityTechnicalName = $listenerEntityTechnicalName;
        $entityState->entityId = $entityId;
        $entityState->spaceId = $spaceId;
        $entityState->lastProcessedState = $state;
        $entityState->updatedAt = time();

        $database->save($entityState);
    }

    public function deleteWebhook($id): Webhook
    {
        /**
         *
         * @var DataBase $database
         */
        $database = pluginApp(DataBase::class);

        $webhookList = $database->query(Webhook::class)
            ->where('id', '=', $id)
            ->get();

        $webhook = $webhookList[0];
        $database->delete($webhook);

        return $webhook;
    }

    public function getWebhookList(): array
    {
        $database = pluginApp(DataBase::class);

        /**
         *
         * @var Webhook[] $webhookList
         */
        $webhookList = $database->query(Webhook::class)->get();
        return $webhookList;
    }
}