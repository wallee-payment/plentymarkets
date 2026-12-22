<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

use Wallee\PluginCore\Log\DomainLoggerTrait;

/**
 * Maps an API state onto a domain state enum whose values equal the API's.
 *
 * Every state the domain enum knows maps by value, so no hand-kept list can miss
 * one. A state the API reports but the domain does not know yet must neither
 * break a read nor pass for an actionable state: it maps to the given fallback,
 * chosen by the caller as the state that cannot trigger money movement or
 * fulfilment, and a warning with the raw value is logged so the new state gets
 * noticed.
 *
 * Consuming classes must also use {@see DomainLoggerTrait}.
 */
trait StateMapperTrait
{
    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enumClass The domain state enum.
     * @param mixed $rawState The state as reported by the API.
     * @param T $fallback The state used when the reported one is unknown.
     * @param string $entity The entity name, for the log message (e.g. 'transaction').
     * @param array<string, mixed> $context Identifies the entity in the log (its ID, space, ...).
     * @return T
     */
    private function mapApiState(string $enumClass, mixed $rawState, \BackedEnum $fallback, string $entity, array $context): \BackedEnum
    {
        $state = $enumClass::tryFrom((string) $rawState);
        if ($state !== null) {
            return $state;
        }

        $this->logger->warning("Unknown {$entity} state reported by the API: treated as {$fallback->value}.", $context + [
            'state' => $rawState === null ? null : (string) $rawState,
            'fallbackState' => $fallback->value,
        ]);

        return $fallback;
    }
}
