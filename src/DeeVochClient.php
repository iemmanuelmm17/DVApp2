<?php
/**
 * Client for the Dee Voch Phone API (api/phone/v1).
 *
 * - Sends the API key as a bearer token and the session token per request.
 * - Fresh Idempotency-Key (UUID) per attempt; the same key is reused only
 *   when retrying the same timed-out attempt.
 * - Handles rate limits with a pause and one retry.
 * - Never logs card numbers, security codes, one-time codes or tokens.
 */
declare(strict_types=1);

namespace App;

final class DeeVochClient
{
    private string $baseUrl;
    private string $apiKey;
    private ?string $sessionToken = null;

    public function __construct(?string $baseUrl = null, ?string $apiKey = null)
    {
        $this->baseUrl = rtrim((string)($baseUrl ?? Config::get('api.base_url', '')), '/');
        $this->apiKey = (string)($apiKey ?? Config::get('api.api_key', ''));
    }

    public function setSessionToken(?string $token): void
    {
        $this->sessionToken = $token;
    }

    public function getSessionToken(): ?string
    {
        return $this->sessionToken;
    }

    /* ---------------------------------------------------------------- */
    /* Caller verification                                               */
    /* ---------------------------------------------------------------- */

    public function callersLookup(string $phone): array
    {
        return $this->call('POST', '/callers/lookup', ['phone' => $phone]);
    }

    public function startVerification(string $type, string $value): array
    {
        return $this->call('POST', '/verifications', ['type' => $type, 'value' => $value]);
    }

    public function checkVerification(string $verificationId, string $code): array
    {
        return $this->call('POST', '/verifications/' . rawurlencode($verificationId) . '/check', ['code' => $code]);
    }

    public function callerIdSession(string $callerId): array
    {
        return $this->call('POST', '/sessions/caller-id', ['caller_id' => $callerId]);
    }

    public function getSession(): array
    {
        return $this->call('GET', '/session');
    }

    public function closeSession(): array
    {
        return $this->call('DELETE', '/session');
    }

    /* ---------------------------------------------------------------- */
    /* Customer account                                                  */
    /* ---------------------------------------------------------------- */

    public function getCustomer(int $customerId): array
    {
        return $this->call('GET', '/customers/' . $customerId);
    }

    public function updateCustomer(int $customerId, array $fields): array
    {
        return $this->call('PATCH', '/customers/' . $customerId, $fields);
    }

    /* ---------------------------------------------------------------- */
    /* Subscriptions                                                     */
    /* ---------------------------------------------------------------- */

    public function getSubscriptions(int $customerId): array
    {
        return $this->call('GET', '/customers/' . $customerId . '/subscriptions');
    }

    public function getSubscription(int $customerId, int $subscriptionId): array
    {
        return $this->call('GET', '/customers/' . $customerId . '/subscriptions/' . $subscriptionId);
    }

    public function updateSubscription(int $customerId, int $subscriptionId, array $fields): array
    {
        return $this->call('PATCH', '/customers/' . $customerId . '/subscriptions/' . $subscriptionId, $fields);
    }

    public function setSubscriptionCard(int $customerId, int $subscriptionId, array $cardPayload): array
    {
        return $this->call('PUT', '/customers/' . $customerId . '/subscriptions/' . $subscriptionId . '/card', $cardPayload);
    }

    public function getRenewalQuote(int $customerId, int $subscriptionId): array
    {
        return $this->call('GET', '/customers/' . $customerId . '/subscriptions/' . $subscriptionId . '/renewal');
    }

    public function renewSubscription(int $customerId, int $subscriptionId, array $body, string $idempotencyKey): array
    {
        return $this->call('POST', '/customers/' . $customerId . '/subscriptions/' . $subscriptionId . '/renew', $body, $idempotencyKey);
    }

    public function orderSubscriptions(int $customerId, array $body, string $idempotencyKey): array
    {
        return $this->call('POST', '/customers/' . $customerId . '/subscriptions', $body, $idempotencyKey);
    }

    /* ---------------------------------------------------------------- */
    /* Saved cards                                                       */
    /* ---------------------------------------------------------------- */

    public function getCards(int $customerId): array
    {
        return $this->call('GET', '/customers/' . $customerId . '/cards');
    }

    public function addCard(int $customerId, array $card, string $idempotencyKey): array
    {
        return $this->call('POST', '/customers/' . $customerId . '/cards', $card, $idempotencyKey);
    }

