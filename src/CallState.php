<?php
/**
 * Per-call state, stored server side as JSON files under var/state/.
 * Each Web Responder callback carries "sid" in the action URL; the call ID
 * is kept as a fallback index. Files expire after 2 hours.
 */
declare(strict_types=1);

namespace App;

final class CallState
{
    private const TTL_SECONDS = 7200;

    /** Start fresh state for an entry point. */
    public static function start(string $entry, array $request): array
    {
        self::cleanup();
        $sid = bin2hex(random_bytes(12));
        $state = [
            'sid' => $sid,
            'entry' => $entry,
            'flow' => $entry === 'signup' ? 'signup' : ($entry === 'customer' ? 'customer' : 'main'),
            'step' => 'start',
            'retries' => [],
            'created' => time(),
            'last' => time(),
            'call' => [
                'ani' => self::req($request, 'NmsAni'),
                'dnis' => self::req($request, 'NmsDnis'),
                'orig_call_id' => self::req($request, 'OrigCallID'),
                'term_call_id' => self::req($request, 'TermCallID'),
                'account_user' => self::req($request, 'AccountUser'),
                'account_domain' => self::req($request, 'AccountDomain'),
            ],
            'verify' => [],
            'dv_session' => null,
            'customers' => [],
            'customer_id' => null,
            'customer_name' => null,
            'data' => [],
            'api' => null,
        ];
        self::save($state);
        self::indexCallIds($state);
        return $state;
    }

    /** Resume from the sid query parameter (or call-id fallback). */
    public static function resume(array $request): ?array
    {
        $sid = self::req($request, 'sid');
        if ($sid !== null && preg_match('/^[a-f0-9]{24}$/', $sid)) {
            $state = self::read($sid);
            if ($state !== null) {
                $state['last'] = time();
                return $state;
            }
        }
        // Fallback: OrigCallID index written at start().
        foreach (['OrigCallID', 'TermCallID'] as $key) {
            $callId = self::req($request, $key);
            if ($callId === null) {
                continue;
            }
            $indexFile = self::dir() . '/call-' . md5($callId) . '.json';
            if (is_file($indexFile)) {
                $sid = (string)@file_get_contents($indexFile);
                $state = self::read($sid);
                if ($state !== null) {
                    $state['last'] = time();
                    return $state;
                }
            }
        }
        return null;
    }

    public static function save(array $state): void
    {
        $state['last'] = time();
        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }
        @file_put_contents($dir . '/' . $state['sid'] . '.json', $json, LOCK_EX);
    }

    public static function forget(array $state): void
    {
        @unlink(self::dir() . '/' . $state['sid'] . '.json');
    }

    private static function read(string $sid): ?array
    {
        $file = self::dir() . '/' . $sid . '.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        $state = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($state)) {
            return null;
        }
        if (time() - (int)($state['last'] ?? 0) > self::TTL_SECONDS) {
            @unlink($file);
            return null;
        }
        return $state;
    }

    private static function indexCallIds(array $state): void
    {
        foreach (['orig_call_id', 'term_call_id'] as $key) {
            $callId = (string)($state['call'][$key] ?? '');
            if ($callId === '') {
                continue;
            }
            @file_put_contents(self::dir() . '/call-' . md5($callId) . '.json', $state['sid'], LOCK_EX);
        }
    }

    /** Remove expired state files occasionally. */
    private static function cleanup(): void
    {
        if (random_int(1, 20) !== 1) {
            return;
        }
        $dir = self::dir();
        if (!is_dir($dir)) {
            return;
        }
        $threshold = time() - self::TTL_SECONDS;
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            if (@filemtime($file) < $threshold) {
                @unlink($file);
            }
        }
    }

    private static function dir(): string
    {
        return DVAPP_VAR . '/state';
    }

    private static function req(array $request, string $key): ?string
    {
        $value = $request[$key] ?? $request[strtolower($key)] ?? null;
        return $value === null ? null : trim((string)$value);
    }
}
