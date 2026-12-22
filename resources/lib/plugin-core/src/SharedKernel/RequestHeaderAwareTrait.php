<?php

declare(strict_types=1);

namespace Wallee\PluginCore\SharedKernel;

/**
 * Implements {@see RequestHeaderAwareInterface} for a class whose API calls go through
 * its dependencies.
 *
 * The copy gets a copy of every dependency that implements the interface, each carrying
 * the header, so a dependency added later is covered without further code. Those
 * dependencies must not be readonly properties, since the copy replaces them.
 */
trait RequestHeaderAwareTrait
{
    /**
     * Returns a copy whose API calls carry an extra header.
     *
     * Every API call of an operation called on the copy sends the header, including the
     * calls it makes through other services. This object is left unchanged, so call the
     * operation on the returned copy:
     * `$transactionService->withHeader('x-example-header', 'example-value')->upsert(...)`.
     * Chain the call to send several headers.
     *
     * @param string $name The header name. It must start with `x-` and contain only
     *        letters, digits and hyphens; it is lowercased. Headers that authenticate
     *        the call or identify the SDK, shop system or plugin cannot be set.
     * @param string $value The header value, on a single line.
     * @return static A copy carrying the header.
     * @throws \InvalidArgumentException If the name is not allowed or the value spans lines.
     */
    #[\NoDiscard]
    public function withHeader(string $name, string $value): static
    {
        $copy = clone $this;
        foreach (get_object_vars($this) as $property => $dependency) {
            if ($dependency instanceof RequestHeaderAwareInterface) {
                $copy->{$property} = $dependency->withHeader($name, $value);
            }
        }

        return $copy;
    }
}
