<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Settings;

/**
 * Interface for providing configuration settings needed by plugin-core.
 * This must be implemented by the client plugin.
 */
interface SettingsProviderInterface
{
    /**
     * The API secret of the application user that PluginCore authenticates with.
     * Required: Settings::getApiKey() throws when it is empty.
     */
    public function getApiKey(): ?string;

    /**
     * The API base URL, such as a staging address.
     * Return null to use the Wallee production URL.
     */
    public function getBaseUrl(): ?string;

    /**
     * How the payment form is shown to the customer: on the payment page, in an
     * iframe or in a lightbox.
     */
    public function getIntegrationMode(): IntegrationMode;

    /**
     * Should PluginCore balance a small gap between the line items and the expected
     * total with an adjustment line item?
     * Return null for the default of true.
     */
    public function getLineItemConsistencyEnabled(): ?bool;

    /**
     * The largest gap between the line items and the expected total that the
     * adjustment line may balance, in minor units of the transaction's currency
     * (cents for EUR, yen for JPY, fils for BHD). A larger gap aborts the checkout.
     * Return null for the default of 10 (0.10 EUR, 10 JPY, 0.010 BHD).
     */
    public function getLineItemConsistencyMaxMinorUnits(): ?int;

    /**
     * The level PluginCore logs at: 'DEBUG' (or Monolog's '100') for debug messages,
     * anything else for 'INFO'.
     * Return null for the default of 'INFO'.
     */
    public function getLogLevel(): ?string;

    /**
     * Should transactions carry each address's country and no other personal data
     * until the order is placed?
     * Return null for the default of false.
     */
    public function getPrivacyModeEnabled(): ?bool;

    /**
     * The ID of the space that transactions are created in.
     * Required: Settings::getSpaceId() throws when it is empty.
     */
    public function getSpaceId(): ?int;

    /**
     * The ID of the application user that PluginCore authenticates with.
     * Required: Settings::getUserId() throws when it is empty.
     */
    public function getUserId(): ?int;

    /**
     * Whether the merchant has switched Express Checkout on.
     *
     * Implementations should return null to use the default, which is off: Express Checkout
     * is an opt-in feature, and a shop that has not configured it must render no wallet widget
     * and create no session.
     */
    public function isExpressCheckoutEnabled(): ?bool;
}
