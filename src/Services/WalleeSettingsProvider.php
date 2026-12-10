<?php
namespace Wallee\Services;

use Plenty\Plugin\ConfigRepository;
use WhitelabelMachineName\PluginCore\Settings\DefaultSettingsProvider;
use WhitelabelMachineName\PluginCore\Settings\IntegrationMode;

/**
 * Bridges plugin-core's Settings port onto this plugin's own Plenty config keys
 * (unchanged since the legacy SDK integration: wallee.api_user_id,
 * .api_user_key, .space_id, already present in config.json).
 */
class WalleeSettingsProvider extends DefaultSettingsProvider
{

    /**
     *
     * @var ConfigRepository
     */
    private $config;

    /**
     *
     * @param ConfigRepository $config
     */
    public function __construct(ConfigRepository $config)
    {
        $this->config = $config;
    }

    public function getApiKey(): ?string
    {
        $value = $this->config->get('wallee.api_user_key');
        return $value !== null && $value !== '' ? (string) $value : null;
    }

    public function getUserId(): ?int
    {
        $value = $this->config->get('wallee.api_user_id');
        return $value !== null && $value !== '' ? (int) $value : null;
    }

    public function getSpaceId(): ?int
    {
        $value = $this->config->get('wallee.space_id');
        return $value !== null && $value !== '' ? (int) $value : null;
    }

    /**
     * GATEWAY_BASE_PATH is rewritten at build time by the same "https://app-wallee.com/"
     * placeholder rule that produces every brand's real gateway endpoint, so returning it
     * here keeps plugin-core and the rest of this plugin (e.g. AbstractPaymentMethod's icon
     * URLs) pointed at the exact same host without duplicating the placeholder.
     */
    public function getBaseUrl(): ?string
    {
        return WalleeSdkService::GATEWAY_BASE_PATH;
    }

    /**
     * This plugin only ever redirects to the hosted payment page today (see
     * docs/whitelabel-sdk/plugin-core-migration-plan.md's Capability Inventory — Iframe/
     * Lightbox integration modes are explicitly deferred).
     */
    public function getIntegrationMode(): IntegrationMode
    {
        return IntegrationMode::PAYMENT_PAGE;
    }
}