    public function deleteCard(int $customerId, int $cardId): array
    {
        return $this->call('DELETE', '/customers/' . $customerId . '/cards/' . $cardId);
    }

    /* ---------------------------------------------------------------- */
    /* Public catalog / signup                                           */
    /* ---------------------------------------------------------------- */

    public function getZone(string $zip): array
    {
        return $this->call('GET', '/zones/' . rawurlencode($zip));
    }

    public function getPromo(string $code, array $query = []): array
    {
        $qs = http_build_query(array_filter($query, static fn ($v) => $v !== null && $v !== ''));
        return $this->call('GET', '/promos/' . rawurlencode($code) . ($qs !== '' ? '?' . $qs : ''));
    }

    public function getTerms(): array
    {
        return $this->call('GET', '/terms');
    }

    public function quote(array $body): array
    {
        return $this->call('POST', '/quote', $body);
    }

    public function signup(array $body, string $idempotencyKey): array
    {
        return $this->call('POST', '/signups', $body, $idempotencyKey);
    }

    /* ---------------------------------------------------------------- */
    /* Core request handling                                             */
    /* ---------------------------------------------------------------- */

    /**
     * Fresh idempotency key (UUID v4) for a new attempt.
     */
    public static function newIdempotencyKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Log-safe endpoint path: caller-derived values (query strings, ZIP
     * path segments, promo codes) become placeholders so speech-derived
     * data never reaches the logs. System ids (customer, verification)
     * are kept for troubleshooting.
     */
    private static function safePath(string $path): string
    {
        $path = preg_replace('/\?.*$/', '', $path) ?? $path;
        $path = preg_replace('#/\d{5}(?=/|$)#', '/{zip}', $path) ?? $path;
        $path = preg_replace('#/promos/[^/]+#', '/promos/{code}', $path) ?? $path;
        return $path;
    }

    /**
     * @return array{ok:bool, status:int, data:?array, warnings:array, error:?array, timed_out:bool}
     */
    private function call(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $url = $this->baseUrl . $path;
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
        ];
        if ($this->sessionToken !== null && $this->sessionToken !== '') {
            $headers[] = 'X-Session-Token: ' . $this->sessionToken;
        }

        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        // Redact-safe breadcrumb (no bodies: they may contain card data).
        Log::info(sprintf('api %s %s', $method, self::safePath($path)));

        $attempts = 0;
        $maxAttempts = $idempotencyKey !== null ? 3 : 2;
        $result = null;

        while ($attempts < $maxAttempts) {
            $attempts++;
            $result = Http::request($method, $url, $headers, $payload);

            if ($result['timed_out']) {
                // Safe retry: same idempotency key, same attempt.
                Log::warn(sprintf('api timeout %s %s (attempt %d)', $method, self::safePath($path), $attempts));
                usleep(500_000);
                continue;
            }

            if ($result['status'] === 429) {
                // Rate limit: pause, then retry once.
                Log::warn(sprintf('api rate limited %s %s', $method, self::safePath($path)));
                sleep(5);
                continue;
            }

            if ($result['status'] >= 500 && $attempts < $maxAttempts) {
                usleep(500_000);
                continue;
            }

            break;
        }

        /** @var array{status:int, body:string, json:?array, error:?string, timed_out:bool} $result */
        $status = $result['status'];
        $json = $result['json'];

        $response = [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'data' => null,
            'warnings' => [],
            'error' => null,
            'timed_out' => $result['timed_out'],
        ];

        if (is_array($json)) {
            if (isset($json['data'])) {
                $response['data'] = $json['data'];
            }
            if (isset($json['warnings']) && is_array($json['warnings'])) {
                $response['warnings'] = $json['warnings'];
            }
            if (isset($json['error']) && is_array($json['error'])) {
                $response['error'] = $json['error'];
            }
        }

        if (!$response['ok'] && $response['error'] === null) {
            $response['error'] = [
                'code' => $status === 0 ? ($result['timed_out'] ? 'timeout' : 'network_error') : 'http_' . $status,
                'message' => $status === 0
                    ? 'We could not reach the office.'
                    : 'The office returned an error.',
            ];
        }

        if (!$response['ok']) {
            $code = $response['error']['code'] ?? 'unknown';
            Log::warn(sprintf('api error %s %s -> %s', $method, self::safePath($path), Redact::scrub((string)$code)));
        }

        return $response;
    }
}
