<?php
namespace Wallee\Services;

use Plenty\Plugin\Log\Loggable;
use WhitelabelMachineName\PluginCore\Log\LoggerInterface;

/**
 * Adapts Plenty's Loggable trait (log(code, additionalInfo)) to the PSR-3-shaped
 * LoggerInterface plugin-core requires (log(level, message, context)).
 */
class WalleePluginCoreLogger implements LoggerInterface
{

    use Loggable;

    public function __toString(): string
    {
        return self::class;
    }

    public function emergency($message, array $context = []): void
    {
        $this->log('emergency', $message, $context);
    }

    public function alert($message, array $context = []): void
    {
        $this->log('alert', $message, $context);
    }

    public function critical($message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }

    public function error($message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function warning($message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    public function notice($message, array $context = []): void
    {
        $this->log('notice', $message, $context);
    }

    public function info($message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function debug($message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /**
     *
     * @param mixed $level
     * @param string $message
     * @param array $context
     */
    public function log($level, $message, array $context = []): void
    {
        $code = 'wallee::PluginCore.' . (string) $level;
        $info = $context;
        $info['message'] = (string) $message;

        $logger = $this->getLogger('Wallee\\PluginCore');

        switch ((string) $level) {
            case 'emergency':
            case 'alert':
            case 'critical':
            case 'error':
                $logger->error($code, $info);
                break;
            case 'warning':
                $logger->warning($code, $info);
                break;
            case 'notice':
            case 'info':
                $logger->info($code, $info);
                break;
            default:
                $logger->debug($code, $info);
        }
    }
}
