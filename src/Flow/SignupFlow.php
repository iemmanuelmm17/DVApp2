<?php
/**
 * Signup flow: new customer sign-up (POST /signups) and, with
 * data.mode = 'customer', ordering an extra subscription for a verified
 * customer (POST /customers/{id}/subscriptions).
 *
 * Speech input is used only for ZIP, name, street address and promo code;
 * everything else is DTMF. Card data is sealed in an encrypted vault while
 * it is collected and scrubbed as soon as the API call is made. Every
 * charge needs a clear "yes" (press 1) to the exact amount and card, and
 * every attempt gets a fresh Idempotency-Key except pure timeout retries.
 *
 * Steps:
 *   s_start, s_phone, s_zip, s_plan, s_start_week, s_start_pick, s_ar,
 *   s_name, s_street, s_apt, s_promo, s_promo_choice, s_quote,
 *   s_cardpick, s_card_num, s_card_exp, s_card_cvv, s_card_zip,
 *   s_confirm, s_place, s_done
 */
declare(strict_types=1);

namespace App\Flow;

use App\CardVault;
use App\Config;
use App\DeeVochClient;
use App\Format;
use App\Input;
use App\Ivr;

final class SignupFlow extends Base
{
    public static function handle(array &$state, Input $input): string
    {
        $step = (string)($state['step'] ?? 's_start');
        return match ($step) {
            's_phone' => self::phone($state, $input),
            's_zip' => self::zip($state, $input),
            's_plan' => self::plan($state, $input),
            's_start_week' => self::startWeek($state, $input),
            's_start_pick' => self::startPick($state, $input),
            's_ar' => self::autoRenew($state, $input),
            's_name' => self::name($state, $input),
            's_street' => self::street($state, $input),
            's_apt' => self::apt($state, $input),
            's_promo' => self::promo($state, $input),
            's_promo_choice' => self::promoChoice($state, $input),
            's_quote' => self::quote($state),
            's_cardpick' => self::cardPick($state, $input),
            's_card_num' => self::cardNum($state, $input),
            's_card_exp' => self::cardExp($state, $input),
            's_card_cvv' => self::cardCvv($state, $input),
            's_card_zip' => self::cardZip($state, $input),
            's_confirm' => self::confirm($state, $input),
            's_place' => self::place($state),
            's_done' => self::done($state, $input),
            default => self::start($state),
        };
    }

    /* ---------------------------------------------------------------- */
    /* Entry                                                             */
    /* ---------------------------------------------------------------- */

    private static function start(array &$state): string
    {
        $state['flow'] = 'signup';

        // Ordering an extra subscription for a verified customer: the
        // phone and name are already known.
        if (self::mode($state) === 'customer') {
            return self::toZip($state);
        }

        $state['data']['mode'] = 'signup';
        $state['step'] = 's_phone';
        return self::phoneGather($state, 'signup', 's_phone', 'To sign up, I need the phone number for the account. Please enter it as ten digits.');
    }

    private static function mode(array $state): string
    {
        return (string)($state['data']['mode'] ?? 'signup');
    }

    private static function toZip(array &$state): string
    {
        $state['step'] = 's_zip';
        $prefill = (string)($state['data']['prefill_zip'] ?? '');
        if (preg_match('/^\d{5}$/', $prefill)) {
            // Auto-answer the ZIP gather with the prefilled value.
            return self::zip($state, new Input(Input::SPEECH, $prefill));
        }
        return self::zipGather($state, 'signup', 's_zip');
    }

    /* ---------------------------------------------------------------- */
    /* Phone (new customers)                                             */
    /* ---------------------------------------------------------------- */

