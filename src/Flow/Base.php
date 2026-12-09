<?php
/**
 * Shared helpers for all call flows.
 */
declare(strict_types=1);

namespace App\Flow;

use App\Config;
use App\Format;
use App\Ivr;
use App\Input;
use App\Router;
use App\Xml;
use App\Zippopotam;

abstract class Base
{
    /** Handle one step of the flow. */
    abstract public static function handle(array &$state, Input $input): string;

    /**
     * Feature gate: when the portal dropdown is off, say so and go back
     * to the given menu step (which re-prompts). Returns null when the
     * feature is enabled.
     */
    protected static function featureGate(array &$state, string $feature, string $backFlow, string $backStep): ?string
    {
        if (Config::feature($feature)) {
            return null;
        }
        $state['flow'] = $backFlow;
        $state['step'] = $backStep;
        $url = Ivr::actionUrl($state, $backFlow, $backStep);
        return Ivr::sayTo(Config::script('not_available'), $url);
    }

    /** Speak a line, then hand control back to a menu step. */
    protected static function sayThenMenu(string $text, array $state, string $flow, string $step): string
    {
        $url = Ivr::actionUrl($state, $flow, $step);
        return Ivr::sayTo($text, $url);
    }

    /* ---------------------------------------------------------------- */
    /* Speech fragments                                                  */
    /* ---------------------------------------------------------------- */

    /** Brief line for one subscription in a picker: "the 1 Year plan at 12 Maple Avenue, Monsey" */
    protected static function subBrief(array $sub): string
    {
        $plan = is_array($sub['plan'] ?? null) ? (string)($sub['plan']['name'] ?? 'subscription') : (string)($sub['plan'] ?? 'subscription');
        $delivery = is_array($sub['delivery'] ?? null) ? $sub['delivery'] : [];
        $addr = trim((string)($delivery['address_line_1'] ?? ''));
        $city = trim((string)($delivery['city'] ?? ''));
        $at = $addr !== '' ? ' at ' . Format::cleanStreet($addr) . ($city !== '' ? ', ' . $city : '') : '';
        return 'the ' . $plan . ' plan' . $at;
    }

    /** Full spoken summary of a subscription (after verification). */
    protected static function subSummary(array $sub): string
    {
        $plan = is_array($sub['plan'] ?? null) ? (string)($sub['plan']['name'] ?? '') : (string)($sub['plan'] ?? '');
        $status = Format::statusSpeech($sub['status'] ?? null);
        $parts = [];
        $parts[] = 'Subscription number ' . Format::idSpeech($sub['id'] ?? null) . '.';
        $parts[] = 'The ' . $plan . ' plan, ' . $status . '.';
        if (!empty($sub['start'])) {
            $parts[] = 'Started ' . Format::dateSpeech($sub['start']) . '.';
        }
        if (!empty($sub['end'])) {
            $parts[] = $status === 'ended' ? 'Ended ' . Format::dateSpeech($sub['end']) . '.' : 'Ends ' . Format::dateSpeech($sub['end']) . '.';
        }
        $autoRenew = !empty($sub['auto_renew']);
        $parts[] = 'Automatic renewal is ' . ($autoRenew ? 'on' : 'off') . '.';
        if (!empty($sub['delivery']) && is_array($sub['delivery'])) {
            $parts[] = 'Delivered to ' . Format::addressSpeech($sub['delivery']) . '.';
        }
        if (!empty($sub['card']) && is_array($sub['card'])) {
            $parts[] = 'Paying with ' . Format::cardSpeech($sub['card']) . '.';
        }
        return implode(' ', $parts);
    }

    /** Spoken list of saved cards with menu numbers. */
    protected static function cardChoices(array $cards): array
    {
        $out = [];
        foreach ($cards as $i => $card) {
            $label = 'Press ' . ($i + 1) . ' for ' . Format::cardSpeech($card);
            if (!empty($card['expires'])) {
                $label .= ', expiring ' . Format::expirySpeech($card['expires']);
            }
            if (!empty($card['expired'])) {
                $label .= ', which has expired';
            }
            $out[] = $label . '.';
        }
        return $out;
    }

    /** Spoken list of plans from GET /zones. */
    protected static function planChoices(array $plans): array
    {
        $out = [];
        foreach ($plans as $i => $plan) {
            $line = 'Press ' . ($i + 1) . ' for ' . $plan['name'] . ', '
                . (int)($plan['publications'] ?? 0) . ' issues for '
                . Format::moneySpeech($plan['price'] ?? 0);
            if (!empty($plan['auto_renew_required'])) {
                $line .= ' per month, and it renews automatically';
            }
            $out[] = $line . '.';
        }
        return $out;
    }

    /** Prefix gather attrs with the script's input mode ('' = omit; keypad default). */
    protected static function inputAttrs(string $script, array $attrs): array
    {
        $in = Config::gatherInput($script);
        return $in !== '' ? ['input' => $in] + $attrs : $attrs;
    }

