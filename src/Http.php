<?php
/**
 * Minimal JSON HTTP client (cURL) with timeout handling and a pluggable
 * transport so tests can run against an in-process fake API.
 */
declare(strict_types=1);

namespace App;

final class Http
{
    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body, int $timeout): array */
    private static $transport = null;

    /** Replace the network transport (tests / mock API). */
    public static function setTransport(?callable $transport): void
    {
        self::$transport = $transport;
    }

    /**
     * @return array{status:int, body:string, json:?array, error:?string, timed_out:bool}
     */
    public static function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        ?int $timeout = null
    ): array {
        $timeout ??= (int)Config::get('api.timeout_seconds', 20);

        if (self::$transport !== null) {
            $result = (self::$transport)($method, $url, $headers, $body, $timeout);
            return self::normalize($result);
        }

        if (!function_exists('curl_init')) {
            return self::normalize([
                'status' => 0,
                'body' => '',
                'error' => 'The PHP cURL extension is required.',
                'timed_out' => false,
            ]);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $responseBody = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        if ($responseBody === false) {
            return self::normalize([
                'status' => 0,
                'body' => '',
                'error' => $error !== '' ? $error : 'network error',
                'timed_out' => in_array($errno, [CURLE_OPERATION_TIMEOUTED, CURLE_COULDNT_CONNECT], true),
            ]);
        }

        return self::normalize([
            'status' => $status,
            'body' => (string)$responseBody,
            'error' => null,
            'timed_out' => false,
        ]);
    }

    private static function normalize(array $result): array
    {
        $body = (string)($result['body'] ?? '');
        $json = json_decode($body, true);
        return [
            'status' => (int)($result['status'] ?? 0),
            'body' => $body,
            'json' => is_array($json) ? $json : null,
            'error' => $result['error'] ?? null,
            'timed_out' => (bool)($result['timed_out'] ?? false),
        ];
    }
}
