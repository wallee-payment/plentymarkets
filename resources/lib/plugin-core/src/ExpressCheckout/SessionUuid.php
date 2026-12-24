<?php

declare(strict_types=1);

namespace Wallee\PluginCore\ExpressCheckout;

/**
 * The unguessable correlation identifier PluginCore mints for one Express Checkout session.
 *
 * Two inbound surfaces — the shipping callback and the post-approval redirect —
 * arrive knowing only this value, and resolve it to a session through
 * `SessionPersistenceInterface::findSessionId()`. The shipping callback carries no signature and
 * no HMAC, so **this value is the only thing protecting it**: an attacker who can guess a session
 * UUID can drive the shop's shipping engine at will.
 *
 * That is why the value object exists at all, and why its constructor is private:
 *
 * - {@see generate()} is the only way to mint a new one, and it uses a CSPRNG. Shop plugins never
 *   generate session UUIDs — a shop plugin that supplied its own would sooner or later supply a
 *   sequential order ID, which is enumerable and would silently remove the only protection the
 *   callback has.
 * - {@see fromString()} is the only way to rebuild one from an inbound request, and it validates
 *   the format before anything else looks at it.
 *
 * Values are RFC 4122 version 4 UUIDs in canonical lowercase form.
 */
final readonly class SessionUuid implements \JsonSerializable, \Stringable
{
    /**
     * Canonical RFC 4122 version 4 UUID, lowercase: eight-four-four-four-twelve hex digits, with
     * the version nibble fixed at `4` and the variant nibble one of `8`, `9`, `a` or `b`.
     */
    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /**
     * @param string $value The validated, canonical lowercase UUID.
     */
    private function __construct(
        public string $value,
    ) {
    }

    /**
     * Mints a new session UUID from a cryptographically secure random source.
     *
     * Uses `random_bytes()`, which draws from the platform CSPRNG, rather than `uniqid()`,
     * `mt_rand()` or a timestamp — all of which are predictable enough to enumerate.
     *
     * @return self A fresh, unguessable session UUID.
     * @throws \Random\RandomException If the platform cannot supply cryptographically secure
     *         randomness. Failing here is correct: a session UUID from a degraded source would
     *         look valid while providing no protection at all.
     */
    public static function generate(): self
    {
        $bytes = random_bytes(16);

        // Pin the version (4) and variant (RFC 4122) nibbles, as the specification requires.
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        /** @var list<string> $segments */
        $segments = str_split(bin2hex($bytes), 4);

        return new self(sprintf(
            '%s%s-%s-%s-%s-%s%s%s',
            ...$segments,
        ));
    }

    /**
     * Rebuilds a session UUID from an inbound value, such as the one embedded in a shipping
     * callback or merchant redirect URL.
     *
     * Case is normalized, since URLs are routinely rewritten by proxies and mail clients, but
     * nothing else is: a value that is not a version 4 UUID is rejected rather than repaired.
     * Rejecting early keeps malformed and probing traffic away from session lookups and the
     * shipping engine.
     *
     * @param string $value The candidate UUID, in any letter case.
     * @return self The parsed session UUID.
     * @throws \InvalidArgumentException If the value is not a canonical version 4 UUID.
     */
    public static function fromString(string $value): self
    {
        $normalized = strtolower(trim($value));

        if (preg_match(self::PATTERN, $normalized) !== 1) {
            throw new \InvalidArgumentException('Invalid Express Checkout session UUID.');
        }

        return new self($normalized);
    }

    /**
     * Whether this UUID and the given one identify the same session.
     *
     * @param self $other The UUID to compare against.
     * @return bool True when both carry the same canonical value.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * @return string The canonical lowercase UUID.
     */
    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * @return string The canonical lowercase UUID.
     */
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
