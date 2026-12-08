<?php
/**
 * Generate a bcrypt hash for the admin portal password.
 *
 * Run:  php tools/make-hash.php "your-new-password"
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$password = $argv[1] ?? '';
if ($password === '') {
    fwrite(STDERR, "Usage: php tools/make-hash.php \"your-new-password\"\n");
    exit(1);
}

echo password_hash($password, PASSWORD_BCRYPT), PHP_EOL;
