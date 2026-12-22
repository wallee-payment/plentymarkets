<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Settings;

/**
 * Provides access to validated configuration settings.
 * It uses a SettingsProviderInterface to fetch the raw values.
 */
class Settings
{
    public const DEFAULT_LINE_ITEM_CONSISTENCY_MAX_MINOR_UNITS = 10;

    // Define our own dependency-free constants for log levels
    public const LOG_LEVEL_DEBUG = 'DEBUG';
    public const LOG_LEVEL_INFO = 'INFO';

    // Define the numeric string value for Monolog's DEBUG level
    private const MONOLOG_DEBUG_LEVEL = '100';

    public function __construct(
        private readonly SettingsProviderInterface $provider,
    ) {
    }

    public function getSpaceId(): int
    {
        $value = $this->provider->getSpaceId();
        if (empty($value)) {
            throw new \InvalidArgumentException('Wallee Space ID is missing or invalid.');
        }
        return (int) $value;
    }

    public function getUserId(): int
    {
        $value = $this->provider->getUserId();
        if (empty($value)) {
            throw new \InvalidArgumentException('Wallee User ID is missing or invalid.');
        }
        return (int) $value;
    }

    public function getApiKey(): string
    {
        $value = $this->provider->getApiKey();
        if (empty($value)) {
            throw new \InvalidArgumentException('Wallee API Key is missing or invalid.');
        }
        return (string) $value;
    }

    /**
     * Gets the configured log level string ('INFO' or 'DEBUG').
     * Defaults to 'INFO' if not provided or not 'DEBUG'.
     */
    public function getLogLevel(): string
    {
        $level = (string) $this->provider->getLogLevel();

        // Check for either the string 'DEBUG' (case-insensitive)
        // or the Monolog numeric string '100'.
        if (strtoupper($level) === self::LOG_LEVEL_DEBUG || $level === self::MONOLOG_DEBUG_LEVEL) {
            return self::LOG_LEVEL_DEBUG;
        }

        // Default to INFO for all other cases (e.g., 'INFO', '200', null, empty)
        return self::LOG_LEVEL_INFO;
    }

    /**
     * Checks if line item consistency (auto-correction) is enabled.
     * Defaults to TRUE if not explicitly disabled.
     */
    public function isLineItemConsistencyEnabled(): bool
    {
        // Default to true if null
        return $this->provider->getLineItemConsistencyEnabled() ?? true;
    }

    /**
     * The largest gap the rounding adjustment may balance, in minor units of the
     * transaction's currency. Defaults to 10 if not set.
     *
     * @throws \InvalidArgumentException If the configured value is negative.
     */
    public function getLineItemConsistencyMaxMinorUnits(): int
    {
        $value = $this->provider->getLineItemConsistencyMaxMinorUnits() ?? self::DEFAULT_LINE_ITEM_CONSISTENCY_MAX_MINOR_UNITS;
        if ($value < 0) {
            throw new \InvalidArgumentException(
                "The line item consistency cap must not be negative, {$value} given.",
            );
        }

        return $value;
    }

    public function getIntegrationMode(): IntegrationMode
    {
        // Fallback is also PAYMENT_PAGE to be double safe
        return $this->provider->getIntegrationMode() ?? IntegrationMode::PAYMENT_PAGE;
    }

    /**
     * Returns the API Base URL.
     * Can be overridden via database setting 'base_url' for Staging/Testing.
     */
    public function getBaseUrl(): string
    {
        // Attempt to fetch the base URL from the database via the provider.
        $customUrl = $this->provider->getBaseUrl();

        if (!empty($customUrl) && is_string($customUrl)) {
            return rtrim($customUrl, '/');
        }

        // Fallback to the production URL if no custom URL is provided.
        return 'https://app-wallee.com';
    }

    /**
     * Checks if privacy mode is enabled: until the order is placed, transactions carry
     * each address's country and no other personal data.
     * Defaults to FALSE if not set.
     */
    public function isPrivacyModeEnabled(): bool
    {
        return $this->provider->getPrivacyModeEnabled() ?? false;
    }
}
