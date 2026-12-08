<?php
/**
 * Ephemeral card vault.
 *
 * Card fields are collected over several Gather steps, so they must be
 * carried in the call state between those steps. Safety rules say card
 * numbers must never be saved outside the API calls, so the fields are
 * sealed with AES-256-GCM before they touch the state file, opened only
 * to build the API request, and scrubbed from the state immediately
 * afterwards. They are never logged and never spoken.
 */
declare(strict_types=1);

namespace App;

final class CardVault
{
    private const CIPHER = 'aes-256-gcm';

    /** Seal card fields into an opaque string for the state file. */
    public static function seal(array $fields): string
    {
        $key = self::key();
        $iv = random_bytes(12);
        $tag = '';
        $plain = json_encode($fields, JSON_UNESCAPED_SLASHES);
        if ($plain === false) {
            return '';
        }
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            return '';
        }
        return base64_encode($iv . $tag . $cipher);
    }

    /** Open a sealed blob back into card fields. */
    public static function open(string $blob): array
    {
        if ($blob === '') {
            return [];
        }
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) < 29) {
            return [];
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            return [];
        }
        $fields = json_decode($plain, true);
        return is_array($fields) ? $fields : [];
    }

    /** Remove every sealed card blob from call state. */
    public static function scrub(array &$state): void
    {
        unset($state['data']['card_blob']);
    }

    /** Per-installation encryption key (auto-generated, stored in config). */
    private static function key(): string
    {
        $key = (string)Config::get('crypto.key', '');
        if (!preg_match('/^[0-9a-f]{64}$/', $key)) {
            $key = bin2hex(random_bytes(32));
            Config::set('crypto.key', $key);
            Config::save();
            Log::info('generated card-vault encryption key');
        }
        return hex2bin($key) ?: random_bytes(32);
    }
}
