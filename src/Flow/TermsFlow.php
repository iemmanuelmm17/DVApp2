<?php
/**
 * Reads the terms and conditions aloud (GET /terms), then returns to
 * whatever menu asked for it.
 *
 * Steps:
 *   t_start - fetch terms and speak them in chunks
 */
declare(strict_types=1);

namespace App\Flow;

use App\Config;
use App\Ivr;
use App\Input;

final class TermsFlow extends Base
{
    private const CHUNK_CHARS = 700;

    public static function handle(array &$state, Input $input): string
    {
        $state['flow'] = 'terms';
        $state['step'] = 't_start';

        $client = Ivr::client($state);
        $result = $client->getTerms();

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'terms', 't_start');
        }

        $return = $state['data']['terms_return'] ?? ['flow' => 'main', 'step' => 'menu'];
        $returnUrl = Ivr::actionUrl($state, (string)$return['flow'], (string)$return['step']);

        if (!$result['ok'] || !is_array($result['data'])) {
            $state['flow'] = $return['flow'];
            $state['step'] = $return['step'];
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), $returnUrl);
        }

        $text = trim((string)($result['data']['text'] ?? ''));
        if ($text === '') {
            $text = 'Subscriptions cannot be canceled or refunded.';
        }

        $chunks = self::chunk($text);
        $out = Ivr::say(Config::script('terms_intro'));
        foreach ($chunks as $i => $chunk) {
            $isLast = $i === count($chunks) - 1;
            $out .= "\n" . Ivr::say($chunk, $isLast ? ['action' => $returnUrl] : []);
        }

        $state['flow'] = $return['flow'];
        $state['step'] = $return['step'];
        return $out;
    }

    /** Split long text at sentence boundaries for TTS. */
    private static function chunk(string $text): array
    {
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $sentences = preg_split('/(?<=[.!?])\s+/', $text) ?: [$text];
        $chunks = [];
        $current = '';
        foreach ($sentences as $sentence) {
            if ($current !== '' && strlen($current) + strlen($sentence) + 1 > self::CHUNK_CHARS) {
                $chunks[] = $current;
                $current = '';
            }
            $current = $current === '' ? $sentence : $current . ' ' . $sentence;
        }
        if ($current !== '') {
            $chunks[] = $current;
        }
        return $chunks;
    }
}
