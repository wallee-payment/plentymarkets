<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Webhook\Exception\CommandException;
use Wallee\Sdk\Service\DeliveryIndicationsService;
use Wallee\Sdk\Service\ManualTasksService;
use Wallee\Sdk\Service\PaymentMethodConfigurationsService;
use Wallee\Sdk\Service\RefundsService;
use Wallee\Sdk\Service\TokensService;
use Wallee\Sdk\Service\TokenVersionsService;
use Wallee\Sdk\Service\TransactionCompletionsService;
use Wallee\Sdk\Service\TransactionInvoicesService;
use Wallee\Sdk\Service\TransactionsService;
use Wallee\Sdk\Service\TransactionVoidsService;

/**
 * Default implementation for fetching the remote state of an entity.
 */
class DefaultStateFetcher implements StateFetcherInterface
{
    /**
     * Constructs the DefaultStateFetcher.
     *
     * @param SdkProvider $sdkProvider The SDK provider.
     * @param Settings $settings The plugin settings.
     * @param WebhookSignatureGatewayInterface $signatureGateway Validates signed payloads.
     */
    public function __construct(
        private readonly SdkProvider $sdkProvider,
        private readonly Settings $settings,
        private readonly WebhookSignatureGatewayInterface $signatureGateway,
    ) {
    }

    /**
     * Fetches the state for the given webhook request.
     *
     * @param Request $request The incoming request object.
     * @param int $entityId The ID of the entity.
     * @return string The resolved state.
     * @throws \InvalidArgumentException If the webhook comes from a space this shop does not use.
     * @throws \Exception If the state cannot be fetched or validation fails.
     */
    public function fetchState(Request $request, int $entityId): string
    {
        // A valid signature proves who sent the webhook, not that it is about this shop:
        // the webhooks of every other space are correctly signed too.
        $spaceId = (int) $request->get('spaceId');
        if (!$this->isConfiguredSpace($spaceId)) {
            throw new \InvalidArgumentException("The webhook comes from space $spaceId, which this shop does not use.");
        }

        // Resolve signature header to determine if state is securely signed.
        $signatureHeader = $request->getHeader('x-signature', );

        if ($signatureHeader) {
            // Validating the signed body allows resolving the state without external API calls.
            if ($this->signatureGateway->validate($signatureHeader, $request->getRawBody())) {
                $body = $request->body;
                if (empty($body['state'])) {
                    throw new CommandException(
                        "Webhook payload is signed but missing 'state' field.",
                        new LocalizedString("Webhook payload is signed but missing state."),
                    );
                }
                return (string) $body['state'];
            }

            throw new CommandException(
                "Invalid webhook signature: validation check failed.",
                new LocalizedString("Invalid webhook signature."),
            );
        }

        // Without a signature, fall back to the legacy path which retrieves the state from the API.
        $body = $request->body;
        $technicalName = $body['listenerEntityTechnicalName'] ?? null;

        // The technical name of the entity must be present to select the correct SDK service.
        if (empty($technicalName)) {
            throw new CommandException(
                "Unsigned webhook payload missing 'listenerEntityTechnicalName'.",
                new LocalizedString("Webhook payload missing entity name."),
            );
        }

        // Resolve the service class before the retry loop to avoid retrying unsupported entities.
        $serviceClass = $this->getServiceClass((string) $technicalName, );

        // Retry the API request to handle transient network issues or race conditions.
        $maxRetries = 10;
        for ($i = 0; $i < $maxRetries; $i++) {
            try {
                return $this->fetchStateFromApi(
                    $serviceClass,
                    $spaceId,
                    $entityId,
                );
            } catch (\Exception $e) {
                // On last retry, propagate the exception to fail the command.
                if ($i === $maxRetries - 1) {
                    throw $e;
                }
                sleep($i * 2, );
            }
        }

        throw new CommandException(
            "Failed to fetch state for entity '$technicalName' with ID $entityId after $maxRetries retries.",
            new LocalizedString('Failed to fetch state for entity after maximum retries.'),
        );
    }

    /**
     * Helper to dynamically fetch the remote state from the Wallee Portal API.
     *
     * @param class-string<object> $serviceClass The SDK service class name.
     * @param int $spaceId The space the entity belongs to.
     * @param int $entityId The ID of the entity.
     * @return string The resolved remote state.
     */
    private function fetchStateFromApi(string $serviceClass, int $spaceId, int $entityId): string
    {
        // Instantiate the service dynamically and perform the read operation.
        $service = $this->sdkProvider->getService($serviceClass, );

        if (method_exists($service, 'read', )) {
            $result = $service->read(
                $spaceId,
                $entityId,
            );
        } else {
            $methodName = match ($serviceClass) {
                DeliveryIndicationsService::class => 'getPaymentDeliveryIndicationsId',
                ManualTasksService::class => 'getManualTasksId',
                PaymentMethodConfigurationsService::class => 'getPaymentMethodConfigurationsId',
                RefundsService::class => 'getPaymentRefundsId',
                TokensService::class => 'getPaymentTokensId',
                TokenVersionsService::class => 'getPaymentTokenVersionsId',
                TransactionsService::class => 'getPaymentTransactionsId',
                TransactionCompletionsService::class => 'getPaymentTransactionsCompletionsId',
                TransactionInvoicesService::class => 'getPaymentTransactionsInvoicesId',
                TransactionVoidsService::class => 'getPaymentTransactionsVoidsId',
                default => 'read',
            };

            $result = $service->$methodName(
                $entityId,
                $spaceId,
            );
        }

        return (string) $result->getState();
    }

    /**
     * Maps the technical name of the entity to its corresponding SDK service class.
     *
     * @param string $technicalName The technical name of the entity.
     * @return string The SDK service class name.
     * @throws CommandException If the technical name is not supported.
     */
    private function getServiceClass(string $technicalName): string
    {
        return match ($technicalName) {
            'DeliveryIndication' => DeliveryIndicationsService::class,
            'ManualTask' => ManualTasksService::class,
            'PaymentMethodConfiguration' => PaymentMethodConfigurationsService::class,
            'Refund' => RefundsService::class,
            'Token' => TokensService::class,
            'TokenVersion' => TokenVersionsService::class,
            'Transaction' => TransactionsService::class,
            'TransactionCompletion' => TransactionCompletionsService::class,
            'TransactionInvoice' => TransactionInvoicesService::class,
            'TransactionVoid' => TransactionVoidsService::class,
            default => throw new CommandException(
                "Legacy state fetching not supported for entity: " . $technicalName,
                new LocalizedString('Legacy state fetching not supported for this entity type.'),
            ),
        };
    }

    /**
     * Whether the shop uses the space a webhook comes from.
     *
     * Override it when the shop uses several spaces, such as one per website: accept each of
     * them, or the webhooks of the others are ignored.
     *
     * @param int $spaceId The space ID in the webhook's payload.
     * @return bool True to process the webhook, false to ignore it.
     */
    protected function isConfiguredSpace(int $spaceId): bool
    {
        return $spaceId === $this->settings->getSpaceId();
    }
}
