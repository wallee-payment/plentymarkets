<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Address;

use Wallee\PluginCore\SharedKernel\JsonStringableTrait;
use Wallee\PluginCore\SharedKernel\StringSanitizer;

class Address
{
    use JsonStringableTrait;

    public ?string $city = null;
    public ?string $country = null; // ISO 3166-1 alpha-2 (e.g., 'US', 'DE')
    public ?string $dependentLocality = null;
    public ?string $phoneNumber = null;
    public ?string $postalState = null; // ISO 3166-2 subdivision code, e.g., 'US-CA'
    public ?string $postcode = null;
    public ?string $sortingCode = null;
    public ?string $street = null;

    /**
     * Normalizes this address in place to satisfy gateway field constraints:
     * replaces line breaks with spaces and removes invisible characters in
     * every field, and truncates the fields that have a maximum length.
     *
     * Call this after populating the address and before handing it to a
     * gateway, so shop data the API would reject never reaches it.
     */
    public function sanitize(): void
    {
        $this->city = StringSanitizer::clean($this->city, 100);
        $this->country = StringSanitizer::clean($this->country);
        $this->dependentLocality = StringSanitizer::clean($this->dependentLocality, 100);
        $this->phoneNumber = StringSanitizer::clean($this->phoneNumber, 100);
        $this->postalState = StringSanitizer::clean($this->postalState);
        $this->postcode = StringSanitizer::clean($this->postcode, 40);
        $this->sortingCode = StringSanitizer::clean($this->sortingCode, 100);
        $this->street = StringSanitizer::clean($this->street, 300);
    }
}
