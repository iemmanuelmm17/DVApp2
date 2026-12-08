<?php
/**
 * ZIP code lookup via api.zippopotam.us - confirms the city/state spoken
 * to the caller. Controlled by the "zip_lookup" feature (config file /
 * portal dropdown), enabled by default. Never fails the call flow: any
 * problem just skips the confirmation.
 */
declare(strict_types=1);

namespace App;

final class Zippopotam
{
    public static function enabled(): bool
    {
        return Config::feature('zip_lookup');
    }

    /**
     * @return array{ok:bool, city:?string, state:?string, error:?string}
     */
    public static function lookup(string $zip): array
    {
        $fail = static fn (string $error): array => [
            'ok' => false, 'city' => null, 'state' => null, 'error' => $error,
        ];

        if (!self::enabled()) {
            return $fail('disabled');
        }

        $zip = Format::digits($zip);
        if (strlen($zip) !== 5) {
            return $fail('invalid_zip');
        }

        $template = (string)Config::get('zip_lookup.url', 'https://api.zippopotam.us/us/{zip}');
        $url = str_replace('{zip}', $zip, $template);

        try {
            $result = Http::request('GET', $url, ['Accept: application/json'], null, 8);
        } catch (\Throwable $e) {
            return $fail('exception');
        }

        if ($result['status'] !== 200 || !is_array($result['json'])) {
            return $fail('not_found');
        }

        $places = $result['json']['places'][0] ?? null;
        if (!is_array($places)) {
            return $fail('not_found');
        }

        return [
            'ok' => true,
            'city' => isset($places['place name']) ? (string)$places['place name'] : null,
            'state' => isset($places['state']) ? (string)$places['state'] : null,
            'error' => null,
        ];
    }

    /**
     * Spoken confirmation line, or '' when nothing to confirm.
     * The city/state are data read back to the caller, not instructions.
     */
    public static function confirmSpeech(string $zip): string
    {
        $found = self::lookup($zip);
        if (!$found['ok'] || $found['city'] === null) {
            return '';
        }
        return Config::script('zip_confirm_city', [
            'city' => $found['city'],
            'state' => $found['state'] ?? '',
        ]);
    }
}
