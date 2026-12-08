<?php
/**
 * Main IVR entry flow: welcome + main menu.
 *
 * Steps:
 *   start  - say welcome and the menu
 *   menu   - gather one digit and route
 *   end    - goodbye
 */
declare(strict_types=1);

namespace App\Flow;

use App\Config;
use App\Ivr;
use App\Input;
use App\Xml;

final class MainFlow extends Base
{
    public static function handle(array &$state, Input $input): string
    {
        $step = (string)($state['step'] ?? 'start');
        return match ($step) {
            'menu' => self::menu($state, $input),
            'end' => Ivr::endCall($state),
            default => self::start($state),
        };
    }

    private static function start(array &$state): string
    {
        $state['flow'] = 'main';
        $state['step'] = 'menu';
        $out = Ivr::say(Config::script('welcome', ['company' => Ivr::company()]));
        $out .= "\n" . self::menuGatherFor($state);
        return $out;
    }

    private static function menu(array &$state, Input $input): string
    {
        $state['flow'] = 'main';

        // No input yet (or a return visit): speak the menu.
        if ($input->isNone()) {
            $state['step'] = 'menu';
            return self::menuGatherFor($state);
        }

        $digit = substr($input->value, -1);

        switch ($digit) {
            case '1':
                // Existing customer flow - always available with verification.
                Ivr::clearRetry($state, 'menu');
                return Ivr::jump($state, 'customer', 'v_start');

            case '2':
                if (($gate = self::featureGate($state, 'signup', 'main', 'menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'menu');
                return Ivr::jump($state, 'signup', 's_start');

            case '3':
                if (($gate = self::featureGate($state, 'quotes', 'main', 'menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'menu');
                return Ivr::jump($state, 'quote', 'q_start');

            case '4':
                if (($gate = self::featureGate($state, 'promos', 'main', 'menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'menu');
                $state['data']['promo_return'] = ['flow' => 'main', 'step' => 'menu'];
                return Ivr::jump($state, 'promo', 'p_start');

            case '5':
                if (($gate = self::featureGate($state, 'terms', 'main', 'menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'menu');
                $state['data']['terms_return'] = ['flow' => 'main', 'step' => 'menu'];
                return Ivr::jump($state, 'terms', 't_start');

            case '9':
                $office = trim((string)Config::get('ivr.office_transfer', ''));
                if ($office === '') {
                    return self::invalid($state);
                }
                Ivr::clearRetry($state, 'menu');
                return Ivr::say(Config::script('transfer_office')) . "\n" . Xml::forward($office);

            case '0':
                Ivr::clearRetry($state, 'menu');
                $state['step'] = 'menu';
                return self::menuGatherFor($state);

            default:
                return self::invalid($state);
        }
    }

    private static function invalid(array &$state): string
    {
        if (Ivr::canRetry($state, 'menu')) {
            $state['step'] = 'menu';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::menuGatherFor($state);
        }
        return Ivr::giveUp($state);
    }

    /** Assemble the menu from enabled features and speak it. */
    private static function menuGatherFor(array $state): string
    {
        $parts = [];
        $parts[] = Config::script('opt_account');
        if (Config::feature('signup')) {
            $parts[] = Config::script('opt_signup');
        }
        if (Config::feature('quotes')) {
            $parts[] = Config::script('opt_quotes');
        }
        if (Config::feature('promos')) {
            $parts[] = Config::script('opt_promos');
        }
        if (Config::feature('terms')) {
            $parts[] = Config::script('opt_terms');
        }
        if (trim((string)Config::get('ivr.office_transfer', '')) !== '') {
            $parts[] = Config::script('opt_office');
        }
        $parts[] = Config::script('opt_repeat');

        return Ivr::menuGather($state, 'main', 'menu', implode(' ', $parts));
    }
}