    private static function phone(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $phone = $input->isNone() ? null : Format::extractPhone($input->value);
        if ($phone === null) {
            if (Ivr::canRetry($state, 's_phone')) {
                $state['step'] = 's_phone';
                return Ivr::say(Config::script('invalid_input')) . "\n"
                    . self::phoneGather($state, 'signup', 's_phone', 'Please enter the ten digit phone number for the account.');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_phone');

        $client = Ivr::client($state);
        $lookup = $client->callersLookup($phone);

        if (isset($lookup['error']['code']) && $lookup['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'signup', 's_phone');
        }

        $isCustomer = !empty($lookup['data']['is_customer']);
        if ($isCustomer) {
            // Never change an existing account from the signup flow -
            // verify the caller instead. Send the code right away
            // (POST /verifications) and gather it in the same response.
            $state['verify']['phone'] = $phone;
            $state['verify']['from_signup'] = true;
            return Ivr::say('That phone number already has an account. I need to verify who is calling first.')
                . "\n" . Ivr::goto($state, 'customer', 'v_send');
        }

        $state['data']['phone'] = $phone;
        return self::toZip($state);
    }

    /* ---------------------------------------------------------------- */
    /* ZIP / plan / start week / auto-renew                              */
    /* ---------------------------------------------------------------- */

    private static function zip(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';

        $value = $input->isNone() ? '' : $input->value;
        if (trim($value) === '' && !empty($state['data']['prefill_zip'])) {
            // Arrived from a quote with the ZIP already chosen - use it.
            $value = (string)$state['data']['prefill_zip'];
        }
        $zip = trim($value) === '' ? null : Format::extractZip($value);
        if ($zip === null) {
            unset($state['data']['prefill_zip']);
            if (Ivr::canRetry($state, 's_zip')) {
                $state['step'] = 's_zip';
                return Ivr::say(Config::script('invalid_input')) . "\n" . self::zipGather($state, 'signup', 's_zip');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_zip');
        unset($state['data']['prefill_zip']);

        $client = Ivr::client($state);
        $zone = $client->getZone($zip);

        if (isset($zone['error']['code']) && $zone['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'signup', 's_zip');
        }
        if (!$zone['ok'] || !is_array($zone['data'])) {
            $state['step'] = 's_zip';
            $msg = ($zone['error']['code'] ?? '') === 'zip_not_served'
                ? Ivr::errorSpeech($zone['error'], 'We do not deliver to that zip code.')
                : Ivr::errorSpeech($zone['error'] ?? []);
            return Ivr::say($msg) . "\n" . self::zipGather($state, 'signup', 's_zip');
        }

        $state['data']['zip'] = $zip;
        $state['data']['zone'] = $zone['data'];

        $out = Ivr::say(self::zipConfirmLine($zip));
        $out .= "\n" . Ivr::say('In the ' . (string)($zone['data']['zone']['name'] ?? 'your') . ' delivery area, the plans are:');
        $state['step'] = 's_plan';
        $out .= "\n" . self::planGather($state);
        return $out;
    }

    /** Speak the plan list and gather a choice (safe to call again). */
    private static function planGather(array $state): string
    {
        $plans = $state['data']['zone']['plans'] ?? [];
        $out = '';
        foreach (self::planChoices($plans) as $line) {
            $out .= ($out === '' ? '' : "\n") . Ivr::say($line);
        }
        $out .= "\n" . Ivr::menuGather($state, 'signup', 's_plan',
            'Press the number of the plan. Press 0 to hear the plans again.');
        return $out;
    }

    private static function plan(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $plans = $state['data']['zone']['plans'] ?? [];
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        $index = (int)$digit - 1;

        if ($digit === '0') {
            Ivr::clearRetry($state, 's_plan');
            $state['step'] = 's_plan';
            return self::planGather($state);
        }
        if ($digit !== '' && isset($plans[$index])) {
            Ivr::clearRetry($state, 's_plan');
            $state['data']['plan'] = $plans[$index];

            $state['step'] = 's_start_week';
            return self::startWeekGather($state);
        }

        if (Ivr::canRetry($state, 's_plan')) {
            $state['step'] = 's_plan';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::planGather($state);
        }
        return Ivr::giveUp($state);
    }

    private static function startWeek(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        $weeks = $state['data']['zone']['start_weeks'] ?? [];

        if ($digit === '1') {
            Ivr::clearRetry($state, 's_start_week');
            $state['data']['start'] = (string)($state['data']['zone']['first_start_week'] ?? '');
            return self::afterStart($state);
        }
        if ($digit === '2' && count($weeks) > 1) {
            Ivr::clearRetry($state, 's_start_week');
            $state['step'] = 's_start_pick';
            return self::startPickPrompt($state);
        }
        if ($digit === '0') {
            // Hear the options again.
            Ivr::clearRetry($state, 's_start_week');
            $state['step'] = 's_start_week';
            return self::startWeekGather($state);
        }

        if (Ivr::canRetry($state, 's_start_week')) {
            $state['step'] = 's_start_week';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::startWeekGather($state);
        }
        return Ivr::giveUp($state);
    }

    private static function startPick(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $weeks = $state['data']['zone']['start_weeks'] ?? [];
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        $index = (int)$digit - 1;

        if ($digit === '0') {
            Ivr::clearRetry($state, 's_start_pick');
            $state['step'] = 's_start_pick';
            return self::startPickPrompt($state);
        }
        if ($digit !== '' && isset($weeks[$index])) {
            Ivr::clearRetry($state, 's_start_pick');
            $state['data']['start'] = (string)($weeks[$index]['date'] ?? '');
            return self::afterStart($state);
        }

        if (Ivr::canRetry($state, 's_start_pick')) {
            $state['step'] = 's_start_pick';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::startPickPrompt($state);
        }
        return Ivr::giveUp($state);
    }

    /** Gather for the two-option start-week question (always re-prompts). */
    private static function startWeekGather(array $state): string
    {
        return Ivr::menuGather($state, 'signup', 's_start_week', self::startWeekPrompt($state));
    }

    private static function startWeekPrompt(array $state): string
    {
        $first = (string)($state['data']['zone']['first_start_week'] ?? '');
        return 'The first available start week is ' . Format::dateSpeech($first)
            . '. Press 1 to start then. Press 2 to hear other start weeks. Press 0 to hear these options again.';
    }

    /** Gather listing the available start weeks (always re-prompts). */
    private static function startPickPrompt(array $state): string
    {
        $weeks = $state['data']['zone']['start_weeks'] ?? [];
        $list = [];
        foreach (array_slice($weeks, 0, 8) as $i => $week) {
            $list[] = 'Press ' . ($i + 1) . ' for ' . Format::dateSpeech((string)($week['date'] ?? '')) . '.';
        }
        $list[] = 'Press 0 to hear the start weeks again.';
        return Ivr::menuGather($state, 'signup', 's_start_pick', implode(' ', $list));
    }

    private static function afterStart(array &$state): string
    {
        $plan = $state['data']['plan'] ?? [];
        if (!empty($plan['auto_renew_required'])) {
            $state['data']['auto_renew'] = true;
            return Ivr::say('The ' . (string)$plan['name'] . ' plan always renews automatically.') . "\n"
                . self::afterAutoRenew($state);
        }
        $state['step'] = 's_ar';
        return Ivr::menuGather($state, 'signup', 's_ar',
            'Would you like automatic renewal? Press 1 to turn it on. Press 2 to keep it off.');
    }

    private static function autoRenew(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if (!in_array($digit, ['1', '2'], true)) {
            if (Ivr::canRetry($state, 's_ar')) {
                $state['step'] = 's_ar';
                return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'signup', 's_ar',
                    'Press 1 to turn automatic renewal on. Press 2 to keep it off.');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_ar');
        $state['data']['auto_renew'] = $digit === '1';
        return self::afterAutoRenew($state);
    }

    private static function afterAutoRenew(array &$state): string
    {
        if (self::mode($state) === 'customer') {
            // Delivery name defaults to the customer's name.
            $state['step'] = 's_street';
            return self::streetGather($state, 'signup', 's_street');
        }
        $state['step'] = 's_name';
        return self::nameGather($state, 'signup', 's_name');
    }

    /* ---------------------------------------------------------------- */
    /* Name / address / promo (speech fields)                            */
    /* ---------------------------------------------------------------- */

    private static function name(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $name = $input->isNone() ? '' : Format::cleanName($input->value);
        if ($name === '') {
            if (Ivr::canRetry($state, 's_name')) {
                $state['step'] = 's_name';
                return Ivr::say(Config::script('invalid_input')) . "\n" . self::nameGather($state, 'signup', 's_name');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_name');
        $state['data']['name'] = $name;

        $state['step'] = 's_street';
        return self::streetGather($state, 'signup', 's_street');
    }

    private static function street(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $street = $input->isNone() ? '' : Format::cleanStreet($input->value);
        if ($street === '' || !preg_match('/\d/', $street)) {
            if (Ivr::canRetry($state, 's_street')) {
                $state['step'] = 's_street';
                return Ivr::say('Please say the street address including the house number.') . "\n"
                    . self::streetGather($state, 'signup', 's_street');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_street');
        $state['data']['street'] = $street;

        $state['step'] = 's_apt';
        return self::aptGather($state, 'signup', 's_apt');
    }

    private static function apt(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $apt = $input->isNone() ? '' : Format::cleanUnit($input->value);
        Ivr::clearRetry($state, 's_apt');
        $state['data']['apt'] = $apt;

        $state['step'] = 's_promo';
        return self::promoGather($state, 'signup', 's_promo');
    }

    private static function promo(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $raw = trim($input->value);
        if ($input->isNone() || Format::isSkip($raw)) {
            Ivr::clearRetry($state, 's_promo');
            $state['data']['promo_code'] = null;
            return Ivr::jump($state, 'signup', 's_quote');
        }

        $code = Format::extractPromo($raw);
        if ($code === null || strlen($code) < 2 || in_array($code, ['SKIP', 'NONE', 'NO', 'NOTHING', 'WITHOUT', 'PASS', 'CANCEL'], true)) {
            if (Ivr::canRetry($state, 's_promo')) {
                $state['step'] = 's_promo';
                return Ivr::say(Config::script('invalid_input')) . "\n" . self::promoGather($state, 'signup', 's_promo');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_promo');

        $client = Ivr::client($state);
        $check = $client->getPromo($code, [
            'zip' => (string)($state['data']['zip'] ?? ''),
            'cycle_id' => (string)($state['data']['plan']['cycle_id'] ?? ''),
            'phone' => (string)($state['data']['phone'] ?? ''),
        ]);

        if (isset($check['error']['code']) && $check['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'signup', 's_promo');
        }

        if (!$check['ok'] || empty($check['data']['valid'])) {
            $message = is_array($check['error'] ?? null)
                ? Ivr::errorSpeech($check['error'], 'That promotion code does not apply.')
                : \App\Flow\PromoFlow::promoSpeech(is_array($check['data'] ?? null) ? $check['data'] : []);
            $state['data']['pending_promo'] = $code;
            $state['step'] = 's_promo_choice';
            return Ivr::say($message) . "\n" . Ivr::menuGather($state, 'signup', 's_promo_choice',
                'Press 1 to continue without the promotion code. Press 2 to say a different one.');
        }

        $state['data']['promo_code'] = $code;
        return Ivr::say('Using promotion code ' . $code . '.') . "\n" . Ivr::jump($state, 'signup', 's_quote');
    }

    private static function promoChoice(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if ($digit === '1') {
            Ivr::clearRetry($state, 's_promo_choice');
            unset($state['data']['pending_promo']);
            $state['data']['promo_code'] = null;
            return Ivr::jump($state, 'signup', 's_quote');
        }
        if ($digit === '2') {
            Ivr::clearRetry($state, 's_promo_choice');
            $state['step'] = 's_promo';
            return self::promoGather($state, 'signup', 's_promo');
        }
        if (Ivr::canRetry($state, 's_promo_choice')) {
            $state['step'] = 's_promo_choice';
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'signup', 's_promo_choice',
                'Press 1 to continue without the promotion code. Press 2 to say a different one.');
        }
        return Ivr::giveUp($state);
    }

    /* ---------------------------------------------------------------- */
    /* Quote                                                             */
    /* ---------------------------------------------------------------- */

    private static function quote(array &$state): string
    {
        $state['flow'] = 'signup';
        $client = Ivr::client($state);
        $result = $client->quote(self::quoteBody($state));

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'signup', 's_quote');
        }
        if (!$result['ok'] || !is_array($result['data'])) {
            $code = $result['error']['code'] ?? '';
            if (in_array($code, ['zip_not_served', 'plan_not_offered', 'start_week_not_offered', 'promo_not_valid'], true)) {
                $state['step'] = 's_zip';
                return Ivr::say(Ivr::errorSpeech($result['error'] ?? [])) . "\n" . self::zipGather($state, 'signup', 's_zip');
            }
            $state['step'] = 's_quote';
            $url = Ivr::actionUrl($state, 'signup', 's_quote');
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), $url);
        }

        $state['data']['quote'] = $result['data'];
        $total = $result['data']['total'] ?? 0;
        $currency = (string)($result['data']['currency'] ?? 'USD');
        $state['data']['currency'] = $currency;

        $out = Ivr::say(Config::script('quote_total', [
            'amount' => Format::moneySpeech($total, $currency),
        ]));

        $cardRequired = !empty($result['data']['card_required']);
        if (!$cardRequired) {
            $state['step'] = 's_confirm';
            $out .= "\n" . self::confirmGather($state, null);
            return $out;
        }

        if (self::mode($state) === 'customer') {
            $state['step'] = 's_cardpick';
            $out .= "\n" . self::savedCardPicker($state);
            return $out;
        }

        $state['step'] = 's_card_num';
        $out .= "\n" . self::cardNumberGather($state, 'signup', 's_card_num');
        return $out;
    }

    private static function quoteBody(array $state): array
    {
        $body = [
            'subscriptions' => [self::subscriptionDraft($state)],
        ];
        if (self::mode($state) === 'customer') {
            $body['customer_id'] = (int)$state['customer_id'];
        } else {
            $body['customer'] = array_filter([
                'phone' => (string)($state['data']['phone'] ?? ''),
                'name' => (string)($state['data']['name'] ?? ''),
            ], static fn ($v) => $v !== '');
        }
        if (!empty($state['data']['promo_code'])) {
            $body['promo_code'] = (string)$state['data']['promo_code'];
        }
        return $body;
    }

    private static function subscriptionDraft(array $state): array
    {
        $zone = $state['data']['zone'] ?? [];
        $delivery = array_filter([
            'address_line_1' => (string)($state['data']['street'] ?? ''),
            'address_line_2' => (string)($state['data']['apt'] ?? ''),
            'name' => (string)($state['data']['name'] ?? ''),
            'city' => (string)($zone['city'] ?? ''),
            'state' => (string)($zone['state'] ?? ''),
        ], static fn ($v) => $v !== '');

        $draft = [
            'zip' => (string)($state['data']['zip'] ?? ''),
            'cycle_id' => (int)($state['data']['plan']['cycle_id'] ?? 0),
            'delivery' => $delivery,
        ];
        if (!empty($state['data']['start'])) {
            $draft['start'] = (string)$state['data']['start'];
        }
        if (isset($state['data']['auto_renew'])) {
            $draft['auto_renew'] = (bool)$state['data']['auto_renew'];
        }
        return $draft;
    }

    /* ---------------------------------------------------------------- */
    /* Card collection                                                   */
    /* ---------------------------------------------------------------- */

    private static function savedCardPicker(array $state): string
    {
        $client = Ivr::client($state);
        $cards = $client->getCards((int)$state['customer_id']);
        $list = [];
        if ($cards['ok'] && is_array($cards['data'] ?? null)) {
            $list = $cards['data'];
        }
        $state['data']['saved_cards'] = $list;

        $lines = self::cardChoices($list);
        $lines[] = 'Press 9 to enter a new card.';
        return Ivr::menuGather($state, 'signup', 's_cardpick', implode(' ', $lines));
    }

    private static function cardPick(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $cards = $state['data']['saved_cards'] ?? [];
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '9') {
            Ivr::clearRetry($state, 's_cardpick');
            $state['step'] = 's_card_num';
            return self::cardNumberGather($state, 'signup', 's_card_num');
        }
        $index = (int)$digit - 1;
        if ($digit !== '' && isset($cards[$index])) {
            Ivr::clearRetry($state, 's_cardpick');
            $card = $cards[$index];
            $state['data']['card'] = ['card_id' => (int)$card['id']];
            $state['data']['card_label'] = Format::cardSpeech($card);
            $state['step'] = 's_confirm';
            return self::confirmGather($state, $card);
        }

        if (Ivr::canRetry($state, 's_cardpick')) {
            $state['step'] = 's_cardpick';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::savedCardPicker($state);
        }
        return Ivr::giveUp($state);
    }

    private static function cardNum(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $number = $input->isNone() ? null : Format::extractCardNumber($input->value);
        if ($number === null) {
            if (Ivr::canRetry($state, 's_card_num')) {
                $state['step'] = 's_card_num';
                return Ivr::say('That card number was not complete. Please enter it again using the keypad.') . "\n"
                    . self::cardNumberGather($state, 'signup', 's_card_num');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_card_num');

        // Sealed immediately - never stored or logged in the clear.
        $state['data']['card_blob'] = CardVault::seal(['number' => $number]);
        $state['step'] = 's_card_exp';
        return self::cardExpiryGather($state, 'signup', 's_card_exp');
    }

    private static function cardExp(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $digits = $input->isNone() ? '' : Format::digits($input->value);
        $mm = (int)substr($digits, 0, 2);
        $yy = (int)substr($digits, 2, 2);
        $nowY = (int)date('y');
        $valid = strlen($digits) === 4 && $mm >= 1 && $mm <= 12 && $yy >= $nowY && ($yy > $nowY || $mm >= (int)date('n'));

        if (!$valid) {
            if (Ivr::canRetry($state, 's_card_exp')) {
                $state['step'] = 's_card_exp';
                return Ivr::say('That expiration date does not look right. Please enter two digit month and two digit year.') . "\n"
                    . self::cardExpiryGather($state, 'signup', 's_card_exp');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_card_exp');

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['expires'] = sprintf('%02d/%02d', $mm, $yy);
        $state['data']['card_blob'] = CardVault::seal($fields);

        $state['step'] = 's_card_cvv';
        return self::cardCvvGather($state, 'signup', 's_card_cvv');
    }

    private static function cardCvv(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $cvv = $input->isNone() ? '' : Format::digits($input->value);
        if (strlen($cvv) < 3 || strlen($cvv) > 4) {
            if (Ivr::canRetry($state, 's_card_cvv')) {
                $state['step'] = 's_card_cvv';
                return Ivr::say('That security code was not complete. Please enter the three or four digits from the card.') . "\n"
                    . self::cardCvvGather($state, 'signup', 's_card_cvv');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_card_cvv');

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['security_code'] = $cvv;
        $state['data']['card_blob'] = CardVault::seal($fields);

        $state['step'] = 's_card_zip';
        return self::zipGather($state, 'signup', 's_card_zip', Config::script('ask_card_zip'));
    }

    private static function cardZip(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $zip = $input->isNone() ? null : Format::extractZip($input->value);
        if ($zip === null) {
            if (Ivr::canRetry($state, 's_card_zip')) {
                $state['step'] = 's_card_zip';
                return Ivr::say(Config::script('invalid_input')) . "\n"
                    . self::zipGather($state, 'signup', 's_card_zip', Config::script('ask_card_zip'));
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 's_card_zip');

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['zip'] = $zip;
        $state['data']['card_blob'] = CardVault::seal($fields);

        // Safe label: type + last four only.
        $state['data']['card_label'] = Format::cardSpeech([
            'type' => self::cardTypeFromNumber((string)($fields['number'] ?? '')),
            'last_four' => substr((string)($fields['number'] ?? ''), -4),
        ]);

        $state['step'] = 's_confirm';
        return self::confirmGather($state, null);
    }

    private static function cardTypeFromNumber(string $number): string
    {
        $d = Format::digits($number);
        if (preg_match('/^3[47]/', $d)) {
            return 'american-express';
        }
        if (preg_match('/^4/', $d)) {
            return 'visa';
        }
        if (preg_match('/^(5[1-5]|2[2-7])/', $d)) {
            return 'mastercard';
        }
        if (preg_match('/^6(011|5)/', $d)) {
            return 'discover';
        }
        return '';
    }

    /* ---------------------------------------------------------------- */
    /* Confirm + place the order                                         */
    /* ---------------------------------------------------------------- */

    private static function confirmGather(array $state, ?array $card): string
    {
        $quote = $state['data']['quote'] ?? [];
        $total = $quote['total'] ?? 0;
        $currency = (string)($state['data']['currency'] ?? 'USD');
        $label = (string)($state['data']['card_label'] ?? '');

        if ($label === '' && is_array($card)) {
            $label = Format::cardSpeech($card);
        }

        if ($label === '') {
            // No card involved (card_required false): confirm the total.
            return Ivr::menuGather($state, 'signup', 's_confirm',
                'To place your order for ' . Format::moneySpeech($total, $currency) . ', press 1. Press 2 to cancel.');
        }
        return Ivr::menuGather($state, 'signup', 's_confirm',
            Ivr::chargeConfirmPrompt($total, $label, $currency));
    }

    private static function confirm(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '2') {
            Ivr::clearRetry($state, 's_confirm');
            CardVault::scrub($state);
            unset($state['data']['pending_idem']);
            $back = self::mode($state) === 'customer' ? ['customer', 'c_menu'] : ['main', 'menu'];
            return Ivr::say('Your order was not placed.') . "\n" . Ivr::jump($state, $back[0], $back[1]);
        }
        if ($digit === '1') {
            Ivr::clearRetry($state, 's_confirm');
            return Ivr::jump($state, 'signup', 's_place');
        }

        if (Ivr::canRetry($state, 's_confirm')) {
            $state['step'] = 's_confirm';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::confirmGather($state, null);
        }
        return Ivr::giveUp($state);
    }

    /**
     * Place the order. Every NEW attempt uses a fresh Idempotency-Key; a
     * timed-out or in-progress attempt keeps its key for safe retries.
     */
    private static function place(array &$state): string
    {
        $state['flow'] = 'signup';
        $mode = self::mode($state);

        if (!empty($state['data']['pending_idem_active'])) {
            $key = (string)$state['data']['pending_idem'];
            $state['data']['pending_attempts'] = (int)($state['data']['pending_attempts'] ?? 1) + 1;
        } else {
            $key = DeeVochClient::newIdempotencyKey();
            $state['data']['pending_idem'] = $key;
            $state['data']['pending_idem_active'] = true;
            $state['data']['pending_attempts'] = 1;
        }

        $client = Ivr::client($state);
        $quote = $state['data']['quote'] ?? [];
        $total = $quote['total'] ?? 0;

        if ($mode === 'customer') {
            $body = [
                'subscriptions' => [self::subscriptionDraft($state)],
                'expected_total' => $total,
            ];
            $card = $state['data']['card'] ?? [];
            if (isset($card['card_id'])) {
                $body['card'] = ['card_id' => (int)$card['card_id']];
            } else {
                $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
                if (isset($fields['number'])) {
                    $body['card'] = [
                        'number' => (string)$fields['number'],
                        'expires' => (string)($fields['expires'] ?? ''),
                        'zip' => (string)($fields['zip'] ?? ''),
                        'security_code' => (string)($fields['security_code'] ?? ''),
                    ];
                }
            }
            if (!empty($state['data']['promo_code'])) {
                $body['promo_code'] = (string)$state['data']['promo_code'];
            }
            $result = $client->orderSubscriptions((int)$state['customer_id'], $body, $key);
        } else {
            $body = [
                'customer' => [
                    'name' => (string)($state['data']['name'] ?? ''),
                    'phone' => (string)($state['data']['phone'] ?? ''),
                ],
                'subscriptions' => [self::subscriptionDraft($state)],
                'expected_total' => $total,
            ];
            $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
            if (isset($fields['number'])) {
                $body['card'] = [
                    'number' => (string)$fields['number'],
                    'expires' => (string)($fields['expires'] ?? ''),
                    'zip' => (string)($fields['zip'] ?? ''),
                    'security_code' => (string)($fields['security_code'] ?? ''),
                ];
            }
            if (!empty($state['data']['promo_code'])) {
                $body['promo_code'] = (string)$state['data']['promo_code'];
            }
            $result = $client->signup($body, $key);
        }

        // The card data has been used - scrub it from the call state now.
        CardVault::scrub($state);

        return self::handlePlaceResult($state, $result, $mode);
    }

    private static function handlePlaceResult(array &$state, array $result, string $mode): string
    {
        $error = $result['error'] ?? [];
        $code = (string)($error['code'] ?? '');

        // Unknown outcome: keep the SAME idempotency key and retry.
        if ($result['timed_out'] || in_array($code, ['timeout', 'network_error', 'request_in_progress', 'server_error'], true)) {
            if ((int)($state['data']['pending_attempts'] ?? 1) <= 2 && in_array($code, ['timeout', 'network_error', 'request_in_progress'], true)) {
                $state['step'] = 's_place';
                $url = Ivr::actionUrl($state, 'signup', 's_place');
                return Ivr::sayTo(Config::script('rate_limited'), $url);
            }
            unset($state['data']['pending_idem'], $state['data']['pending_idem_active']);
            return self::finishToMenu($state, Ivr::say(Config::script('charge_never_completed')), $mode, true);
        }

        // A definitive answer: this attempt is over.
        unset($state['data']['pending_idem'], $state['data']['pending_idem_active']);

        if ($result['ok'] && is_array($result['data'] ?? null)) {
            return self::handlePlaceSuccess($state, $result, $mode);
        }

        switch ($code) {
            case 'card_declined':
                $state['step'] = $mode === 'customer' ? 's_cardpick' : 's_card_num';
                $out = Ivr::say(Config::script('card_declined') . ' ' . Ivr::errorSpeech($error, ''));
                if ($mode === 'customer') {
                    $out .= "\n" . self::savedCardPicker($state);
                } else {
                    $out .= "\n" . self::cardNumberGather($state, 'signup', 's_card_num');
                }
                return $out;

            case 'card_invalid':
                $state['step'] = 's_card_num';
                return Ivr::say(Ivr::errorSpeech($error, 'That card could not be saved.')) . "\n"
                    . self::cardNumberGather($state, 'signup', 's_card_num');

            case 'customer_exists':
                // Never merge accounts from signup - verify first.
                // Send the code right away (POST /verifications) and
                // gather it in the same response.
                $state['verify']['phone'] = (string)($state['data']['phone'] ?? '');
                $state['verify']['from_signup'] = true;
                return Ivr::say('That phone number already has an account. I need to verify who is calling first.')
                    . "\n" . Ivr::goto($state, 'customer', 'v_send');

            case 'price_changed':
                $newQuote = $error['quote'] ?? null;
                if (!is_array($newQuote)) {
                    $client = Ivr::client($state);
                    $re = $client->quote(self::quoteBody($state));
                    $newQuote = is_array($re['data'] ?? null) ? $re['data'] : null;
                }
                if (is_array($newQuote)) {
                    $state['data']['quote'] = $newQuote;
                    $total = $newQuote['total'] ?? 0;
                    $currency = (string)($newQuote['currency'] ?? $state['data']['currency'] ?? 'USD');
                    $state['step'] = 's_confirm';
                    return Ivr::say('The price has changed. Your new total is ' . Format::moneySpeech($total, $currency) . '.') . "\n"
                        . self::confirmGather($state, null);
                }
                return self::finishToMenu($state, Ivr::say(Ivr::errorSpeech($error)), $mode);

            case 'charged_not_saved':
                return self::finishToMenu($state, Ivr::say(Config::script('charge_never_completed')), $mode, true);

            case 'zip_not_served':
            case 'plan_not_offered':
            case 'start_week_not_offered':
            case 'gift_not_offered':
            case 'promo_not_found':
            case 'promo_expired':
            case 'promo_not_started':
            case 'promo_used_up':
            case 'promo_not_valid':
                $state['step'] = 's_zip';
                return Ivr::say(Ivr::errorSpeech($error)) . "\n" . self::zipGather($state, 'signup', 's_zip');

            case 'invalid_input':
                $state['step'] = 's_zip';
                return Ivr::say(Ivr::errorSpeech($error)) . "\n" . self::zipGather($state, 'signup', 's_zip');

            default:
                return self::finishToMenu($state, Ivr::say(Ivr::errorSpeech($error ?? [])), $mode);
        }
    }

    private static function handlePlaceSuccess(array &$state, array $result, string $mode): string
    {
        $data = $result['data'];
        $subs = is_array($data['subscriptions'] ?? null) ? $data['subscriptions'] : [];

        if (isset($data['complete']) && $data['complete'] === false) {
            // Partial multi-subscription order (should not happen for one
            // subscription, but handle it gracefully).
            $failed = $data['failed'] ?? null;
            $msg = 'Part of the order was placed.';
            if (is_array($failed)) {
                $msg .= ' The rest could not be ordered: ' . Ivr::errorSpeech($failed, 'an error occurred') . '.';
            }
            if (!empty($data['session_token'])) {
                $state['dv_session'] = (string)$data['session_token'];
            }
            return self::finishToMenu($state, Ivr::say($msg), $mode);
        }

        $sub = $subs[0] ?? [];
        $subId = Format::idSpeech($sub['id'] ?? null);
        $start = Format::dateSpeech($sub['start'] ?? null);

        if ($mode === 'customer') {
            $out = Ivr::say('Your new subscription number is ' . $subId . '. It starts on ' . $start . '.');
            foreach ($result['warnings'] ?? [] as $warning) {
                $out .= "\n" . Ivr::say((string)$warning);
            }
            return self::finishToMenu($state, $out, $mode);
        }

        // New customer: keep the session so they can manage the account.
        if (!empty($data['session_token'])) {
            $state['dv_session'] = (string)$data['session_token'];
        }
        if (!empty($data['customer']['id'])) {
            $state['customer_id'] = (int)$data['customer']['id'];
            $state['customer_name'] = (string)($data['customer']['name'] ?? '');
            $state['customers'] = [[
                'id' => (int)$data['customer']['id'],
                'name' => (string)($data['customer']['name'] ?? ''),
            ]];
        }

        $out = Ivr::say(Config::script('signup_done', [
            'subid' => $subId,
            'start' => $start,
        ]));
        foreach ($result['warnings'] ?? [] as $warning) {
            $out .= "\n" . Ivr::say((string)$warning);
        }
        $state['step'] = 's_done';
        $out .= "\n" . Ivr::menuGather($state, 'signup', 's_done',
            'Press 1 to manage your new account. Press 2 to end the call.');
        return $out;
    }

    private static function done(array &$state, Input $input): string
    {
        $state['flow'] = 'signup';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if ($digit === '1') {
            return Ivr::jump($state, 'customer', 'c_menu');
        }
        return Ivr::endCall($state);
    }

    private static function finishToMenu(array &$state, string $out, string $mode, bool $transfer = false): string
    {
        $office = trim((string)Config::get('ivr.office_transfer', ''));
        if ($transfer && $office !== '') {
            return $out . "\n" . Ivr::say(Config::script('transfer_office')) . "\n" . \App\Xml::forward($office);
        }
        if ($mode === 'customer') {
            return $out . "\n" . Ivr::goto($state, 'customer', 'c_menu');
        }
        return $out . "\n" . Ivr::goto($state, 'main', 'menu');
    }
}