    /** Spoken form of a small number. */
    protected static function numWord(int $n): string
    {
        $words = [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven'];
        return $words[$n] ?? (string)$n;
    }

    /** ZIP gather (input mode per script: both / speech / keypad). */
    protected static function zipGather(array $state, string $flow, string $step, string $prompt = '', string $script = 'ask_zip'): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs($script, [
            'numDigits' => '5',
            'timeout' => '15',
            'digitEndTimeout' => '3',
            'language' => (string)Config::get('ivr.language', 'en-US'),
            'smartFormat' => 'yes',
            'numerals' => 'yes',
            'hints' => 'zip code',
        ]), $prompt !== '' ? $prompt : Config::script($script));
    }

    /**
     * ZIP outside the delivery zones: the "we don't deliver" script plus
     * the way out - press 0 to leave (handled by the flow's zip step via
     * the zip_no_service state flag), or enter another zip code.
     */
    protected static function zipNoServiceGather(array $state, string $flow, string $step, string $backLabel): string
    {
        return self::zipGather($state, $flow, $step,
            Config::script('zip_not_served')
            . ' Press 0 to go back to ' . $backLabel . ', or enter another zip code.',
            'zip_not_served');
    }

    /** ZIP by keypad (pure keypad fallback; input attribute omitted). */
    protected static function zipKeypadGather(array $state, string $flow, string $step, string $prompt = ''): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, [
            'numDigits' => '5',
            'timeout' => '15',
            'digitEndTimeout' => '3',
        ], $prompt !== '' ? $prompt : 'Please press the five digit zip code on your keypad.');
    }

    /**
     * ZIP re-ask that collects BOTH ways: an empty answer alternates
     * between the speech gather and the keypad gather (some switches
     * drop DTMF in the speech branch, so a pure-keypad fallback helps).
     */
    protected static function zipRetryGather(array &$state, string $flow, string $step, string $prefix, bool $emptyInput, string $backLabel = ''): string
    {
        if ($emptyInput) {
            $state['data']['zip_keypad'] = empty($state['data']['zip_keypad']);
        }
        $keypad = !empty($state['data']['zip_keypad']);
        if ($backLabel !== '') {
            $prompt = Config::script('zip_not_served')
                . ' Press 0 to go back to ' . $backLabel . ', or enter another zip code.';
            $prefix = '';
        } elseif ($keypad) {
            $prompt = 'Please press the five digit zip code on your keypad.';
        } else {
            $prompt = Config::script('ask_zip');
        }
        $gather = $keypad
            ? self::zipKeypadGather($state, $flow, $step, $prompt)
            : self::zipGather($state, $flow, $step, $prompt);
        return $prefix !== '' ? Ivr::say($prefix) . "\n" . $gather : $gather;
    }

    /** Name gather (input mode per script). */
    protected static function nameGather(array $state, string $flow, string $step, string $prompt = ''): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_name', [
            'timeout' => '10',
            'language' => (string)Config::get('ivr.language', 'en-US'),
            'smartFormat' => 'yes',
            'numerals' => 'no',
        ]), $prompt !== '' ? $prompt : Config::script('ask_name'));
    }

    /** Street address gather (input mode per script). */
    protected static function streetGather(array $state, string $flow, string $step, string $prompt = ''): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_street', [
            'timeout' => '12',
            'language' => (string)Config::get('ivr.language', 'en-US'),
            'smartFormat' => 'yes',
            'numerals' => 'yes',
        ]), $prompt !== '' ? $prompt : Config::script('ask_street'));
    }

    /** Apartment/suite gather (input mode per script). */
    protected static function aptGather(array $state, string $flow, string $step): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_apt', [
            'timeout' => '10',
            'language' => (string)Config::get('ivr.language', 'en-US'),
            'smartFormat' => 'yes',
            'numerals' => 'yes',
        ]), Config::script('ask_apt'));
    }

    /** Promo code gather (input mode per script). */
    protected static function promoGather(array $state, string $flow, string $step): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_promo', [
            'timeout' => '10',
            'language' => (string)Config::get('ivr.language', 'en-US'),
            'smartFormat' => 'no',
            'numerals' => 'no',
        ]), Config::script('ask_promo'));
    }

    /**
     * Card length question: 2 digits, 13-19 (exact counts only). Also
     * the fresh-entry point: any partial card entry state is dropped.
     */
    protected static function cardLengthGather(array &$state, string $flow, string $step): string
    {
        unset($state['data']['card_num_plan'], $state['data']['card_num_idx']);
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_card_length', [
            'numDigits' => '2',
            'timeout' => '15',
            'digitEndTimeout' => '2',
        ]), Config::script('ask_card_length'));
    }

    /**
     * One exact-size part of the card number (the switch completes a
     * gather only when exactly numDigits arrive, so the number is asked
     * in parts of up to four digits).
     */
    protected static function cardPartGather(array $state, string $flow, string $step, int $size, bool $first, bool $last): string
    {
        $part = ($first ? 'first ' : ($last ? 'last ' : 'next ')) . self::numWord($size);
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_card_number', [
            'numDigits' => (string)$size,
            'timeout' => '20',
            'digitEndTimeout' => '2',
        ]), Config::script('ask_card_number', ['part' => $part]));
    }

    protected static function cardExpiryGather(array $state, string $flow, string $step): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_card_expiry', [
            'numDigits' => '4',
            'timeout' => '15',
            'digitEndTimeout' => '3',
        ]), Config::script('ask_card_expiry'));
    }

    /** Billing ZIP gather for card steps (keypad, like the card fields). */
    protected static function cardZipGather(array $state, string $flow, string $step): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_card_zip', [
            'numDigits' => '5',
            'timeout' => '15',
            'digitEndTimeout' => '3',
        ]), Config::script('ask_card_zip'));
    }

    /** Security code size question (press 3 or 4), then the exact-length code. */
    protected static function cardCvvSizeGather(array &$state, string $flow, string $step): string
    {
        unset($state['data']['card_cvv_size']);
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_card_cvv_size', [
            'numDigits' => '1',
            'timeout' => '15',
            'digitEndTimeout' => '2',
        ]), Config::script('ask_card_cvv_size'));
    }

    protected static function cardCvvGather(array $state, string $flow, string $step, int $size): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('ask_card_cvv', [
            'numDigits' => (string)$size,
            'timeout' => '15',
            'digitEndTimeout' => '2',
        ]), Config::script('ask_card_cvv'));
    }

    /* ---------------------------------------------------------------- */
    /* Misc                                                              */
    /* ---------------------------------------------------------------- */

    /** Validate and speak ZIP city confirmation (zippopotam, optional). */
    protected static function zipConfirmLine(string $zip): string
    {
        $line = Zippopotam::confirmSpeech($zip);
        return $line === '' ? '' : $line . ' ';
    }

    /** The response when a phone-number field is expected (10 digits, DTMF). */
    protected static function phoneGather(array $state, string $flow, string $step, string $prompt): string
    {
        return Ivr::gatherPrompt($state, $flow, $step, self::inputAttrs('verify_ask_phone', [
            'numDigits' => '10',
            'timeout' => '20',
            'digitEndTimeout' => '3',
        ]), $prompt);
    }

    /* ---------------------------------------------------------------- */
    /* Speech input confirmation                                         */
    /* ---------------------------------------------------------------- */

    /**
     * Confirm a speech-collected value before it is used. Returns the
     * confirmation gather XML, or null when the caller already confirmed
     * it (press 1) and the handler may proceed with the value.
     */
    protected static function sayConfirm(array &$state, string $flow, string $step, string $rawInput, string $display): ?string
    {
        if (!empty($state['data']['say_ok'])) {
            unset($state['data']['say_ok']);
            return null;
        }
        $state['data']['say_check'] = [
            'flow' => $flow,
            'step' => $step,
            'raw' => $rawInput,
            'display' => $display,
        ];
        return Ivr::menuGather($state, $flow, 'say_confirm',
            'That\'s ' . $display . ', is that correct? Press 1 for yes, press 2 for no.');
    }

    /** Shared say_confirm step: 1 = use the value, 2 = ask the question again. */
    protected static function sayConfirmHandle(array &$state, Input $input): string
    {
        $check = $state['data']['say_check'] ?? null;
        if (!is_array($check)) {
            return Ivr::giveUp($state);
        }
        $flow = (string)$check['flow'];
        $step = (string)$check['step'];
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '1') {
            Ivr::clearRetry($state, 'say_confirm');
            $state['data']['say_ok'] = true;
            $state['flow'] = $flow;
            $state['step'] = $step;
            return Router::dispatch($state, new Input(Input::SPEECH, (string)$check['raw']));
        }
        if ($digit === '2') {
            Ivr::clearRetry($state, 'say_confirm');
            unset($state['data']['say_ok'], $state['data']['prefill_zip']);
            $state['data']['say_reask'] = true;
            $state['flow'] = $flow;
            $state['step'] = $step;
            return Router::dispatch($state, Input::none());
        }
        if (Ivr::canRetry($state, 'say_confirm')) {
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, $flow, 'say_confirm',
                'That\'s ' . (string)$check['display'] . ', is that correct? Press 1 for yes, press 2 for no.');
        }
        return Ivr::giveUp($state);
    }

    /** Prefix when re-asking a speech question: "No problem." after "no". */
    protected static function retryPrefix(array &$state): string
    {
        if (!empty($state['data']['say_reask'])) {
            unset($state['data']['say_reask'], $state['data']['say_ok']);
            return 'No problem.';
        }
        unset($state['data']['say_ok']);
        return Config::script('invalid_input');
    }

    /** Yes/no gather: 1 = yes, 2 = no. */
    protected static function yesNoGather(array $state, string $flow, string $step, string $prompt): string
    {
        return Ivr::menuGather($state, $flow, $step, $prompt);
    }
}
