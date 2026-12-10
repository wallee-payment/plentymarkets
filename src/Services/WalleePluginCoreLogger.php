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
     * Routes every level through Plenty's error() method, deliberately.
     *
     * Plenty's log viewer only guarantees a log entry renders when it's logged at
     * error level — info/debug/etc. silently fail to display if no translation is
     * registered for the message code, confirmed by direct observation on a real
     * deployment. plugin-core logs several operationally important branches (e.g.
     * WebhookProcessor's "ignoring webhook" / "already processed" paths) only at
     * debug/info, which would otherwise be invisible here. The original level is kept
     * in $info['level'] so it's not lost, just no longer gatekeeping visibility.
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
        $info['level'] = (string) $level;

        $this->getLogger('Wallee\\PluginCore')->error($code, $info);
    }
}
