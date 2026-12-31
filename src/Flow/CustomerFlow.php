<?php
/**
 * Existing customer flow: caller verification (one-time code by email,
 * or by text first with an email offer/fallback - ivr.verify_channel in
 * portal Settings), then account management - review subscriptions, change a
 * delivery address, auto-renew on/off, change the card on a subscription,
 * renew an ended subscription, manage saved cards, order a new
 * subscription, read the terms.
 *
 * Safety rules enforced here:
 *  - No account details are spoken before the caller is verified. Every
 *    account step (c_*, plus the address say_confirm) is gated in
 *    handle() on a verified session (dv_session + customer_id), so a
 *    direct step callback can never review, renew, add a subscription or
 *    change an address/card unverified. Callers who cannot be verified
 *    are transferred to the office instead of being hung up on.
 *  - Card numbers and security codes are never spoken, saved or logged -
 *    only the type and last four digits.
 *  - Charges happen only after a clear "press 1" to the exact amount and
 *    card, with a fresh Idempotency-Key per attempt.
 *
 * Steps:
 *   v_start, v_phone, v_send, v_sms_menu, v_code, v_pick,
 *   c_menu, c_review, c_pick,
 *   c_addr_zip, c_addr_street, c_addr_apt, c_addr_confirm, c_addr_save,
 *   c_ar_choose, c_ar_save,
 *   c_card_list, c_card_choose, c_card_num, c_card_exp, c_card_cvv,
 *   c_card_zip, c_card_put, c_card_done,
 *   c_ren_quote, c_ren_cardask, c_ren_ar, c_ren_confirm, c_ren_do,
 *   c_cards_menu, c_cards_del, c_cards_del_do,
 *   c_bye
 */
declare(strict_types=1);

namespace App\Flow;

use App\CardVault;
use App\Config;
use App\DeeVochClient;
use App\Format;
use App\Input;
use App\Ivr;

final class CustomerFlow extends Base
{
    use CardEntry;

    public static function handle(array &$state, Input $input): string
    {
        $step = (string)($state['step'] ?? 'v_start');

        // Hard gate: every existing-account action needs a verified
        // session. The step name in a callback URL must never let a
        // caller review, renew, add a subscription or change an
        // address/card unverified - restart verification instead.
        if ($step === 'v_pick' && (empty($state['dv_session']) || empty($state['customers']))) {
            return self::restartVerification($state);
        }
        if ((str_starts_with($step, 'c_') || $step === 'say_confirm') && !self::verifiedAccount($state)) {
            return self::restartVerification($state);
        }

        return match ($step) {
            'v_phone' => self::vPhone($state, $input),
            'v_offer' => self::vOffer($state, $input),
            'v_send' => self::vSend($state),
            'v_sms_menu' => self::vSmsMenu($state, $input),
            'v_code' => self::vCode($state, $input),
            'v_pick' => self::vPick($state, $input),
            'c_menu' => self::cMenu($state, $input),
            'c_review' => self::cReview($state),
            'c_review_menu' => self::cReviewMenu($state, $input),
            'c_pick' => self::cPick($state, $input),
            'c_addr_zip' => self::addrZip($state, $input),
            'say_confirm' => self::sayConfirmHandle($state, $input),
            'c_addr_street' => self::addrStreet($state, $input),
            'c_addr_apt' => self::addrApt($state, $input),
            'c_addr_confirm' => self::addrConfirm($state, $input),
            'c_addr_save' => self::addrSave($state),
            'c_ar_choose' => self::arChoose($state, $input),
            'c_ar_save' => self::arSave($state),
            'c_card_list' => self::cardList($state),
            'c_card_choose' => self::cardChoose($state, $input),
            'c_card_num' => self::cardNum($state, $input),
            'c_card_exp' => self::cardExp($state, $input),
            'c_card_cvv' => self::cardCvv($state, $input),
            'c_card_zip' => self::cardZip($state, $input),
            'c_card_put' => self::cardPut($state),
            'c_card_done' => self::cardDone($state),
            'c_ren_quote' => self::renQuote($state),
            'c_ren_cardask' => self::renCardAsk($state, $input),
            'c_ren_ar' => self::renAutoRenew($state, $input),
            'c_ren_confirm' => self::renConfirm($state, $input),
            'c_ren_do' => self::renDo($state),
            'c_cards_menu' => self::cardsMenu($state, $input),
            'c_cards_del' => self::cardsDelPick($state, $input),
            'c_cards_del_do' => self::cardsDelDo($state),
            'c_bye' => Ivr::endCall($state),
            default => self::vStart($state),
        };
    }

    /* ================================================================ */
    /* Verification                                                      */
    /* ================================================================ */

    /** True only after a successful code check (or trusted caller-ID session). */
    private static function verifiedAccount(array $state): bool
    {
        return !empty($state['dv_session']) && !empty($state['customer_id']);
    }

    /** Drop any stale account pointers and restart verification from the top. */
    private static function restartVerification(array &$state): string
    {
        unset(
            $state['customer_id'],
            $state['customer_name'],
            $state['dv_session'],
            $state['verify']['force_channel'],
            $state['verify']['channel'],
            $state['verify']['verification_id']
        );
        $state['flow'] = 'customer';
        $state['step'] = 'v_start';
        return Ivr::say('I need to verify who is calling first.')
            . "\n" . Ivr::goto($state, 'customer', 'v_start');
    }

    private static function vStart(array &$state): string
    {
        $state['flow'] = 'customer';

        if (!Config::feature('verification')) {
            $state['flow'] = 'main';
            $state['step'] = 'menu';
            return Ivr::sayTo(Config::script('not_available'), Ivr::actionUrl($state, 'main', 'menu'));
        }

        // Fresh verification attempt: forget any channel choice or code
        // from an earlier attempt in this call.
        unset(
            $state['verify']['force_channel'],
            $state['verify']['channel'],
            $state['verify']['verification_id']
        );

        $out = Ivr::say(Config::script('verify_intro'));

        // Optional caller-ID session (only when Dee Voch switches it on).
        $ani = Format::digits((string)($state['call']['ani'] ?? ''));
        if (strlen($ani) === 11 && str_starts_with($ani, '1')) {
            $ani = substr($ani, 1);
        }
        if (strlen($ani) === 10 && Config::get('ivr.caller_id_sessions', false)) {
            $client = Ivr::client($state);
            $lookup = $client->callersLookup($ani);
            if (!empty($lookup['data']['caller_id_sessions_allowed'])) {
                $session = $client->callerIdSession('+' . $ani);
                if ($session['ok'] && is_array($session['data'] ?? null)) {
                    return self::acceptSession($state, $session['data'], $out);
                }
            }
        }

        // Caller ID lookup: same phone on the account?
        if (strlen($ani) === 10) {
            $client = Ivr::client($state);
            $lookup = $client->callersLookup($ani);
            if (isset($lookup['error']['code']) && $lookup['error']['code'] === 'too_many_requests') {
                return Ivr::rateLimitedRetry($state, 'customer', 'v_start');
            }
            if (!empty($lookup['data']['is_customer'])) {
                $state['verify']['phone'] = $ani;
                $state['verify']['has_email'] = !empty($lookup['data']['has_email_on_file']);
                unset($state['verify']['force_channel'], $state['verify']['channel'], $state['verify']['verification_id']);
                $out .= "\n" . Ivr::say(Config::script('verify_lookup_found'));
                return $out . "\n" . Ivr::goto($state, 'customer', 'v_send');
            }
        }

        $state['step'] = 'v_phone';
        return $out . "\n" . self::phoneGather($state, 'customer', 'v_phone', Config::script('verify_ask_phone'));
    }

