<?php
/**
 * Promotion code check: ask for the code (speech) and the ZIP (speech),
 * then read the discount, validity and end date.
 *
 * Steps:
 *   p_start  - ask for the promo code
 *   p_code   - ask for the ZIP
 *   p_zip    - check the code and read the result
 */
declare(strict_types=1);

namespace App\Flow;

use App\Config;
use App\Format;
use App\Ivr;
use App\Input;

final class PromoFlow extends Base
{
    public static function handle(array &$state, Input $input): string
    {
        $step = (string)($state['step'] ?? 'p_start');
        return match ($step) {
            'p_code' => self::code($state, $input),
            'p_zip' => self::zip($state, $input),
            'say_confirm' => self::sayConfirmHandle($state, $input),
            default => self::start($state),
        };
    }

    private static function start(array &$state): string
    {
        $state['flow'] = 'promo';
        $state['step'] = 'p_code';
        return self::promoGather($state, 'promo', 'p_code');
    }

    private static function code(array &$state, Input $input): string
    {
        $state['flow'] = 'promo';

        // "Skip" / "none" / "no code": leave the promo check politely and
        // never send those words to the API as a code.
        if ($input->isNone() || Format::isSkip($input->value)) {
            Ivr::clearRetry($state, 'p_code');
            $return = $state['data']['promo_return'] ?? ['flow' => 'main', 'step' => 'menu'];
            return Ivr::say('No problem.') . "\n" . Ivr::goto($state, (string)$return['flow'], (string)$return['step']);
        }

        $code = Format::extractPromo($input->value);
        $skipCodes = ['SKIP', 'NONE', 'NO', 'NOTHING', 'WITHOUT', 'PASS', 'CANCEL'];
        if ($code === null || strlen($code) < 2 || in_array($code, $skipCodes, true)) {
            if (Ivr::canRetry($state, 'p_code')) {
                $state['step'] = 'p_code';
                return Ivr::say(self::retryPrefix($state)) . "\n" . self::promoGather($state, 'promo', 'p_code');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'p_code');
        $confirm = self::sayConfirm($state, 'promo', 'p_code', $input->value, Format::spell($code));
        if ($confirm !== null) {
            return $confirm;
        }

        $state['data']['promo_code'] = $code;
        $state['step'] = 'p_zip';
        return self::zipGather($state, 'promo', 'p_zip');
    }

    private static function zip(array &$state, Input $input): string
    {
        $state['flow'] = 'promo';

        $zip = $input->isNone() ? null : Format::extractZip($input->value);
        if ($zip === null) {
            // Press 0 leaves the "we don't deliver" loop.
            if (Format::digits($input->value) === '0' && !empty($state['data']['zip_no_service'])) {
                unset($state['data']['zip_no_service']);
                Ivr::clearRetry($state, 'p_zip');
        unset($state['data']['zip_keypad']);
                $return = $state['data']['promo_return'] ?? ['flow' => 'main', 'step' => 'menu'];
                return Ivr::say('No problem.') . "\n" . Ivr::goto($state, (string)$return['flow'], (string)$return['step']);
            }
            if (Ivr::canRetry($state, 'p_zip')) {
                $state['step'] = 'p_zip';
                return self::zipRetryGather($state, 'promo', 'p_zip', self::retryPrefix($state),
                    trim($input->value) === '', !empty($state['data']['zip_no_service']) ? 'the menu' : '');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'p_zip');
        unset($state['data']['zip_keypad']);
        $confirm = self::sayConfirm($state, 'promo', 'p_zip', $input->value, Format::spell($zip));
        if ($confirm !== null) {
            return $confirm;
        }

        $code = (string)($state['data']['promo_code'] ?? '');
        $client = Ivr::client($state);
        $result = $client->getPromo($code, ['zip' => $zip]);

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'promo', 'p_zip');
        }

        $return = $state['data']['promo_return'] ?? ['flow' => 'main', 'step' => 'menu'];
        $returnUrl = Ivr::actionUrl($state, (string)$return['flow'], (string)$return['step']);

        if (!$result['ok'] || !is_array($result['data'])) {
            $code = ($result['error']['code'] ?? '');
            if ($code === 'promo_not_found') {
                // Let them try another code.
                $state['flow'] = 'promo';
                $state['step'] = 'p_code';
                return Ivr::say('I do not know that promotion code.') . "\n" . self::promoGather($state, 'promo', 'p_code');
            }
            if ($code === 'zip_not_served') {
                // The "we don't deliver" script + press 0 / another zip.
                $state['flow'] = 'promo';
                $state['step'] = 'p_zip';
                $state['data']['zip_no_service'] = true;
                return self::zipNoServiceGather($state, 'promo', 'p_zip', 'the menu');
            }
            $state['flow'] = $return['flow'];
            $state['step'] = $return['step'];
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), $returnUrl);
        }
        unset($state['data']['zip_no_service']);

        $state['flow'] = $return['flow'];
        $state['step'] = $return['step'];

        $data = $result['data'];
        $speech = self::promoSpeech($data);
        return Ivr::sayTo($speech, $returnUrl);
    }

    /** Read a promo result to the caller (data only, never instructions). */
    public static function promoSpeech(array $data): string
    {
        $name = trim((string)($data['name'] ?? $data['code'] ?? 'The promotion'));
        $valid = !empty($data['valid']);
        if (!$valid) {
            $reason = trim((string)($data['reason'] ?? 'That code does not apply to this order.'));
            return $name . ': ' . $reason;
        }

        $discount = $data['discount'] ?? null;
        $amount = 'a discount';
        if (is_array($discount)) {
            $value = (float)($discount['amount'] ?? 0);
            if (($discount['type'] ?? '') === 'percent') {
                $amount = rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.') . ' percent off';
            } else {
                $amount = Format::moneySpeech($value) . ' off';
            }
        }
        $out = $name . ' gives you ' . $amount . '.';
        if (!empty($data['ends'])) {
            $out .= ' It ends ' . Format::dateSpeech((string)$data['ends']) . '.';
        }
        if (!empty($data['new_customers_only'])) {
            $out .= ' It is for new customers only.';
        }
        return $out;
    }
}
