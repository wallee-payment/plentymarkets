<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV2;

use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\StateMapperTrait;
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Webhook\Exception\WebhookManagementException;
use Wallee\PluginCore\Webhook\State;
use Wallee\PluginCore\Webhook\WebhookListener;
use Wallee\PluginCore\Webhook\WebhookListenerCollection;
use Wallee\PluginCore\Webhook\WebhookManagementGatewayInterface;
use Wallee\PluginCore\Webhook\WebhookUrl;
use Wallee\PluginCore\Webhook\WebhookUrlCollection;
use Wallee\Sdk\Model\CreationEntityState as SdkCreationEntityState;
use Wallee\Sdk\Model\WebhookListener as SdkWebhookListener;
use Wallee\Sdk\Model\WebhookListenerCreate as SdkWebhookListenerCreate;
use Wallee\Sdk\Model\WebhookListenerSearchResponse as SdkWebhookListenerSearchResponse;
use Wallee\Sdk\Model\WebhookListenerUpdate as SdkWebhookListenerUpdate;
use Wallee\Sdk\Model\WebhookUrlCreate as SdkWebhookUrlCreate;
use Wallee\Sdk\Model\WebhookURLSearchResponse as SdkWebhookUrlSearchResponse;
use Wallee\Sdk\Model\WebhookUrlUpdate as SdkWebhookUrlUpdate;
use Wallee\Sdk\Service\WebhookListenersService as SdkWebhookListenersService;
use Wallee\Sdk\Service\WebhookURLsService as SdkWebhookURLsService;

/**
 * Class WebhookManagementGateway
 *
 * Implementation of the WebhookManagementGatewayInterface using the Wallee SDK V2.
 */
#[LogContext(domain: 'webhook')]
class WebhookManagementGateway implements WebhookManagementGatewayInterface
{
    use DomainLoggerTrait;
    use StateMapperTrait;

    /**
     * The most records the API returns per call.
     */
    private const PAGE_SIZE = 100;

    /**
     * The most pages read for one list: 100,000 records. A list that does not end by then is
     * refused rather than returned incomplete.
     */
    private const MAX_PAGES = 1000;

    /**
     * Search query for the records that are not deleted or being deleted.
     */
    private const NOT_DELETED_QUERY = 'state:CREATE OR state:ACTIVE OR state:INACTIVE';

    private SdkWebhookURLsService $webhookUrlService;
    private SdkWebhookListenersService $webhookListenerService;

    public function __construct(
        private readonly SdkProvider $sdkProvider,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
        $this->webhookUrlService = $this->sdkProvider->getService(SdkWebhookURLsService::class);
        $this->webhookListenerService = $this->sdkProvider->getService(SdkWebhookListenersService::class);
    }

    /**
     * Maps an SDK webhook listener to the domain WebhookListener DTO.
     *
     * @param mixed $sdkListener The SDK webhook listener object.
     * @return WebhookListener The domain listener.
     */
    private function mapToWebhookListener($sdkListener): WebhookListener
    {
        return new WebhookListener(
            (int) $sdkListener->getId(),
            (string) $sdkListener->getName(),
            (int) $sdkListener->getEntity(),
            $sdkListener->getEntityStates() ?? [],
            $sdkListener->getEnablePayloadSignatureAndState() === true,
        );
    }

    /**
     * Maps an SDK webhook URL to the domain WebhookUrl DTO.
     *
     * @param mixed $sdkUrl The SDK webhook URL object.
     * @return WebhookUrl The domain URL.
     */
    private function mapToWebhookUrl($sdkUrl): WebhookUrl
    {
        return new WebhookUrl(
            (int) $sdkUrl->getId(),
            (string) $sdkUrl->getName(),
            (string) $sdkUrl->getUrl(),
            // Unknown: INACTIVE, so the URL is neither reused nor taken for deleted.
            $this->mapApiState(State::class, $sdkUrl->getState(), State::INACTIVE, 'webhook URL', ['webhookUrlId' => $sdkUrl->getId()]),
        );
    }

    /**
     * Reads every page of a search, in ID order, until the API reports there is nothing more.
     *
     * @param callable(int $offset, int $limit, string $order): (SdkWebhookUrlSearchResponse|SdkWebhookListenerSearchResponse) $fetchPage
     *        Reads one page.
     * @param string $operation The operation name, for the error.
     * @param array<string, mixed> $context Identifies the list, for logs and the error.
     * @return list<mixed> The records of all pages.
     * @throws WebhookManagementException If the list does not end within the page cap.
     */
    private function fetchAllPages(callable $fetchPage, string $operation, array $context): array
    {
        $records = [];
        $offset = 0;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $fetchPage($offset, self::PAGE_SIZE, 'id');
            $data = $response->getData() ?? [];
            array_push($records, ...$data);

            if ($data === [] || $response->getHasMore() !== true) {
                $this->logger->debug("Read every page of the list.", $context + [
                    'operation' => $operation,
                    'pages' => $page,
                    'records' => count($records),
                ]);

                return $records;
            }

            $offset += count($data);
        }

