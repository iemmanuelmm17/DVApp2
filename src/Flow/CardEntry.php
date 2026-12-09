<?php
/**
 * Shared card collection steps (number -> expiry -> security code -> ZIP).
 *
 * Both the signup flow (s_card_*) and the customer flow (c_card_*) run the
 * same DTMF-only collection: validate, seal each field into the CardVault
 * immediately, and gather the next field. The flows differ only in step
 * names and in what happens after the ZIP is collected, so each flow keeps
 * a thin wrapper that names its steps and handles completion.
 *
 * Card fields are never stored or logged in the clear, never spoken back
 * beyond type + last four, and speech input is never accepted for them.
 *
 * Optional debug tracing (Config "log_card_debug") records METADATA only -
 * digit counts, lengths, brand, last four, validity. The PAN and security
 * code values themselves are never written to any log.
 */
declare(strict_types=1);

namespace App\Flow;

use App\CardVault;
use App\Config;
use App\Format;
use App\Input;
use App\Ivr;
use App\Log;

trait CardEntry
{
    /**
     * Debug trace for one card step (metadata only, gated by the
     * log_card_debug setting - never any card values).
     */
    private static function cardDebug(string $step, Input $input, string $detail): void
    {
        if (!Config::get('ivr.log_card_debug', false)) {
            return;
        }
        $in = $input->isNone() ? 0 : strlen(Format::digits($input->value));
        Log::info('card-debug ' . $step . ' input-digits=' . $in . ' ' . $detail);
    }

    /**
     * Collect the card number and gather the expiry.
     * Step: "{prefix}_num" -> "{nextStep}".
     */
    protected static function collectCardNumber(array &$state, Input $input, string $flow, string $prefix, string $nextStep): string
    {
        $step = $prefix . '_num';
        $number = $input->isNone() ? null : Format::extractCardNumber($input->value);
        if ($number === null) {
            self::cardDebug($step, $input, 'result=invalid');
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say('That card number was not complete. Please enter it again using the keypad.') . "\n"
                    . self::cardNumberGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);
        self::cardDebug($step, $input, 'result=ok length=' . strlen($number)
            . ' brand=' . Format::cardType($number) . ' last4=' . substr($number, -4));

        // Sealed immediately - never stored or logged in the clear.
        $state['data']['card_blob'] = CardVault::seal(['number' => $number]);

        $state['step'] = $nextStep;
        return self::cardExpiryGather($state, $flow, $nextStep);
    }

    /**
     * Collect the expiry (MMYY) and gather the security code.
     * Step: "{prefix}_exp" -> "{nextStep}".
     */
    protected static function collectCardExpiry(array &$state, Input $input, string $flow, string $prefix, string $nextStep): string
    {
        $step = $prefix . '_exp';
        $digits = $input->isNone() ? '' : Format::digits($input->value);
        $mm = (int)substr($digits, 0, 2);
        $yy = (int)substr($digits, 2, 2);
        $nowY = (int)date('y');
        $valid = strlen($digits) === 4 && $mm >= 1 && $mm <= 12 && $yy >= $nowY && ($yy > $nowY || $mm >= (int)date('n'));

        if (!$valid) {
            self::cardDebug($step, $input, 'result=invalid');
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say('That expiration date does not look right. Please enter two digit month and two digit year.') . "\n"
                    . self::cardExpiryGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);
        self::cardDebug($step, $input, 'result=ok');

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['expires'] = sprintf('%02d/%02d', $mm, $yy);
        $state['data']['card_blob'] = CardVault::seal($fields);

        $state['step'] = $nextStep;
        return self::cardCvvGather($state, $flow, $nextStep);
    }

    /**
     * Collect the security code and gather the billing ZIP.
     * Step: "{prefix}_cvv" -> "{nextStep}".
     */
    protected static function collectCardCvv(array &$state, Input $input, string $flow, string $prefix, string $nextStep): string
    {
        $step = $prefix . '_cvv';
        $cvv = $input->isNone() ? '' : Format::digits($input->value);
        if (strlen($cvv) < 3 || strlen($cvv) > 4) {
            self::cardDebug($step, $input, 'result=invalid');
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say('That security code was not complete. Please enter the three or four digits from the card.') . "\n"
                    . self::cardCvvGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);
        self::cardDebug($step, $input, 'result=ok length=' . strlen($cvv));

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['security_code'] = $cvv;
        $state['data']['card_blob'] = CardVault::seal($fields);

        $state['step'] = $nextStep;
        return self::cardZipGather($state, $flow, $nextStep);
    }

    /**
     * Collect the billing ZIP (keypad, like the card fields) and finish the
     * collection: the sealed vault holds the fields and a safe label
     * (type + last four only) is stored in $state['data']['card_label'].
     *
     * Returns retry/give-up XML, or null on success - the caller decides
     * what happens next (confirm, charge, put-on-subscription...).
     */
    protected static function collectCardZip(array &$state, Input $input, string $flow, string $prefix): ?string
    {
        $step = $prefix . '_zip';
        $zip = $input->isNone() ? null : Format::extractZip($input->value);
        if ($zip === null) {
            self::cardDebug($step, $input, 'result=invalid');
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say(Config::script('invalid_input')) . "\n"
                    . self::cardZipGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);
        self::cardDebug($step, $input, 'result=ok');

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['zip'] = $zip;
        $state['data']['card_blob'] = CardVault::seal($fields);

        // Safe label: type + last four only.
        $state['data']['card_label'] = Format::cardSpeech([
            'type' => Format::cardType((string)($fields['number'] ?? '')),
            'last_four' => substr((string)($fields['number'] ?? ''), -4),
        ]);

        return null;
    }
}
