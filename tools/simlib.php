<?php
/**
 * Shared helpers for the IVR simulator and the automated tests:
 * pull spoken text and action targets out of a Web Responder XML reply.
 */
declare(strict_types=1);

/** All <Say> texts in order, space-joined. */
function sim_texts(string $xml): string
{
    preg_match_all('#<Say[^>]*>(.*?)</Say>#s', $xml, $m);
    $out = [];
    foreach ($m[1] ?? [] as $inner) {
        $out[] = html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
    return trim(preg_replace('/\s+/', ' ', implode(' ', $out)) ?? '');
}

/** First action URL (flow/step/sid) in the reply - where the call goes next. */
function sim_next(string $xml): ?array
{
    $actions = sim_actions($xml);
    return $actions[0] ?? null;
}

/** Every action URL in the reply. */
function sim_actions(string $xml): array
{
    preg_match_all('#action="([^"]+)"#', $xml, $m);
    $out = [];
    foreach ($m[1] ?? [] as $url) {
        $url = html_entity_decode($url, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $parts = parse_url($url);
        parse_str((string)($parts['query'] ?? ''), $query);
        if (isset($query['flow'], $query['step'], $query['sid'])) {
            $out[] = [
                'flow' => (string)$query['flow'],
                'step' => (string)$query['step'],
                'sid' => (string)$query['sid'],
                'url' => $url,
            ];
        }
    }
    return $out;
}

/** True when the reply ends the call. */
function sim_hangs_up(string $xml): bool
{
    return str_contains($xml, '<Hangup');
}

/** Extract the sid of a fresh call from its welcome XML. */
function sim_sid(string $xml): ?string
{
    $next = sim_next($xml);
    return $next['sid'] ?? null;
}
