<?php
/**
 * Redacts sensitive values (card numbers, security codes, one-time codes,
 * API keys, session tokens) from any string before it is logged or shown.
 *
 * Card numbers and security codes must never end up in logs, transcripts
 * or recordings - see the safety rules in the README.
 */
declare(strict_types=1);

namespace App;

final class Redact
{
    /** Structured field names whose values are always scrubbed. */
    private const SECRET_FIELDS = [
        'number', 'card_number', 'cardnumber', 'security_code', 'securitycode',
        'cvv', 'cvc', 'code', 'api_key', 'apikey', 'session_token',
        'authorization', 'password', 'password_hash', 'secret', 'token',
        'idempotency-key', 'expires',
    ];

    public static function scrub(string $text): string
    {
        // 1. "field": "value" / field=value pairs for secret fields.
        $fields = implode('|', array_map(static fn ($f) => preg_quote($f, '/'), self::SECRET_FIELDS));
        $text = preg_replace(
            '/(["\']?(?:' . $fields . ')["\']?\s*[:=]\s*)(["\']?)([^\s"\',;}]+)\2/i',
            '$1$2[REDACTED]$2',
            $text
        ) ?? $text;

        // 2. Bearer tokens.
        $text = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [REDACTED]', $text) ?? $text;

        // 3. Bare card-like digit runs (13-19 digits, optional spaces/dashes).
        $text = preg_replace('/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/', '[REDACTED-CARD]', $text) ?? $text;

        return $text;
    }

    /**
     * Log-safe description of a collected card number: length only.
     */
    public static function cardMeta(string $digits): string
    {
        return 'card-number-collected(' . strlen($digits) . ' digits)';
    }
}
