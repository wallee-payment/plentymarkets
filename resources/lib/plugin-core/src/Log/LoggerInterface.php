<?php

namespace Wallee\PluginCore\Log;

// If the official PSR-3 interface exists, our interface simply extends it.
if (interface_exists(\Psr\Log\LoggerInterface::class)) {
    interface LoggerInterface extends \Psr\Log\LoggerInterface
    {
    }
} else {
    // If it DOES NOT exist, we define our own fallback interface with the same methods as PSR-3 v3,
    // so one logger class works whether or not psr/log is installed.
    interface LoggerInterface
    {
        /** @param array<string, mixed> $context */
        public function emergency(string|\Stringable $message, array $context = []): void;
        /** @param array<string, mixed> $context */
        public function alert(string|\Stringable $message, array $context = []): void;
        /** @param array<string, mixed> $context */
        public function critical(string|\Stringable $message, array $context = []): void;
        /** @param array<string, mixed> $context */
        public function error(string|\Stringable $message, array $context = []): void;
        /** @param array<string, mixed> $context */
        public function warning(string|\Stringable $message, array $context = []): void;
        /** @param array<string, mixed> $context */
        public function notice(string|\Stringable $message, array $context = []): void;
        /** @param array<string, mixed> $context */
        public function info(string|\Stringable $message, array $context = []): void;
        /** @param array<string, mixed> $context */
        public function debug(string|\Stringable $message, array $context = []): void;
        /**
         * Logs a message with an arbitrary level to match the PSR-3 specification,
         * which expects a mixed level parameter typehint.
         *
         * @param mixed $level
         * @param array<string, mixed> $context
         */
        public function log(mixed $level, string|\Stringable $message, array $context = []): void;
    }
}