    private static function vPhone(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $phone = $input->isNone() ? null : Format::extractPhone($input->value);
        if ($phone === null) {
            if (Ivr::canRetry($state, 'v_phone')) {
                $state['step'] = 'v_phone';
                return Ivr::say(Config::script('invalid_input')) . "\n"
                    . self::phoneGather($state, 'customer', 'v_phone', Config::script('verify_ask_phone'));
            }
            // Could not take the phone number for verification: the
            // office can verify the caller by hand.
            return Ivr::transferToOffice($state, Config::script('verify_could_not'));
        }
        Ivr::clearRetry($state, 'v_phone');

        $client = Ivr::client($state);
        $lookup = $client->callersLookup($phone);
        if (isset($lookup['error']['code']) && $lookup['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'v_phone');
        }

        if (empty($lookup['data']['is_customer'])) {
            $out = Ivr::say(Config::script('verify_lookup_none'));
            if (Config::feature('signup')) {
                $state['data']['prefill_phone'] = $phone;
                $state['step'] = 'v_offer';
                $out .= "\n" . Ivr::menuGather($state, 'customer', 'v_offer',
                    'Press 1 to sign up for a new subscription. Press 2 to enter a different phone number. Press 9 to end the call.');
                return $out;
            }
            $state['step'] = 'v_phone';
            return $out . "\n" . self::phoneGather($state, 'customer', 'v_phone', Config::script('verify_ask_phone'));
        }

        $state['verify']['phone'] = $phone;
        $state['verify']['has_email'] = !empty($lookup['data']['has_email_on_file']);
        unset($state['verify']['force_channel'], $state['verify']['channel'], $state['verify']['verification_id']);
        return Ivr::goto($state, 'customer', 'v_send');
    }

    /** The caller has no account: offer signup / another number / exit. */
    private static function vOffer(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '1' && Config::feature('signup')) {
            Ivr::clearRetry($state, 'v_offer');
            $state['data']['mode'] = 'signup';
            $state['data']['phone'] = (string)($state['data']['prefill_phone'] ?? '');
            return Ivr::sayTo('Let me sign you up.', Ivr::actionUrl($state, 'signup', 's_start'));
        }
        if ($digit === '2') {
            Ivr::clearRetry($state, 'v_offer');
            $state['step'] = 'v_phone';
            return self::phoneGather($state, 'customer', 'v_phone', Config::script('verify_ask_phone'));
        }
        if ($digit === '9') {
            return Ivr::endCall($state);
        }
        if (Ivr::canRetry($state, 'v_offer')) {
            $state['step'] = 'v_offer';
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'v_offer',
                'Press 1 to sign up for a new subscription. Press 2 to enter a different phone number. Press 9 to end the call.');
        }
        return Ivr::transferToOffice($state, Config::script('verify_could_not'));
    }

    /**
     * Send a one-time code and gather it.
     *
     * Channel policy (ivr.verify_channel - portal Settings):
     *  - email: email codes only (the live setting until the new texting
     *    service is approved for verification codes). No email on file
     *    means the caller is transferred to the office - text is never
     *    used behind the setting's back.
     *  - sms: text first. The caller is told a code is coming by text and
     *    offered an email code if it does not arrive (v_sms_menu - this
     *    is also the landline path). A text the API cannot send at all
     *    falls back to email automatically.
     * A channel the caller picked in this call (force_channel) and the
     * channel of the previous send (resends after expiry) are kept, so a
     * landline caller stays on email instead of being texted again.
     */
    private static function vSend(array &$state): string
    {
        $state['flow'] = 'customer';
        $state['step'] = 'v_code';

        $phone = (string)($state['verify']['phone'] ?? '');
        if ($phone === '') {
            // Never try to send or check a code without knowing who to
            // verify: go back and ask for the phone number first.
            $state['step'] = 'v_start';
            return Ivr::goto($state, 'customer', 'v_start');
        }
        $client = Ivr::client($state);

        // Know whether an email code is even possible for this account
        // (the signup routes here without a lookup of their own).
        if (!array_key_exists('has_email', $state['verify'] ?? [])) {
            $lookup = $client->callersLookup($phone);
            $state['verify']['has_email'] = !empty($lookup['data']['has_email_on_file']);
        }
        $hasEmail = !empty($state['verify']['has_email']);

        $policy = Config::verifyChannel();
        $forced = (string)($state['verify']['force_channel'] ?? '');
        $previous = (string)($state['verify']['channel'] ?? '');
        if ($policy === Config::VERIFY_EMAIL) {
            $wantSms = false;
        } elseif ($forced !== '') {
            $wantSms = $forced === Config::VERIFY_SMS;
        } elseif ($previous === Config::VERIFY_EMAIL) {
            $wantSms = false;
        } else {
            $wantSms = true;
        }

        $result = null;
        $channel = Config::VERIFY_EMAIL;
        $smsFailed = false;
        if ($wantSms) {
            $result = $client->startVerification('phone', $phone);
            $channel = Config::VERIFY_SMS;

            if (in_array($result['error']['code'] ?? '', ['sms_failed', 'sms_unavailable'], true)) {
                $smsFailed = true;
                if ($hasEmail) {
                    $result = $client->startVerification('email', $phone);
                    $channel = Config::VERIFY_EMAIL;
                }
            }
        } elseif (!$hasEmail) {
            return Ivr::transferToOffice($state, Config::script('verify_no_email'));
        } else {
            $result = $client->startVerification('email', $phone);
        }

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'v_send');
        }

        if (!$result['ok'] || !is_array($result['data'] ?? null)) {
            $errCode = $result['error']['code'] ?? '';
            // The caller cannot be verified this way right now: the
            // office can verify them by hand instead of ending the call.
            if ($errCode === 'too_many_codes') {
                return Ivr::transferToOffice($state,
                    'Too many codes were requested. Please wait 15 minutes and try again.');
            }
            if ($errCode === 'customer_not_found') {
                return Ivr::transferToOffice($state,
                    Ivr::errorSpeech($result['error'] ?? [], Config::script('verify_lookup_none')));
            }
            $msg = Ivr::errorSpeech($result['error'] ?? [], 'I could not send a code.');
            return Ivr::transferToOffice($state, $msg);
        }

        $state['verify']['verification_id'] = (string)$result['data']['verification_id'];
        $state['verify']['channel'] = $channel;
        $state['verify']['sent_to'] = (string)($result['data']['sent_to'] ?? '');
        unset($state['verify']['attempts']);

        if ($channel === Config::VERIFY_SMS) {
            // Tell the caller a code is coming by text, then offer the
            // email route in case it does not arrive (landlines cannot
            // receive texts at all).
            $out = Ivr::say(Config::script('verify_sending_sms'));
            if ($state['verify']['sent_to'] !== '') {
                $out .= "\n" . Ivr::say('The code goes to ' . $state['verify']['sent_to'] . '.');
            }
            $state['step'] = 'v_sms_menu';
            $out .= "\n" . Ivr::menuGather($state, 'customer', 'v_sms_menu', self::smsMenuPrompt($state));
            return $out;
        }

        $out = Ivr::say($smsFailed
            ? Config::script('verify_sending_email_fallback')
            : Config::script('verify_sending_email'));
        if ($state['verify']['sent_to'] !== '') {
            $out .= "\n" . Ivr::say('The code goes to ' . $state['verify']['sent_to'] . '.');
        }
        $out .= "\n" . Ivr::say(Config::script('verify_code_prompt'));
        $out .= "\n" . Ivr::gatherPrompt($state, 'customer', 'v_code', [
            'numDigits' => '6',
            'timeout' => '10',
            'digitEndTimeout' => '3',
        ], 'Enter the six digit code now.');
        return $out;
    }

    /** Prompt for the post-text menu: enter the text code, or switch to email. */
    private static function smsMenuPrompt(array $state): string
    {
        $prompt = Config::script('verify_sms_enter');
        if (!empty($state['verify']['has_email'])) {
            $prompt .= ' ' . Config::script('verify_sms_email_option');
        }
        $prompt .= ' ' . Config::script('verify_sms_office_option');
        return $prompt;
    }

    /** After a text code was sent: 1 = enter it, 2 = email instead, 9 = office. */
    private static function vSmsMenu(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '1') {
            Ivr::clearRetry($state, 'v_sms_menu');
            $state['step'] = 'v_code';
            return Ivr::say(Config::script('verify_code_prompt')) . "\n"
                . Ivr::gatherPrompt($state, 'customer', 'v_code', [
                    'numDigits' => '6',
                    'timeout' => '10',
                    'digitEndTimeout' => '3',
                ], 'Enter the six digit code now.');
        }
        if ($digit === '2' && !empty($state['verify']['has_email'])) {
            // The text did not arrive (or this phone is a landline):
            // send the code by email instead, and stay on email.
            Ivr::clearRetry($state, 'v_sms_menu');
            $state['verify']['force_channel'] = Config::VERIFY_EMAIL;
            $state['step'] = 'v_send';
            return Ivr::goto($state, 'customer', 'v_send');
        }
        if ($digit === '9') {
            return Ivr::transferToOffice($state);
        }
        if (Ivr::canRetry($state, 'v_sms_menu')) {
            $state['step'] = 'v_sms_menu';
            return Ivr::say(Config::script('invalid_input')) . "\n"
                . Ivr::menuGather($state, 'customer', 'v_sms_menu', self::smsMenuPrompt($state));
        }
        return Ivr::transferToOffice($state, Config::script('verify_could_not'));
    }

    private static function vCode(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $code = $input->isNone() ? '' : Format::digits($input->value);

        // Always POST /verifications (send the code) before any check:
        // without a verification_id there is nothing to check.
        $verificationId = (string)($state['verify']['verification_id'] ?? '');
        if ($verificationId === '') {
            $state['step'] = 'v_send';
            return Ivr::goto($state, 'customer', 'v_send');
        }

        if (strlen($code) !== 6) {
            if (Ivr::canRetry($state, 'v_code')) {
                $state['step'] = 'v_code';
                return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::gatherPrompt($state, 'customer', 'v_code', [
                            'numDigits' => '6',
                    'timeout' => '10',
                    'digitEndTimeout' => '3',
                ], Config::script('verify_code_prompt'));
            }
            return Ivr::transferToOffice($state, Config::script('verify_could_not'));
        }
        Ivr::clearRetry($state, 'v_code');

        $client = Ivr::client($state);
        $result = $client->checkVerification($verificationId, $code);

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'v_code');
        }

        $errCode = $result['error']['code'] ?? '';
        if ($errCode === 'wrong_code' && (int)($result['error']['attempts_left'] ?? 0) > 0) {
            $left = (int)$result['error']['attempts_left'];
            $state['step'] = 'v_code';
            $msg = Config::script('verify_code_wrong');
            $msg .= ' ' . $left . ' ' . ($left === 1 ? 'try' : 'tries') . ' left.';
            return Ivr::say($msg) . "\n" . Ivr::gatherPrompt($state, 'customer', 'v_code', [
                    'numDigits' => '6',
                'timeout' => '10',
                'digitEndTimeout' => '3',
            ], Config::script('verify_code_prompt'));
        }
        if (in_array($errCode, ['code_expired', 'wrong_code', 'not_found', 'invalid_input', 'customer_not_found'], true)) {
            // Send a fresh code first (POST /verifications), then gather it.
            // (wrong_code reaches here only with no tries left.)
            $state['step'] = 'v_send';
            return Ivr::say(Config::script('verify_code_expired')) . "\n" . Ivr::goto($state, 'customer', 'v_send');
        }
        if (!$result['ok'] || !is_array($result['data'] ?? null)) {
            // Could not check the code: the office can verify by hand.
            return Ivr::transferToOffice($state,
                Ivr::errorSpeech($result['error'] ?? [], Config::script('verify_could_not')));
        }

        return self::acceptSession($state, $result['data'], Ivr::say(Config::script('verify_done')));
    }

    /** Store the verified session and pick the caller's account. */
    private static function acceptSession(array &$state, array $data, string $intro): string
    {
        $state['dv_session'] = (string)($data['session_token'] ?? '');
        $customers = is_array($data['customers'] ?? null) ? $data['customers'] : [];
        $state['customers'] = $customers;

        if (count($customers) > 1) {
            $state['step'] = 'v_pick';
            $lines = [];
            foreach ($customers as $i => $customer) {
                $lines[] = 'Press ' . ($i + 1) . ' for ' . (string)($customer['name'] ?? 'customer ' . ($i + 1)) . '.';
            }
            return $intro . "\n" . Ivr::menuGather($state, 'customer', 'v_pick',
                Config::script('verify_pick_person', ['people' => implode(' ', $lines)]));
        }

        $first = $customers[0] ?? [];
        $state['customer_id'] = isset($first['id']) ? (int)$first['id'] : null;
        $state['customer_name'] = (string)($first['name'] ?? '');
        return $intro . "\n" . Ivr::goto($state, 'customer', 'c_menu');
    }

    private static function vPick(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $customers = $state['customers'] ?? [];
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        $index = (int)$digit - 1;

        if ($digit === '' || !isset($customers[$index])) {
            if (Ivr::canRetry($state, 'v_pick')) {
                $state['step'] = 'v_pick';
                $lines = [];
                foreach ($customers as $i => $customer) {
                    $lines[] = 'Press ' . ($i + 1) . ' for ' . (string)($customer['name'] ?? 'customer ' . ($i + 1)) . '.';
                }
                return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'v_pick',
                    implode(' ', $lines));
            }
            return Ivr::transferToOffice($state, Config::script('verify_could_not'));
        }
        Ivr::clearRetry($state, 'v_pick');
        $state['customer_id'] = (int)$customers[$index]['id'];
        $state['customer_name'] = (string)($customers[$index]['name'] ?? '');
        return Ivr::goto($state, 'customer', 'c_menu');
    }

    /* ================================================================ */
    /* Account menu                                                      */
    /* ================================================================ */

    private static function cMenu(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';

        if (empty($state['customer_id']) || empty($state['dv_session'])) {
            // Session lost - verify again (never expose data unverified).
            return self::restartVerification($state);
        }

        if ($input->isNone()) {
            $state['step'] = 'c_menu';
            return self::menuGatherFor($state);
        }

        $digit = substr($input->value, -1);
        switch ($digit) {
            case '1':
                if (($gate = self::featureGate($state, 'update_subscription', 'customer', 'c_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_menu');
                return Ivr::jump($state, 'customer', 'c_review');

            case '2':
                if (($gate = self::featureGate($state, 'update_address', 'customer', 'c_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_menu');
                return self::startPick($state, 'addr');

            case '3':
                if (($gate = self::featureGate($state, 'auto_renew', 'customer', 'c_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_menu');
                return self::startPick($state, 'ar');

            case '4':
                if (($gate = self::featureGate($state, 'update_card', 'customer', 'c_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_menu');
                return self::startPick($state, 'card');

            case '5':
                if (($gate = self::featureGate($state, 'renewal', 'customer', 'c_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_menu');
                return self::startPick($state, 'renew');

            case '6':
                if (!Config::feature('add_card') && !Config::feature('update_card')) {
                    return self::featureGate($state, 'add_card', 'customer', 'c_menu');
                }
                Ivr::clearRetry($state, 'c_menu');
                return Ivr::jump($state, 'customer', 'c_cards_menu');

            case '7':
                if (($gate = self::featureGate($state, 'add_subscription', 'customer', 'c_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_menu');
                $state['data'] = ['mode' => 'customer'];
                return Ivr::jump($state, 'signup', 's_start');

            case '8':
                if (($gate = self::featureGate($state, 'terms', 'customer', 'c_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_menu');
                $state['data']['terms_return'] = ['flow' => 'customer', 'step' => 'c_menu'];
                return Ivr::jump($state, 'terms', 't_start');

            case '9':
                Ivr::clearRetry($state, 'c_menu');
                return Ivr::jump($state, 'customer', 'c_bye');

            case '0':
                Ivr::clearRetry($state, 'c_menu');
                $state['step'] = 'c_menu';
                return self::menuGatherFor($state);

            default:
                if (Ivr::canRetry($state, 'c_menu')) {
                    $state['step'] = 'c_menu';
                    return Ivr::say(Config::script('invalid_input')) . "\n" . self::menuGatherFor($state);
                }
                return Ivr::giveUp($state);
        }
    }

    private static function menuGatherFor(array $state): string
    {
        $parts = [];
        if (Config::feature('update_subscription')) {
            $parts[] = Config::script('opt_review');
        }
        if (Config::feature('update_address')) {
            $parts[] = Config::script('opt_address');
        }
        if (Config::feature('auto_renew')) {
            $parts[] = Config::script('opt_autorenew');
        }
        if (Config::feature('update_card')) {
            $parts[] = Config::script('opt_changecard');
        }
        if (Config::feature('renewal')) {
            $parts[] = Config::script('opt_renew');
        }
        if (Config::feature('add_card') || Config::feature('update_card')) {
            $parts[] = Config::script('opt_cards');
        }
        if (Config::feature('add_subscription')) {
            $parts[] = Config::script('opt_newsub');
        }
        if (Config::feature('terms')) {
            $parts[] = Config::script('opt_terms_account');
        }
        $parts[] = Config::script('opt_endcall');
        return Ivr::menuGather($state, 'customer', 'c_menu', implode(' ', $parts));
    }

    /* ================================================================ */
    /* Review subscriptions                                              */
    /* ================================================================ */

    private static function cReview(array &$state): string
    {
        $state['flow'] = 'customer';
        $client = Ivr::client($state);
        $result = $client->getSubscriptions((int)$state['customer_id']);

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'c_review');
        }
        if (!$result['ok'] || !is_array($result['data'] ?? null)) {
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), Ivr::actionUrl($state, 'customer', 'c_menu'));
        }

        $subs = $result['data'];
        if (count($subs) === 0) {
            return Ivr::sayTo('There are no subscriptions on this account.', Ivr::actionUrl($state, 'customer', 'c_menu'));
        }

        $out = Ivr::say('You have ' . count($subs) . ' ' . (count($subs) === 1 ? 'subscription' : 'subscriptions') . '.');
        foreach ($subs as $sub) {
            $out .= "\n" . Ivr::say(self::subSummary($sub));
        }
        $state['step'] = 'c_review_menu';
        return $out . "\n" . Ivr::menuGather($state, 'customer', 'c_review_menu',
            'Press 0 to hear your subscriptions again. Press 1 to return to the menu.');
    }

    private static function cReviewMenu(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '0') {
            Ivr::clearRetry($state, 'c_review_menu');
            return Ivr::jump($state, 'customer', 'c_review');
        }
        if ($digit === '' || $digit === '1') {
            Ivr::clearRetry($state, 'c_review_menu');
            return Ivr::goto($state, 'customer', 'c_menu');
        }
        if (Ivr::canRetry($state, 'c_review_menu')) {
            $state['step'] = 'c_review_menu';
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'c_review_menu',
                'Press 0 to hear your subscriptions again. Press 1 to return to the menu.');
        }
        return Ivr::giveUp($state);
    }

    /* ================================================================ */
    /* Shared subscription picker                                        */
    /* ================================================================ */

    /**
     * List subscriptions and gather a choice.
     * $purpose: addr | ar | card | renew
     */
    private static function startPick(array &$state, string $purpose): string
    {
        $client = Ivr::client($state);
        $result = $client->getSubscriptions((int)$state['customer_id']);

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'c_menu');
        }
        if (!$result['ok'] || !is_array($result['data'] ?? null)) {
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), Ivr::actionUrl($state, 'customer', 'c_menu'));
        }

        $subs = $result['data'];
        if ($purpose === 'renew') {
            $subs = array_values(array_filter($subs, static function ($s) {
                return ($s['status'] ?? '') === 'inactive' || !empty($s['can']['renew_now']);
            }));
            if (count($subs) === 0) {
                return Ivr::sayTo('There are no ended subscriptions to renew on this account.',
                    Ivr::actionUrl($state, 'customer', 'c_menu'));
            }
        } elseif ($purpose === 'addr' || $purpose === 'ar' || $purpose === 'card') {
            $subs = array_values(array_filter($subs, static fn ($s) => ($s['status'] ?? '') !== 'canceled'));
            if (count($subs) === 0) {
                return Ivr::sayTo('There are no subscriptions on this account.',
                    Ivr::actionUrl($state, 'customer', 'c_menu'));
            }
        }

        $state['data']['pick_purpose'] = $purpose;
        $state['data']['pick_list'] = array_map(static fn ($s) => [
            'id' => (int)($s['id'] ?? 0),
            'status' => (string)($s['status'] ?? ''),
        ], $subs);

        $state['step'] = 'c_pick';
        $lines = [];
        foreach (array_slice($subs, 0, 9) as $i => $sub) {
            $lines[] = 'Press ' . ($i + 1) . ' for ' . self::subBrief($sub) . '.';
        }
        $lines[] = 'Press 0 to hear the list again.';
        return Ivr::menuGather($state, 'customer', 'c_pick', implode(' ', $lines));
    }

    private static function cPick(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $list = $state['data']['pick_list'] ?? [];
        $purpose = (string)($state['data']['pick_purpose'] ?? '');
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        $index = (int)$digit - 1;

        if ($digit === '0') {
            // Hear the available subscriptions again.
            Ivr::clearRetry($state, 'c_pick');
            $state['step'] = 'c_pick';
            return self::startPick($state, $purpose);
        }
        if ($digit === '' || !isset($list[$index])) {
            if (Ivr::canRetry($state, 'c_pick')) {
                $state['step'] = 'c_pick';
                return Ivr::say(Config::script('invalid_input')) . "\n" . self::startPick($state, $purpose);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'c_pick');
        $state['data']['sub_id'] = (int)$list[$index]['id'];

        return match ($purpose) {
            'addr' => self::addrBegin($state),
            'ar' => self::arBegin($state),
            'card' => self::cardBegin($state),
            'renew' => Ivr::jump($state, 'customer', 'c_ren_quote'),
            default => Ivr::goto($state, 'customer', 'c_menu'),
        };
    }

    private static function loadSub(array $state): ?array
    {
        $client = new DeeVochClient();
        $token = $state['dv_session'] ?? null;
        if (is_string($token) && $token !== '') {
            $client->setSessionToken($token);
        }
        $result = $client->getSubscription((int)$state['customer_id'], (int)($state['data']['sub_id'] ?? 0));
        return $result['ok'] && is_array($result['data'] ?? null) ? $result['data'] : null;
    }

    /* ================================================================ */
    /* Change delivery address                                           */
    /* ================================================================ */

    private static function addrBegin(array &$state): string
    {
        $sub = self::loadSub($state);
        if ($sub === null) {
            return Ivr::sayTo('I could not load that subscription.', Ivr::actionUrl($state, 'customer', 'c_menu'));
        }
        $state['data']['sub_delivery'] = $sub['delivery'] ?? [];

        $out = Ivr::say('The current delivery address is ' . Format::addressSpeech($sub['delivery'] ?? []) . '.');
        $state['step'] = 'c_addr_zip';
        return $out . "\n" . self::zipGather($state, 'customer', 'c_addr_zip');
    }

    private static function addrZip(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $zip = $input->isNone() ? null : Format::extractZip($input->value);
        if ($zip === null) {
            // Press 0 leaves the "we don't deliver" loop.
            if (Format::digits($input->value) === '0' && !empty($state['data']['zip_no_service'])) {
                unset($state['data']['zip_no_service']);
                Ivr::clearRetry($state, 'c_addr_zip');
        unset($state['data']['zip_keypad']);
                return Ivr::say('No problem.') . "\n" . Ivr::goto($state, 'customer', 'c_menu');
            }
            if (Ivr::canRetry($state, 'c_addr_zip')) {
                $state['step'] = 'c_addr_zip';
                return self::zipRetryGather($state, 'customer', 'c_addr_zip', self::retryPrefix($state),
                    trim($input->value) === '', !empty($state['data']['zip_no_service']) ? 'the account menu' : '');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'c_addr_zip');
        unset($state['data']['zip_keypad']);
        $confirm = self::sayConfirm($state, 'customer', 'c_addr_zip', $input->value, Format::spell($zip));
        if ($confirm !== null) {
            return $confirm;
        }

        // Always confirm we serve the ZIP; zippopotam adds the city.
        $client = Ivr::client($state);
        $zone = $client->getZone($zip);
        if (!$zone['ok']) {
            $state['step'] = 'c_addr_zip';
            if (($zone['error']['code'] ?? '') === 'zip_not_served') {
                $state['data']['zip_no_service'] = true;
                return self::zipNoServiceGather($state, 'customer', 'c_addr_zip', 'the account menu');
            }
            $msg = Ivr::errorSpeech($zone['error'] ?? []);
            return Ivr::say($msg) . "\n" . self::zipGather($state, 'customer', 'c_addr_zip');
        }
        unset($state['data']['zip_no_service']);

        $state['data']['addr_zip'] = $zip;
        $state['data']['addr_city'] = (string)($zone['data']['city'] ?? '');
        $state['data']['addr_state'] = (string)($zone['data']['state'] ?? '');

        $out = Ivr::say(self::zipConfirmLine($zip));
        $state['step'] = 'c_addr_street';
        return $out . "\n" . self::streetGather($state, 'customer', 'c_addr_street');
    }

    private static function addrStreet(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $street = $input->isNone() ? '' : Format::cleanStreet($input->value);
        if ($street === '' || !preg_match('/\d/', $street)) {
            if (Ivr::canRetry($state, 'c_addr_street')) {
                $state['step'] = 'c_addr_street';
                return Ivr::say(self::retryPrefix($state)) . "\n"
                    . self::streetGather($state, 'customer', 'c_addr_street');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'c_addr_street');
        $confirm = self::sayConfirm($state, 'customer', 'c_addr_street', $input->value, $street);
        if ($confirm !== null) {
            return $confirm;
        }
        $state['data']['addr_street'] = $street;

        $state['step'] = 'c_addr_apt';
        return self::aptGather($state, 'customer', 'c_addr_apt');
    }

    private static function addrApt(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $apt = $input->isNone() ? '' : Format::cleanUnit($input->value);
        Ivr::clearRetry($state, 'c_addr_apt');
        if ($apt !== '') {
            $confirm = self::sayConfirm($state, 'customer', 'c_addr_apt', $input->value, $apt);
            if ($confirm !== null) {
                return $confirm;
            }
        }
        $state['data']['addr_apt'] = $apt;

        $delivery = self::draftDelivery($state);
        $state['step'] = 'c_addr_confirm';
        return Ivr::say('The new delivery address is ' . Format::addressSpeech($delivery) . '.') . "\n"
            . Ivr::menuGather($state, 'customer', 'c_addr_confirm',
                'Press 1 to save this address. Press 2 to enter it again.');
    }

    private static function draftDelivery(array $state): array
    {
        return array_filter([
            'address_line_1' => (string)($state['data']['addr_street'] ?? ''),
            'address_line_2' => (string)($state['data']['addr_apt'] ?? ''),
            'city' => (string)($state['data']['addr_city'] ?? ''),
            'state' => (string)($state['data']['addr_state'] ?? ''),
            'zip' => (string)($state['data']['addr_zip'] ?? ''),
        ], static fn ($v) => $v !== '');
    }

    private static function addrConfirm(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if ($digit === '1') {
            Ivr::clearRetry($state, 'c_addr_confirm');
            return Ivr::jump($state, 'customer', 'c_addr_save');
        }
        if ($digit === '2') {
            Ivr::clearRetry($state, 'c_addr_confirm');
            $state['step'] = 'c_addr_zip';
            return self::zipGather($state, 'customer', 'c_addr_zip');
        }
        if (Ivr::canRetry($state, 'c_addr_confirm')) {
            $state['step'] = 'c_addr_confirm';
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'c_addr_confirm',
                'Press 1 to save this address. Press 2 to enter it again.');
        }
        return Ivr::giveUp($state);
    }

    private static function addrSave(array &$state): string
    {
        $state['flow'] = 'customer';
        $client = Ivr::client($state);
        $result = $client->updateSubscription(
            (int)$state['customer_id'],
            (int)$state['data']['sub_id'],
            ['delivery' => self::draftDelivery($state)]
        );

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'c_addr_save');
        }
        if (!$result['ok']) {
            $code = $result['error']['code'] ?? '';
            if ($code === 'zip_not_served') {
                $state['step'] = 'c_addr_zip';
                return Ivr::say(Ivr::errorSpeech($result['error'])) . "\n" . self::zipGather($state, 'customer', 'c_addr_zip');
            }
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), Ivr::actionUrl($state, 'customer', 'c_menu'));
        }

        $out = Ivr::say(Config::script('address_saved'));
        foreach ($result['warnings'] ?? [] as $warning) {
            $out .= "\n" . Ivr::say((string)$warning);
        }
        return $out . "\n" . Ivr::goto($state, 'customer', 'c_menu');
    }

    /* ================================================================ */
    /* Auto-renew                                                        */
    /* ================================================================ */

    private static function arBegin(array &$state): string
    {
        $sub = self::loadSub($state);
        if ($sub === null) {
            return Ivr::sayTo('I could not load that subscription.', Ivr::actionUrl($state, 'customer', 'c_menu'));
        }
        $state['data']['ar_current'] = !empty($sub['auto_renew']);

        $state['step'] = 'c_ar_choose';
        return Ivr::menuGather($state, 'customer', 'c_ar_choose',
            'Automatic renewal is currently ' . ($state['data']['ar_current'] ? 'on' : 'off')
            . '. Press 1 to turn it on. Press 2 to turn it off.');
    }

    private static function arChoose(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if (!in_array($digit, ['1', '2'], true)) {
            if (Ivr::canRetry($state, 'c_ar_choose')) {
                $state['step'] = 'c_ar_choose';
                return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'c_ar_choose',
                    'Press 1 to turn automatic renewal on. Press 2 to turn it off.');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'c_ar_choose');
        $state['data']['ar_new'] = $digit === '1';
        return Ivr::jump($state, 'customer', 'c_ar_save');
    }

    private static function arSave(array &$state): string
    {
        $state['flow'] = 'customer';
        $on = !empty($state['data']['ar_new']);
        $client = Ivr::client($state);
        $result = $client->updateSubscription(
            (int)$state['customer_id'],
            (int)$state['data']['sub_id'],
            ['auto_renew' => $on]
        );

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'c_ar_save');
        }
        if (!$result['ok']) {
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), Ivr::actionUrl($state, 'customer', 'c_menu'));
        }

        $out = Ivr::say($on ? Config::script('auto_renew_on') : Config::script('auto_renew_off'));
        foreach ($result['warnings'] ?? [] as $warning) {
            $out .= "\n" . Ivr::say((string)$warning);
        }
        return $out . "\n" . Ivr::goto($state, 'customer', 'c_menu');
    }

    /* ================================================================ */
    /* Change the card on a subscription                                 */
    /* ================================================================ */

    private static function cardBegin(array &$state): string
    {
        $sub = self::loadSub($state);
        if ($sub === null) {
            return Ivr::sayTo('I could not load that subscription.', Ivr::actionUrl($state, 'customer', 'c_menu'));
        }
        $current = $sub['card'] ?? null;
        $out = $current !== null
            ? Ivr::say('This subscription is paid with ' . Format::cardSpeech($current) . '.')
            : Ivr::say('This subscription has no card on it.');
        $state['step'] = 'c_card_list';
        return $out . "\n" . self::savedCardPicker($state, 'c_card_choose');
    }

    private static function savedCardPicker(array $state, string $step): string
    {
        $client = new DeeVochClient();
        $token = $state['dv_session'] ?? null;
        if (is_string($token) && $token !== '') {
            $client->setSessionToken($token);
        }
        $cards = $client->getCards((int)$state['customer_id']);
        $list = $cards['ok'] && is_array($cards['data'] ?? null) ? $cards['data'] : [];
        $state['data']['saved_cards'] = $list;

        $lines = self::cardChoices($list);
        $lines[] = 'Press 9 to enter a new card.';
        $lines[] = 'Press 0 to go back.';
        return Ivr::menuGather($state, 'customer', $step, implode(' ', $lines));
    }

    private static function cardList(array &$state): string
    {
        $state['flow'] = 'customer';
        $state['step'] = 'c_card_choose';
        return self::savedCardPicker($state, 'c_card_choose');
    }

    private static function cardChoose(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $cards = $state['data']['saved_cards'] ?? [];
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '0') {
            Ivr::clearRetry($state, 'c_card_choose');
            return Ivr::goto($state, 'customer', 'c_menu');
        }
        if ($digit === '9') {
            Ivr::clearRetry($state, 'c_card_choose');
            $state['step'] = 'c_card_num';
            return self::cardLengthGather($state, 'customer', 'c_card_num');
        }
        $index = (int)$digit - 1;
        if ($digit !== '' && isset($cards[$index])) {
            Ivr::clearRetry($state, 'c_card_choose');
            $card = $cards[$index];
            $state['data']['put_card'] = ['card_id' => (int)$card['id']];
            $state['data']['put_label'] = Format::cardSpeech($card);
            return Ivr::jump($state, 'customer', 'c_card_put');
        }

        if (Ivr::canRetry($state, 'c_card_choose')) {
            $state['step'] = 'c_card_choose';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::savedCardPicker($state, 'c_card_choose');
        }
        return Ivr::giveUp($state);
    }

    private static function cardNum(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        return self::collectCardNumber($state, $input, 'customer', 'c_card', 'c_card_exp');
    }

    private static function cardExp(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        return self::collectCardExpiry($state, $input, 'customer', 'c_card', 'c_card_cvv');
    }

    private static function cardCvv(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        return self::collectCardCvv($state, $input, 'customer', 'c_card', 'c_card_zip');
    }

    private static function cardZip(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $retry = self::collectCardZip($state, $input, 'customer', 'c_card');
        if ($retry !== null) {
            return $retry;
        }

        // Marker only - the raw fields stay in the sealed vault and are
        // read back in c_card_put for the API call.
        $state['data']['put_card'] = ['new_card' => true];
        $state['data']['put_label'] = (string)($state['data']['card_label'] ?? '');

        return Ivr::jump($state, 'customer', 'c_card_put');
    }

    /** Put the chosen/new card on the subscription, or save a new card. */
    private static function cardPut(array &$state): string
    {
        $state['flow'] = 'customer';
        $client = Ivr::client($state);
        $payload = $state['data']['put_card'] ?? [];
        $purpose = (string)($state['data']['pick_purpose'] ?? '');

        // A freshly collected card lives only in the sealed vault; open it
        // for this one API call.
        if (!empty($payload['new_card'])) {
            $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
            $payload = [
                'number' => (string)($fields['number'] ?? ''),
                'expires' => (string)($fields['expires'] ?? ''),
                'zip' => (string)($fields['zip'] ?? ''),
                'security_code' => (string)($fields['security_code'] ?? ''),
            ];
        }

        // "Add a card" from the saved-cards menu: save it, no charge,
        // with a fresh Idempotency-Key per attempt.
        if ($purpose === 'cards_menu') {
            if (!empty($state['data']['pending_idem_active'])) {
                $key = (string)$state['data']['pending_idem'];
            } else {
                $key = DeeVochClient::newIdempotencyKey();
                $state['data']['pending_idem'] = $key;
                $state['data']['pending_idem_active'] = true;
            }
            $result = $client->addCard((int)$state['customer_id'], $payload, $key);
            unset($state['data']['pending_idem'], $state['data']['pending_idem_active']);
        } else {
            $result = $client->setSubscriptionCard(
                (int)$state['customer_id'],
                (int)$state['data']['sub_id'],
                isset($payload['card_id']) ? ['card_id' => $payload['card_id']] : ['card' => $payload]
            );
        }

        // The card data has been used - scrub it from the call state now.
        CardVault::scrub($state);

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'c_card_put');
        }
        if (!$result['ok']) {
            $code = $result['error']['code'] ?? '';
            if ($code === 'card_invalid' && !isset($payload['card_id'])) {
                $state['step'] = 'c_card_num';
                return Ivr::say(Ivr::errorSpeech($result['error'])) . "\n"
                    . self::cardLengthGather($state, 'customer', 'c_card_num');
            }
            $back = $purpose === 'cards_menu' ? 'c_cards_menu' : 'c_menu';
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), Ivr::actionUrl($state, 'customer', $back));
        }

        $state['data']['put_label'] = (string)($state['data']['put_label'] ?? 'your card');
        return Ivr::jump($state, 'customer', 'c_card_done');
    }

    private static function cardDone(array &$state): string
    {
        $state['flow'] = 'customer';
        $purpose = (string)($state['data']['pick_purpose'] ?? '');

        // Coming back from a renewal card change: return to the quote.
        if ($purpose === 'renew') {
            $state['step'] = 'c_ren_quote';
            return Ivr::sayTo(Config::script('card_on_subscription', [
                'card' => (string)($state['data']['put_label'] ?? 'your card'),
            ]), Ivr::actionUrl($state, 'customer', 'c_ren_quote'));
        }

        if ($purpose === 'cards_menu') {
            $state['step'] = 'c_cards_menu';
            return Ivr::sayTo(Config::script('card_saved') . ' Your ' . (string)($state['data']['put_label'] ?? 'card') . ' is saved.',
                Ivr::actionUrl($state, 'customer', 'c_cards_menu'));
        }

        $out = Ivr::say(Config::script('card_on_subscription', [
            'card' => (string)($state['data']['put_label'] ?? 'your card'),
        ]));
        return $out . "\n" . Ivr::goto($state, 'customer', 'c_menu');
    }

    /* ================================================================ */
    /* Renew an ended subscription                                       */
    /* ================================================================ */

    private static function renQuote(array &$state): string
    {
        $state['flow'] = 'customer';
        $client = Ivr::client($state);
        $result = $client->getRenewalQuote((int)$state['customer_id'], (int)($state['data']['sub_id'] ?? 0));

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'c_ren_quote');
        }
        if (!$result['ok'] || !is_array($result['data'] ?? null)) {
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), Ivr::actionUrl($state, 'customer', 'c_menu'));
        }

        $quote = $result['data'];
        $state['data']['ren_quote'] = $quote;
        $currency = (string)($quote['currency'] ?? 'USD');

        $out = Ivr::say('To renew the ' . (string)($quote['plan'] ?? 'subscription')
            . ' plan: ' . Format::moneySpeech($quote['price'] ?? 0, $currency)
            . ', from ' . Format::dateSpeech($quote['start'] ?? null)
            . ' to ' . Format::dateSpeech($quote['end'] ?? null) . '.');

        $warnings = array_merge($result['warnings'] ?? [], is_array($quote['warnings'] ?? null) ? $quote['warnings'] : []);
        $cardExpired = false;
        foreach ($warnings as $warning) {
            $out .= "\n" . Ivr::say((string)$warning);
            if (stripos((string)$warning, 'expired') !== false) {
                $cardExpired = true;
            }
        }

        if ($cardExpired) {
            $state['step'] = 'c_ren_cardask';
            $out .= "\n" . Ivr::menuGather($state, 'customer', 'c_ren_cardask',
                'Press 1 to put a new card on it first. Press 2 to try with the card on file.');
            return $out;
        }

        $state['step'] = 'c_ren_ar';
        $out .= "\n" . Ivr::menuGather($state, 'customer', 'c_ren_ar',
            'Press 1 to also turn automatic renewal on. Press 2 to keep automatic renewal off.');
        return $out;
    }

    private static function renCardAsk(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if ($digit === '1') {
            Ivr::clearRetry($state, 'c_ren_cardask');
            $state['data']['pick_purpose'] = 'renew';
            $state['step'] = 'c_card_num';
            return self::cardLengthGather($state, 'customer', 'c_card_num');
        }
        if ($digit === '2') {
            Ivr::clearRetry($state, 'c_ren_cardask');
            $state['step'] = 'c_ren_ar';
            return Ivr::menuGather($state, 'customer', 'c_ren_ar',
                'Press 1 to also turn automatic renewal on. Press 2 to keep automatic renewal off.');
        }
        if (Ivr::canRetry($state, 'c_ren_cardask')) {
            $state['step'] = 'c_ren_cardask';
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'c_ren_cardask',
                'Press 1 to put a new card on it first. Press 2 to try with the card on file.');
        }
        return Ivr::giveUp($state);
    }

    private static function renAutoRenew(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if (!in_array($digit, ['1', '2'], true)) {
            if (Ivr::canRetry($state, 'c_ren_ar')) {
                $state['step'] = 'c_ren_ar';
                return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'c_ren_ar',
                    'Press 1 to turn automatic renewal on. Press 2 to keep it off.');
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, 'c_ren_ar');
        $state['data']['ren_auto'] = $digit === '1';

        $quote = $state['data']['ren_quote'] ?? [];
        $currency = (string)($quote['currency'] ?? 'USD');
        $card = $quote['card'] ?? null;
        $label = is_array($card) ? Format::cardSpeech($card) : 'the card on file';

        $state['step'] = 'c_ren_confirm';
        return Ivr::menuGather($state, 'customer', 'c_ren_confirm',
            Ivr::chargeConfirmPrompt($quote['price'] ?? 0, $label, $currency));
    }

    private static function renConfirm(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $digit = $input->isNone() ? '' : substr($input->value, -1);
        if ($digit === '1') {
            Ivr::clearRetry($state, 'c_ren_confirm');
            return Ivr::jump($state, 'customer', 'c_ren_do');
        }
        if ($digit === '2') {
            Ivr::clearRetry($state, 'c_ren_confirm');
            return Ivr::say('The subscription was not renewed.') . "\n" . Ivr::goto($state, 'customer', 'c_menu');
        }
        if (Ivr::canRetry($state, 'c_ren_confirm')) {
            $quote = $state['data']['ren_quote'] ?? [];
            $currency = (string)($quote['currency'] ?? 'USD');
            $card = $quote['card'] ?? null;
            $label = is_array($card) ? Format::cardSpeech($card) : 'the card on file';
            $state['step'] = 'c_ren_confirm';
            return Ivr::say(Config::script('invalid_input')) . "\n" . Ivr::menuGather($state, 'customer', 'c_ren_confirm',
                Ivr::chargeConfirmPrompt($quote['price'] ?? 0, $label, $currency));
        }
        return Ivr::giveUp($state);
    }

    private static function renDo(array &$state): string
    {
        $state['flow'] = 'customer';
        $quote = $state['data']['ren_quote'] ?? [];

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
        $result = $client->renewSubscription(
            (int)$state['customer_id'],
            (int)($state['data']['sub_id'] ?? 0),
            array_filter([
                'expected_amount' => $quote['price'] ?? 0,
                'auto_renew' => (bool)($state['data']['ren_auto'] ?? false),
            ], static fn ($v) => $v !== null),
            $key
        );

        $error = $result['error'] ?? [];
        $code = (string)($error['code'] ?? '');

        if ($result['timed_out'] || in_array($code, ['timeout', 'network_error', 'request_in_progress'], true)) {
            if ((int)($state['data']['pending_attempts'] ?? 1) <= 2) {
                $state['step'] = 'c_ren_do';
                return Ivr::sayTo(Config::script('rate_limited'), Ivr::actionUrl($state, 'customer', 'c_ren_do'));
            }
            unset($state['data']['pending_idem'], $state['data']['pending_idem_active']);
            return Ivr::endCall($state, Config::script('charge_never_completed'));
        }
        unset($state['data']['pending_idem'], $state['data']['pending_idem_active']);

        if ($result['ok'] && is_array($result['data'] ?? null)) {
            $sub = $result['data']['subscription'] ?? [];
            $out = Ivr::say(Config::script('renew_done', [
                'end' => Format::dateSpeech($sub['end'] ?? null),
            ]));
            foreach ($result['warnings'] ?? [] as $warning) {
                $out .= "\n" . Ivr::say((string)$warning);
            }
            return $out . "\n" . Ivr::goto($state, 'customer', 'c_menu');
        }

        switch ($code) {
            case 'card_declined':
                $state['step'] = 'c_ren_cardask';
                return Ivr::say(Config::script('card_declined') . ' ' . Ivr::errorSpeech($error, '')) . "\n"
                    . Ivr::menuGather($state, 'customer', 'c_ren_cardask',
                        'Press 1 to put a different card on it. Press 2 to start over.');

            case 'price_changed':
                $newQuote = $error['quote'] ?? null;
                if (is_array($newQuote)) {
                    $state['data']['ren_quote'] = array_merge($quote, $newQuote);
                }
                $state['step'] = 'c_ren_quote';
                return Ivr::say('The price has changed. Here is the new quote.') . "\n"
                    . Ivr::goto($state, 'customer', 'c_ren_quote');

            case 'charged_not_saved':
                return Ivr::endCall($state, Config::script('charge_never_completed'));

            default:
                return Ivr::sayTo(Ivr::errorSpeech($error ?? []), Ivr::actionUrl($state, 'customer', 'c_menu'));
        }
    }

    /* ================================================================ */
    /* Saved cards menu                                                  */
    /* ================================================================ */

    private static function cardsMenu(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';

        if ($input->isNone()) {
            $state['step'] = 'c_cards_menu';
            return self::cardsMenuGather($state);
        }

        $digit = substr($input->value, -1);
        switch ($digit) {
            case '1':
                Ivr::clearRetry($state, 'c_cards_menu');
                $client = Ivr::client($state);
                $cards = $client->getCards((int)$state['customer_id']);
                $list = $cards['ok'] && is_array($cards['data'] ?? null) ? $cards['data'] : [];
                if (count($list) === 0) {
                    $out = Ivr::say('There are no saved cards on this account.');
                } else {
                    $out = Ivr::say('Your saved cards are:');
                    foreach ($list as $card) {
                        $line = Format::cardSpeech($card);
                        if (!empty($card['expires'])) {
                            $line .= ', expiring ' . Format::expirySpeech($card['expires']);
                        }
                        if (!empty($card['expired'])) {
                            $line .= ', which has expired';
                        }
                        $out .= "\n" . Ivr::say($line . '.');
                    }
                }
                $state['step'] = 'c_cards_menu';
                return $out . "\n" . self::cardsMenuGather($state);

            case '2':
                if (($gate = self::featureGate($state, 'add_card', 'customer', 'c_cards_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_cards_menu');
                $state['data']['pick_purpose'] = 'cards_menu';
                $state['step'] = 'c_card_num';
                return self::cardLengthGather($state, 'customer', 'c_card_num');

            case '3':
                if (($gate = self::featureGate($state, 'update_card', 'customer', 'c_cards_menu')) !== null) {
                    return $gate;
                }
                Ivr::clearRetry($state, 'c_cards_menu');
                $state['step'] = 'c_cards_del';
                return self::cardsDelPicker($state);

            case '9':
                Ivr::clearRetry($state, 'c_cards_menu');
                return Ivr::goto($state, 'customer', 'c_menu');

            default:
                if (Ivr::canRetry($state, 'c_cards_menu')) {
                    $state['step'] = 'c_cards_menu';
                    return Ivr::say(Config::script('invalid_input')) . "\n" . self::cardsMenuGather($state);
                }
                return Ivr::giveUp($state);
        }
    }

    private static function cardsMenuGather(array $state): string
    {
        $parts = [];
        $parts[] = 'Press 1 to hear your saved cards.';
        if (Config::feature('add_card')) {
            $parts[] = 'Press 2 to add a card.';
        }
        if (Config::feature('update_card')) {
            $parts[] = 'Press 3 to remove a card.';
        }
        $parts[] = 'Press 9 to go back.';
        return Ivr::menuGather($state, 'customer', 'c_cards_menu', implode(' ', $parts));
    }

    private static function cardsDelPicker(array &$state): string
    {
        $client = Ivr::client($state);
        $cards = $client->getCards((int)$state['customer_id']);
        $list = $cards['ok'] && is_array($cards['data'] ?? null) ? $cards['data'] : [];
        if (count($list) === 0) {
            $state['step'] = 'c_cards_menu';
            return Ivr::sayTo('There are no saved cards to remove.', Ivr::actionUrl($state, 'customer', 'c_cards_menu'));
        }
        $state['data']['saved_cards'] = $list;

        $lines = self::cardChoices($list);
        $lines[] = 'Press 0 to go back.';
        $state['step'] = 'c_cards_del';
        return Ivr::menuGather($state, 'customer', 'c_cards_del', 'Which card should be removed? ' . implode(' ', $lines));
    }

    private static function cardsDelPick(array &$state, Input $input): string
    {
        $state['flow'] = 'customer';
        $cards = $state['data']['saved_cards'] ?? [];
        $digit = $input->isNone() ? '' : substr($input->value, -1);

        if ($digit === '0') {
            Ivr::clearRetry($state, 'c_cards_del');
            $state['step'] = 'c_cards_menu';
            return Ivr::goto($state, 'customer', 'c_cards_menu');
        }
        $index = (int)$digit - 1;
        if ($digit !== '' && isset($cards[$index])) {
            Ivr::clearRetry($state, 'c_cards_del');
            $state['data']['del_card_id'] = (int)$cards[$index]['id'];
            $state['data']['del_label'] = Format::cardSpeech($cards[$index]);
            return Ivr::jump($state, 'customer', 'c_cards_del_do');
        }
        if (Ivr::canRetry($state, 'c_cards_del')) {
            $state['step'] = 'c_cards_del';
            return Ivr::say(Config::script('invalid_input')) . "\n" . self::cardsDelPicker($state);
        }
        return Ivr::giveUp($state);
    }

    private static function cardsDelDo(array &$state): string
    {
        $state['flow'] = 'customer';
        $client = Ivr::client($state);
        $result = $client->deleteCard((int)$state['customer_id'], (int)($state['data']['del_card_id'] ?? 0));

        if (isset($result['error']['code']) && $result['error']['code'] === 'too_many_requests') {
            return Ivr::rateLimitedRetry($state, 'customer', 'c_cards_del_do');
        }
        if (!$result['ok']) {
            $state['step'] = 'c_cards_menu';
            return Ivr::sayTo(Ivr::errorSpeech($result['error'] ?? []), Ivr::actionUrl($state, 'customer', 'c_cards_menu'));
        }

        $out = Ivr::say('Your ' . (string)($state['data']['del_label'] ?? 'card') . ' was removed.');
        $state['step'] = 'c_cards_menu';
        return $out . "\n" . Ivr::goto($state, 'customer', 'c_cards_menu');
    }
}
