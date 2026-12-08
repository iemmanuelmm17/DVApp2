<?php
/**
 * Small file logger with redaction. Never logs card numbers, security
 * codes, one-time codes, API keys or session tokens.
 */
declare(strict_types=1);

namespace App;

final class Log
{
    public static function info(string $message): void
    {
        self::write('INFO', $message);
    }

    public static function warn(string $message): void
    {
        self::write('WARN', $message);
    }

    public static function error(string $message): void
    {
        self::write('ERROR', $message);
    }

    private static function write(string $level, string $message): void
    {
        try {
            $dir = DVAPP_VAR . '/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $line = sprintf(
                "[%s] %s %s\n",
                date('Y-m-d H:i:s'),
                $level,
                Redact::scrub($message)
            );
            @file_put_contents($dir . '/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Logging must never break call handling.
        }
    }
}
