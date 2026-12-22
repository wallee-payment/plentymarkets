<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Customer;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\StringSanitizer;

/**
 * Identity data describing the customer as a legal entity, independent of any
 * postal address.
 *
 * Invisible characters and line breaks are removed from every field, and each
 * is truncated to 100 characters, matching the gateway's field constraints —
 * this DTO is immutable, so it is self-sanitized in the constructor rather
 * than via a later `sanitize()` call.
 */
class CompanyDetails
{
    use JsonStringableTrait;

    public readonly ?string $commercialRegisterNumber;
    public readonly ?string $organizationName;
    public readonly ?string $salesTaxNumber;

    public function __construct(
        ?string $commercialRegisterNumber = null,
        ?string $organizationName = null,
        ?string $salesTaxNumber = null,
    ) {
        $this->commercialRegisterNumber = StringSanitizer::clean($commercialRegisterNumber, 100);
        $this->organizationName = StringSanitizer::clean($organizationName, 100);
        $this->salesTaxNumber = StringSanitizer::clean($salesTaxNumber, 100);
    }
}
