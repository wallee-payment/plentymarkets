<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * Class WebhookListener
 *
 * DTO representing a Webhook Listener in the Wallee Portal.
 */
class WebhookListener
{
    use JsonStringableTrait;

    /**
     * @param int $id
     * @param string $name
     * @param int $entityId
     * @param array<string> $entityStates
     * @param bool $payloadSignatureEnabled Whether the listener sends signed payloads carrying the entity's state.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $entityId,
        public readonly array $entityStates,
        public readonly bool $payloadSignatureEnabled = false,
    ) {
    }
}
