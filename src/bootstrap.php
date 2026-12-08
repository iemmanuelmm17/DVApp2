<?php
/**
 * Dee Voch Phone IVR - bootstrap.
 * Registers the autoloader and boots configuration.
 */
declare(strict_types=1);

define('DVAPP_BASE', dirname(__DIR__));
define('DVAPP_VAR', DVAPP_BASE . '/var');
define('DVAPP_CONFIG_FILE', DVAPP_BASE . '/config/settings.json');

// Warnings must never corrupt the XML spoken to the phone switch: log
// them instead of printing them.
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $str, string $file = '', int $line = 0): bool {
    if (!(error_reporting() & $no)) {
        return true;
    }
    \App\Log::warn(sprintf('php %s in %s:%d', $str, basename((string)$file), $line));
    return true;
});

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $relative = substr($class, 4); // strip "App\"
    $path = DVAPP_BASE . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

App\Config::boot();
