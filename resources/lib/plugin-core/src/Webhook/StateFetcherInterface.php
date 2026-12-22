<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

use Wallee\PluginCore\Http\Request;

/**
 * Defines the contract for a class that can resolve the state of a webhook.
 * Implementations can use various strategies, such as API calls or payload decryption.
 */
interface StateFetcherInterface
{
    /**
     * Fetches the clear-text state for a given webhook request.
     *
     * @param Request $request The incoming request object.
     * @param int $entityId The ID of the primary entity associated with the webhook.
     * @return string The resolved state.
     * @throws \InvalidArgumentException To ignore the webhook: it is logged and not delivered again.
     * @throws \Exception If the state cannot be resolved.
     */
    public function fetchState(Request $request, int $entityId): string;
}
