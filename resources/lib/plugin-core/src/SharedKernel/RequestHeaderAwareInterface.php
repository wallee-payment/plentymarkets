<?php

declare(strict_types=1);

namespace Wallee\PluginCore\SharedKernel;

/**
 * An object whose API calls can carry an extra HTTP header.
 */
interface RequestHeaderAwareInterface
{
    /**
     * Returns a copy whose API calls carry an extra header.
     *
     * The copy sends the header with every API call it makes; this object is left unchanged.
     *
     * @param string $name The header name. It must start with `x-` and contain only
     *        letters, digits and hyphens; it is lowercased. Headers that authenticate
     *        the call or identify the SDK, shop system or plugin cannot be set.
     * @param string $value The header value, on a single line.
     * @return static A copy carrying the header.
     * @throws \InvalidArgumentException If the name is not allowed or the value spans lines.
     */
    public function withHeader(string $name, string $value): static;
}