        $this->logger->error("List still continues after the page cap: refused rather than returned incomplete.", $context + [
            'operation' => $operation,
            'maxPages' => self::MAX_PAGES,
            'records' => count($records),
        ]);

        throw new WebhookManagementException(
            sprintf('Operation %s stopped after %d pages of %d records: the list did not end.', $operation, self::MAX_PAGES, self::PAGE_SIZE),
            new LocalizedString('The webhook configuration could not be read completely.'),
        );
    }

    public function createListener(
        int $spaceId,
        int $webhookUrlId,
        WebhookListenerEnum $entity,
        array $eventStates,
        string $name,
        bool $notifyEveryChange = false,
    ): WebhookListener {
        $this->logger->debug("Creating Webhook Listener.", [
            'spaceId' => $spaceId,
            'webhookUrlId' => $webhookUrlId,
            'entity' => $entity->value,
            'name' => $name,
        ]);

        try {
            $sdkEntity = new SdkWebhookListenerCreate();
            $sdkEntity->setName($name);
            $sdkEntity->setUrl($webhookUrlId);
            $sdkEntity->setEntity($entity->value);
            $sdkEntity->setEntityStates($eventStates);
            $sdkEntity->setState(SdkCreationEntityState::ACTIVE);
            $sdkEntity->setNotifyEveryChange($notifyEveryChange);

            // V2: postWebhooksListeners returns the fully hydrated listener entity.
            $result = $this->webhookListenerService->postWebhooksListeners($spaceId, $sdkEntity);
            return $this->mapToWebhookListener($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create the webhook listener.', ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'createListener',
                ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId],
                'Failed to create the webhook listener.',
            );
        }
    }

    public function createUrl(int $spaceId, string $url, string $name): WebhookUrl
    {
        $this->logger->debug("Creating Webhook URL config.", [
            'spaceId' => $spaceId,
            'name' => $name,
            'url' => $url,
        ]);

        try {
            $entity = new SdkWebhookUrlCreate();
            $entity->setUrl($url);
            $entity->setName($name);
            $entity->setState(SdkCreationEntityState::ACTIVE);

            // V2: postWebhooksUrls returns the fully hydrated URL entity.
            $result = $this->webhookUrlService->postWebhooksUrls($spaceId, $entity);

            return $this->mapToWebhookUrl($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create the webhook URL.', ['spaceId' => $spaceId, 'url' => $url, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'createUrl',
                ['spaceId' => $spaceId, 'url' => $url],
                'Failed to create the webhook URL.',
            );
        }
    }

    public function deleteListener(int $spaceId, int $listenerId): void
    {
        $this->logger->debug("Deleting Webhook Listener.", [
            'listenerId' => $listenerId,
            'spaceId' => $spaceId,
        ]);

        try {
            $this->webhookListenerService->deleteWebhooksListenersId($listenerId, $spaceId);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to delete the webhook listener.', ['spaceId' => $spaceId, 'listenerId' => $listenerId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'deleteListener',
                ['spaceId' => $spaceId, 'listenerId' => $listenerId],
                'Failed to delete the webhook listener.',
            );
        }
    }

    public function deleteUrl(int $spaceId, int $webhookUrlId): void
    {
        $this->logger->debug("Deleting Webhook URL.", [
            'webhookUrlId' => $webhookUrlId,
            'spaceId' => $spaceId,
        ]);

        try {
            $this->webhookUrlService->deleteWebhooksUrlsId($webhookUrlId, $spaceId);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to delete the webhook URL.', ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'deleteUrl',
                ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId],
                'Failed to delete the webhook URL.',
            );
        }
    }

    public function getWebhookListeners(int $spaceId, int $urlId): WebhookListenerCollection
    {
        $this->logger->debug("Getting Webhook Listeners for URL.", [
            'urlId' => $urlId,
            'spaceId' => $spaceId,
        ]);

        try {
            $records = $this->fetchAllPages(
                fn (int $offset, int $limit, string $order) => $this->webhookListenerService
                    ->getWebhooksListenersSearch($spaceId, null, $limit, $offset, $order, "url.id:$urlId"),
                'getWebhookListeners',
                ['spaceId' => $spaceId, 'urlId' => $urlId],
            );

            // Deleted listeners are left out here rather than in the query, which only
            // takes the URL condition as it is verified against the API.
            $records = array_filter(
                $records,
                static fn (SdkWebhookListener $listener): bool => !in_array(
                    (string) $listener->getState(),
                    [State::DELETING->value, State::DELETED->value],
                    true,
                ),
            );

            return new WebhookListenerCollection(...array_map([$this, 'mapToWebhookListener'], array_values($records)));
        } catch (WebhookManagementException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to fetch the webhook listeners.', ['spaceId' => $spaceId, 'urlId' => $urlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'getWebhookListeners',
                ['spaceId' => $spaceId, 'urlId' => $urlId],
                'Failed to fetch the webhook listeners.',
            );
        }
    }

    public function getWebhookUrls(int $spaceId, ?string $state = 'ACTIVE'): WebhookUrlCollection
    {
        $this->logger->debug("Getting Webhook URLs.", [
            'spaceId' => $spaceId,
            'state' => $state,
        ]);

        try {
            $query = $state !== null ? "state:$state" : self::NOT_DELETED_QUERY;
            $records = $this->fetchAllPages(
                fn (int $offset, int $limit, string $order) => $this->webhookUrlService
                    ->getWebhooksUrlsSearch($spaceId, null, $limit, $offset, $order, $query),
                'getWebhookUrls',
                ['spaceId' => $spaceId, 'state' => $state],
            );

            return new WebhookUrlCollection(...array_map([$this, 'mapToWebhookUrl'], $records));
        } catch (WebhookManagementException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to fetch the webhook URLs.', ['spaceId' => $spaceId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'getWebhookUrls',
                ['spaceId' => $spaceId],
                'Failed to fetch the webhook URLs.',
            );
        }
    }

    public function listListeners(int $spaceId): WebhookListenerCollection
    {
        $this->logger->debug("Listing Webhook Listeners.", ['spaceId' => $spaceId]);

        try {
            $records = $this->fetchAllPages(
                fn (int $offset, int $limit, string $order) => $this->webhookListenerService
                    ->getWebhooksListenersSearch($spaceId, null, $limit, $offset, $order, self::NOT_DELETED_QUERY),
                'listListeners',
                ['spaceId' => $spaceId],
            );

            return new WebhookListenerCollection(...array_map([$this, 'mapToWebhookListener'], $records));
        } catch (WebhookManagementException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to list the webhook listeners.', ['spaceId' => $spaceId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'listListeners',
                ['spaceId' => $spaceId],
                'Failed to list the webhook listeners.',
            );
        }
    }

    public function updateListener(int $spaceId, int $listenerId, WebhookListenerEnum $entity, array $eventStates): WebhookListener
    {
        $this->logger->debug("Updating Webhook Listener.", [
            'listenerId' => $listenerId,
            'spaceId' => $spaceId,
            'entity' => $entity->value,
        ]);

        try {
            $currentListener = $this->webhookListenerService->getWebhooksListenersId($listenerId, $spaceId);

            $update = new SdkWebhookListenerUpdate();
            $update->setVersion($currentListener->getVersion());
            $update->setEntityStates($eventStates);

            // patchWebhooksListenersId returns the fully hydrated, updated listener entity.
            $result = $this->webhookListenerService->patchWebhooksListenersId($listenerId, $spaceId, $update);

            return $this->mapToWebhookListener($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update the webhook listener.', ['spaceId' => $spaceId, 'listenerId' => $listenerId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'updateListener',
                ['spaceId' => $spaceId, 'listenerId' => $listenerId],
                'Failed to update the webhook listener.',
            );
        }
    }

    public function updateUrl(int $spaceId, int $webhookUrlId, string $newUrl): WebhookUrl
    {
        $this->logger->debug("Updating Webhook URL.", [
            'webhookUrlId' => $webhookUrlId,
            'spaceId' => $spaceId,
            'newUrl' => $newUrl,
        ]);

        try {
            $currentUrl = $this->webhookUrlService->getWebhooksUrlsId($webhookUrlId, $spaceId);

            $update = new SdkWebhookUrlUpdate();
            $update->setVersion($currentUrl->getVersion());
            $update->setName($currentUrl->getName());
            $update->setState($currentUrl->getState());
            $update->setUrl($newUrl);

            // patchWebhooksUrlsId returns the fully hydrated, updated URL entity.
            $result = $this->webhookUrlService->patchWebhooksUrlsId($webhookUrlId, $spaceId, $update);

            return $this->mapToWebhookUrl($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update the webhook URL.', ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'updateUrl',
                ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId],
                'Failed to update the webhook URL.',
            );
        }
    }

}
