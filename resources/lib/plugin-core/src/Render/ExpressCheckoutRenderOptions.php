<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Render;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;

/**
 * How the Express Checkout wallet widget is placed on the page.
 *
 * These are presentation choices only. The widget's content — which wallets appear, in which
 * currency, for which cart — is decided by the session the Wallee Portal issued,
 * and nothing here can change it.
 *
 * The container ID is restricted to a conservative character set because it is written into
 * both an HTML attribute and a JavaScript string literal, and the handler script looks it up as a
 * CSS selector (`#` + ID), which fails for an ID starting with a digit. So it must start with a
 * letter and continue with letters, digits, hyphens and underscores.
 */
final readonly class ExpressCheckoutRenderOptions
{
    use JsonStringableTrait;

    /**
     * The widest layout the handler script accepts.
     */
    public const MAX_COLUMNS = 6;

    /**
     * The tallest layout the handler script accepts.
     */
    public const MAX_ROWS = 10;

    /**
     * @param string $containerId The ID of the element the wallet buttons are rendered into.
     *        A letter first, then letters, digits, hyphens and underscores.
     * @param int|null $maxColumns How many wallet buttons sit side by side, from 1 to 6.
     *        Null leaves the handler script's own default (2).
     * @param int|null $maxRows How many rows of wallet buttons are shown, from 1 to 10. Null
     *        leaves the handler script's own default (unlimited).
     * @param string|null $nonce The Content Security Policy nonce to apply to both script tags.
     * @throws \InvalidArgumentException If the container ID is blank or carries characters
     *         outside the allowed set, or if a layout bound is outside the handler's range.
     */
    public function __construct(
        public string $containerId = 'express-checkout-container',
        public ?int $maxColumns = null,
        public ?int $maxRows = null,
        public ?string $nonce = null,
    ) {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $containerId) !== 1) {
            throw new \InvalidArgumentException(
                'Express Checkout container ID must start with a letter and contain only letters, digits, hyphens and underscores.',
            );
        }

        if ($maxColumns !== null && ($maxColumns < 1 || $maxColumns > self::MAX_COLUMNS)) {
            throw new \InvalidArgumentException(
                sprintf('Express Checkout maxColumns must be between 1 and %d.', self::MAX_COLUMNS),
            );
        }

        if ($maxRows !== null && ($maxRows < 1 || $maxRows > self::MAX_ROWS)) {
            throw new \InvalidArgumentException(
                sprintf('Express Checkout maxRows must be between 1 and %d.', self::MAX_ROWS),
            );
        }
    }
}
