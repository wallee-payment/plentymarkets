<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

/**
 * The widget credential the Wallee Portal issues when a session is created.
 *
 * This is the one session value that legitimately reaches the browser: the frontend handler
 * script is bootstrapped with it, and it is what lets the wallet widget talk to the Portal. It is
 * **not** interchangeable with {@see SessionUuid}, and the distinction matters:
 *
 * - The token is issued by the Portal and belongs in the DOM.
 * - The UUID is minted by PluginCore, addresses the shop's own callback and redirect routes, and
 *   must never be rendered into the page.
 *
 * Wrapping the token in its own type keeps those two strings from being passed to each other's
 * APIs, which a pair of bare `string` parameters would happily allow.
 */
final readonly class SessionToken implements \JsonSerializable, \Stringable
{
    /**
     * @param string $value The token exactly as the Portal issued it.
     * @throws \InvalidArgumentException If the value is blank. A blank token renders a widget
     *         that can never load, and failing here reports the problem where it happened
     *         instead of as an unexplained client-side failure.
     */
    public function __construct(
        public string $value,
    ) {
        if (trim($value) === '') {
            throw new \InvalidArgumentException('Express Checkout session token must not be blank.');
        }
    }

    /**
     * @return string The raw token value.
     */
    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * @return string The raw token value.
     */
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
