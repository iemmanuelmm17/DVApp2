<?php
/**
 * Price quote flow: asks for a delivery ZIP, reads the zone's plans,
 * prices and first start week, and offers signup or a promo check.
 *
 * Steps:
 *   q_start  - ask for the ZIP (speech)
 *   q_zip    - look up the zone, read plans and prices
 *   q_menu   - where to go next
 */
declare(strict_types=1);

namespace App\Flow;

use App\Config;
use App\Format;
use App\Ivr;
use App\Input;

final class QuoteFlow extends Base
{
    public static function handle(array &$state, Input $input): string
    {
        $step = (string)($state['step'] ?? 'q_start');
        return match ($step) {
            'q_zip' => self::zip($state, $input),
            'q_menu' => self::menu($state, $input),
            'say_confirm' => self::sayConfirmHandle($state, $input),
            default => self::start($state),
        };
    }

    private static function start(array &$state): string
    {
        $state['flow'] = 'quote';
        $state['step'] = 'q_zip';
        return self::zipGather($state, 'quote', 'q_zip');
    }

    private static function zip(array &$state, Input $input): string
    {
        $state['flow'] = 'quote';

        $zip = $input->isNone() ? null : Format::extractZip($input->value);
        if ($zip === null) {
            // Press 0 leaves the "we don't deliver" loop.
            if (Format::digits($input->value) === '0' && !empty($state['data']['zip_no_service'])) {
                unset($state['data']['zip_no_service']);
                Ivr::clearRetry($state, 'q_zip');
        unset($state['data']['zip_keypad']);
                return Ivr::say('No problem.') . "\n" . Ivr::goto($state, 'main', 'menu');
            }
            if (Ivr::canRetry($state, 'q_zip')) {
                $state['step'] = 'q_zip';
                return self::zipRetryGather($state, 'quote', 'q_zip', self::retryPrefix($state),
                    trim($input->value) === '', !empty($state['data']['zip_no_service']) ? 'the main menu' : '');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'q_zip');
        unset($state['data']['zip_keypad']);
        $confirm = self::sayConfirm($state, 'quote', 'q_zip', $input->value, Format::spell($zip));
        if ($confirm !== null) {
            return $confirm;
        }

        $client = Ivr::client($state);
        $zone = $client->getZone($zip);
        if (isset($zone['error']['code']) && $zone['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'quote', 'q_zip');
        }
        if (!$zone['ok'] || !is_array($zone['data'])) {
            $state['step'] = 'q_zip';
            if (($zone['error']['code'] ?? '') === 'zip_not_served') {
                $state['data']['zip_no_service'] = true;
                return self::zipNoServiceGather($state, 'quote', 'q_zip', 'the main menu');
            }
            $msg = Ivr::errorSpeech($zone['error'] ?? []);
            return Ivr::say($msg) . "\n" . self::zipGather($state, 'quote', 'q_zip');
        }
        unset($state['data']['zip_no_service']);

        $data = $zone['data'];
        $state['data']['quote_zone'] = $data;

        $out = Ivr::say(self::zipConfirmLine($zip));
        $state['step'] = 'q_menu';
        $out .= "\n" . self::readZone($state);
        return $out;
    }

    /** Speak the plans/prices of the stored zone and gather the next choice. */
    private static function readZone(array $state): string
    {
        $data = $state['data']['quote_zone'] ?? [];
        $out = Ivr::say('In the ' . (string)($data['zone']['name'] ?? 'your') . ' delivery area:');
        foreach (self::planChoices($data['plans'] ?? []) as $line) {
            $out .= "\n" . Ivr::say($line);
        }
        $firstWeek = (string)($data['first_start_week'] ?? '');
        if ($firstWeek !== '') {
            $out .= "\n" . Ivr::say('The first available start week is ' . Format::dateSpeech($firstWeek) . '.');
        }

        $options = [];
        if (Config::feature('signup')) {
            $options[] = 'To sign up now, press 1.';
        }
        if (Config::feature('promos')) {
            $options[] = 'To check a promotion code, press 2.';
        }
        $options[] = 'Press 0 to hear the plans and prices again.';
        $options[] = 'To return to the main menu, press 9.';
        $out .= "\n" . Ivr::menuGather($state, 'quote', 'q_menu', implode(' ', $options));
        return $out;
    }

    private static function menu(array &$state, Input $input): string
    {
        $state['flow'] = 'quote';

        if ($input->isNone()) {
            $state['step'] = 'q_menu';
            return Ivr::menuGather($state, 'quote', 'q_menu', 'Press 0 to hear the plans and prices again. To return to the main menu, press 9.');
        }

        $digit = substr($input->value, -1);
        switch ($digit) {
            case '1':
                if (Config::feature('signup')) {
                    Ivr::clearRetry($state, 'q_menu');
                    // Carry the quoted ZIP into the signup flow.
                    $state['data']['prefill_zip'] = self::quotedZip($state);
                    return Ivr::jump($state, 'signup', 's_start');
                }
                return self::invalid($state);
            case '2':
                if (Config::feature('promos')) {
                    Ivr::clearRetry($state, 'q_menu');
                    // Remember where the promo check came from so "skip"
                    // returns here instead of the main menu.
                    $state['data']['promo_return'] = ['flow' => 'quote', 'step' => 'q_menu'];
                    return Ivr::jump($state, 'promo', 'p_start');
                }
                return self::invalid($state);
            case '0':
                Ivr::clearRetry($state, 'q_menu');
                $state['step'] = 'q_menu';
                return self::readZone($state);
            case '9':
                Ivr::clearRetry($state, 'q_menu');
                return Ivr::jump($state, 'main', 'menu');
            default:
                return self::invalid($state);
        }
    }

    private static function quotedZip(array $state): string
    {
        $zone = $state['data']['quote_zone'] ?? [];
        return (string)($zone['zip'] ?? '');
    }

    private static function invalid(array &$state): string
    {
        if (Ivr::canRetry($state, 'q_menu')) {
            $state['step'] = 'q_menu';
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'quote', 'q_menu', 'To return to the main menu, press 9.');
        }
        return Ivr::giveUp($state);
    }
}
