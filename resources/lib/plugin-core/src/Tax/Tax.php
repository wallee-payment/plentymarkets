<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tax;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\StringSanitizer;

class Tax
{
    use JsonStringableTrait;

    public readonly string $title;

    /**
     * @param string $title The tax title (at least 2 visible characters;
     *                      silently truncated to 40 if longer).
     * @param float $rate The tax rate as a percentage (e.g., 19.0 for 19%)
     */
    public function __construct(
        string $title,
        public readonly float $rate,
    ) {
        $title = StringSanitizer::clean($title, 40);

        // SDK Constraint: Title must be at least 2 characters. There's no
        // sensible way to self-sanitize a too-short title, so this is the
        // one case that still fails fast rather than silently truncating.
        if (mb_strlen($title) < 2) {
            throw new \InvalidArgumentException("Tax title must be at least 2 characters. Got: '$title'");
        }

        $this->title = $title;
    }
}
