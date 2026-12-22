<?php

declare(strict_types=1);

namespace Wallee\PluginCore\SharedKernel;

/**
 * Reusable string normalization for DTOs that self-sanitize before their
 * data reaches the gateway (e.g. enforcing max field lengths, stripping
 * characters the API payload cannot carry).
 */
final class StringSanitizer
{
    /**
     * Prepares free text (a name, a street, ...) for the API, which rejects
     * the whole request if such a field contains an invisible character.
     *
     * Repairs broken encoding, replaces line breaks with spaces, removes
     * invisible characters (control and zero-width characters, soft hyphens,
     * ...) and then shortens the text to `$maxLength` characters, if given.
     *
     * @return ($value is null ? null : string)
     */
    public static function clean(?string $value, ?int $maxLength = null): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = self::stripLineBreaks(self::repairEncoding($value));
        // \p{C} are the invisible characters. The API accepts one of them: the tab.
        $value = (string) preg_replace('/[^\P{C}\t]/u', '', $value);

        return $maxLength === null ? $value : self::truncate($value, $maxLength);
    }

    /**
     * Replaces bytes that are not valid UTF-8 with "?". A single one anywhere
     * in a request makes the API reject it as empty.
     */
    public static function repairEncoding(string $value): string
    {
        return mb_scrub($value, 'UTF-8');
    }

    /**
     * Replaces each line break character, including the Unicode ones, with a
     * space, since gateway fields typically expect a single line of text.
     */
    public static function stripLineBreaks(string $value): string
    {
        return str_replace(["\r", "\n", "\u{85}", "\u{2028}", "\u{2029}"], ' ', $value);
    }

    /**
     * Truncates a string to at most $length characters, counting
     * multi-byte characters (e.g. accented letters, CJK) as a single
     * character rather than by raw byte count.
     */
    public static function truncate(string $value, int $length): string
    {
        return mb_substr($value, 0, $length);
    }
}
