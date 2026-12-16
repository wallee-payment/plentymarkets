<?php
namespace Wallee\Services;

use Plenty\Modules\Plugin\Libs\Contracts\LibraryCallContract;
use Plenty\Plugin\ConfigRepository;

/**
 * Runs the scripts in resources/lib, which use PluginCore.
 *
 * plentymarkets makes external libraries available to those scripts only, so the plugin's own
 * classes reach PluginCore through call().
 */
class PluginCoreService
{

    const GATEWAY_BASE_PATH = 'https://app-wallee.com';

    /**
     *
     * @var LibraryCallContract
     */
    private $libCall;

    /**
     *
     * @var ConfigRepository
     */
    private $config;

    /**
     *
     * @param LibraryCallContract $libCall
     * @param ConfigRepository $config
     */
    public function __construct(LibraryCallContract $libCall, ConfigRepository $config)
    {
        $this->libCall = $libCall;
        $this->config = $config;
    }

    /**
     * Runs a lib script with the API credentials and, unless given, the configured space.
     *
     * @param string $method The name of the script, without .php
     * @param array $parameters
     * @return mixed
     */
    public function call(string $method, array $parameters)
    {
        $parameters['gatewayBasePath'] = self::GATEWAY_BASE_PATH;
        $parameters['apiUserId'] = $this->config->get('wallee.api_user_id');
        $parameters['apiUserKey'] = $this->config->get('wallee.api_user_key');
        if (!isset($parameters['spaceId']) || $parameters['spaceId'] == 0) {
            $parameters['spaceId'] = $this->config->get('wallee.space_id');
        }
        return $this->libCall->call('wallee::' . $method, $parameters);
    }

    public function validateWebhook(int $spaceId, string $signature, string $payload)
    {
        return $this->call('validateWebhook', [
            'spaceId' => $spaceId,
            'signature' => $signature,
            'payload' => $payload
        ]);
    }
}
