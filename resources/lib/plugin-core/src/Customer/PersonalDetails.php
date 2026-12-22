<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Customer;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\StringSanitizer;

/**
 * Identity data describing the customer as a person, independent of any
 * postal address.
 *
 * Invisible characters and line breaks are removed from every text field, and
 * all but `$emailAddress` are truncated to the gateway's maximum length (a
 * shortened email address could belong to someone else). This DTO is
 * immutable, so it is self-sanitized in the constructor rather than via a
 * later `sanitize()` call.
 */
class PersonalDetails
{
    use JsonStringableTrait;

    public readonly ?string $emailAddress;
    public readonly ?string $familyName;
    public readonly ?string $givenName;
    public readonly ?string $mobilePhoneNumber;
    public readonly ?string $salutation;
    public readonly ?string $socialSecurityNumber;

    public function __construct(
        public readonly ?\DateTimeImmutable $dateOfBirth = null,
        ?string $emailAddress = null,
        ?string $familyName = null,
        public readonly ?Gender $gender = null,
        ?string $givenName = null,
        ?string $mobilePhoneNumber = null,
        ?string $salutation = null, // e.g., 'Mrs', 'Mr', 'Dr'
        ?string $socialSecurityNumber = null,
    ) {
        $this->emailAddress = $emailAddress !== null ? trim(StringSanitizer::clean($emailAddress)) : null;
        $this->familyName = StringSanitizer::clean($familyName, 100);
        $this->givenName = StringSanitizer::clean($givenName, 100);
        $this->mobilePhoneNumber = StringSanitizer::clean($mobilePhoneNumber, 100);
        $this->salutation = StringSanitizer::clean($salutation, 20);
        $this->socialSecurityNumber = StringSanitizer::clean($socialSecurityNumber, 100);
    }
}
