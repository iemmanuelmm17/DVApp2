<?php
/**
 * Shared card collection steps. Keypad only (card data never uses
 * speech or transcripts). The switch completes a Gather only when
 * exactly numDigits arrive, so the number is asked in parts: first the
 * number of digits on the card (2), then balanced groups of up to four
 * digits with exact counts. Every prompt lives INSIDE its Gather.
 */
declare(strict_types=1);

namespace App\Flow;

use App\CardVault;
use App\Config;
use App\Format;
use App\Input;
use App\Ivr;

trait CardEntry
{
    /**
     * Balanced part sizes for a card number of $len digits: groups of up
     * to four (16 -> 4+4+4+4, 15 -> 4+4+4+3, 13 -> 4+3+3+3).
     */
    private static function cardNumPlan(int $len): array
    {
        $parts = (int)ceil($len / 4);
        $base = intdiv($len, $parts);
        $extra = $len % $parts;
        $plan = [];
        for ($i = 0; $i < $parts; $i++) {
            $plan[] = $base + ($i < $extra ? 1 : 0);
        }
        return $plan;
    }

    protected static function collectCardNumber(array &$state, Input $input, string $flow, string $prefix, string $nextStep): string
    {
        $step = $prefix . '_num';
        $plan = $state['data']['card_num_plan'] ?? null;
        $idx = (int)($state['data']['card_num_idx'] ?? 0);

        if (!is_array($plan) || $plan === []) {
            // First answer: how many digits the card has (2 digits).
            $raw = $input->isNone() ? '' : Format::digits($input->value);
            $len = (int)$raw;
            if (strlen($raw) !== 2 || $len < 13 || $len > 19) {
                self::cardDebug($step, $input, 'result=invalid');
                if (Ivr::canRetry($state, $step)) {
                    $state['step'] = $step;
                    return Ivr::say('That does not look right. ' . Config::script('ask_card_length'))
                        . "\n" . self::cardLengthGather($state, $flow, $step);
                }
                return Ivr::giveUp($state);
            }
            Ivr::clearRetry($state, $step);
            $plan = self::cardNumPlan($len);
            $state['data']['card_num_plan'] = $plan;
            $state['data']['card_num_idx'] = 0;
            self::cardDebug($step, $input, 'result=ok length=' . $len . ' parts=' . implode('+', $plan));
            return self::cardPartGather($state, $flow, $step, (int)$plan[0], true, count($plan) === 1);
        }

        // Later answers: one exact-size part of the number.
        $size = (int)($plan[$idx] ?? 4);
        $digits = $input->isNone() ? '' : Format::digits($input->value);
        if (strlen($digits) !== $size) {
            self::cardDebug($step, $input, 'result=invalid part=' . ($idx + 1) . '/' . count($plan));
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say('That was not ' . self::numWord($size) . ' digits. Please try again.')
                    . "\n" . self::cardPartGather($state, $flow, $step, $size, $idx === 0, $idx === count($plan) - 1);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['number'] = (string)($fields['number'] ?? '') . $digits;
        $state['data']['card_blob'] = CardVault::seal($fields);

        $idx++;
        $state['data']['card_num_idx'] = $idx;
        self::cardDebug($step, $input, 'part=' . $idx . '/' . count($plan) . ' result=ok');

        if ($idx < count($plan)) {
            return self::cardPartGather($state, $flow, $step, (int)$plan[$idx], false, $idx === count($plan) - 1);
        }

        $number = (string)($fields['number'] ?? '');
        unset($state['data']['card_num_plan'], $state['data']['card_num_idx']);
        self::cardDebug($step, $input, 'result=ok length=' . strlen($number)
            . ' brand=' . Format::cardType($number) . ' last4=' . substr($number, -4));

        $state['step'] = $nextStep;
        return self::cardExpiryGather($state, $flow, $nextStep);
    }

    protected static function collectCardExpiry(array &$state, Input $input, string $flow, string $prefix, string $nextStep): string
    {
        $step = $prefix . '_exp';
        if ($input->isNone()) {
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say(Config::script('invalid_input'))
                    . "\n" . self::cardExpiryGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        $d = Format::digits($input->value);
        $month = (int)substr($d, 0, 2);
        $year = (int)substr($d, 2, 2);
        if (strlen($d) !== 4 || $month < 1 || $month > 12) {
            self::cardDebug($step, $input, 'result=invalid');
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say(Config::script('invalid_input'))
                    . "\n" . self::cardExpiryGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['expires'] = sprintf('%02d/%02d', $month, $year);
        $state['data']['card_blob'] = CardVault::seal($fields);
        self::cardDebug($step, $input, 'result=ok');

        $state['step'] = $nextStep;
        return self::cardCvvSizeGather($state, $flow, $nextStep);
    }

    protected static function collectCardCvv(array &$state, Input $input, string $flow, string $prefix, string $nextStep): string
    {
        $step = $prefix . '_cvv';
        $size = $state['data']['card_cvv_size'] ?? null;

        if ($size === null) {
            // First answer: how many digits the security code has.
            $d = $input->isNone() ? '' : Format::digits($input->value);
            if ($d !== '3' && $d !== '4') {
                self::cardDebug($step, $input, 'result=invalid');
                if (Ivr::canRetry($state, $step)) {
                    $state['step'] = $step;
                    return Ivr::say(Config::script('invalid_input') . ' ' . Config::script('ask_card_cvv_size'))
                        . "\n" . self::cardCvvSizeGather($state, $flow, $step);
                }
                return Ivr::giveUp($state);
            }
            Ivr::clearRetry($state, $step);
            $state['data']['card_cvv_size'] = (int)$d;
            return self::cardCvvGather($state, $flow, $step, (int)$d);
        }

        $cvv = $input->isNone() ? '' : Format::digits($input->value);
        if (strlen($cvv) !== (int)$size) {
            self::cardDebug($step, $input, 'result=invalid');
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say('That was not ' . self::numWord((int)$size) . ' digits. Please enter the security code again.')
                    . "\n" . self::cardCvvGather($state, $flow, $step, (int)$size);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);
        unset($state['data']['card_cvv_size']);
        self::cardDebug($step, $input, 'result=ok length=' . strlen($cvv));

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['security_code'] = $cvv;
        $state['data']['card_blob'] = CardVault::seal($fields);

        $state['step'] = $nextStep;
        return self::cardZipGather($state, $flow, $nextStep);
    }

    /**
     * Collect the billing ZIP; returns null when the card is complete.
     * The safe label (type + last four only) is stored for the confirm.
     */
    protected static function collectCardZip(array &$state, Input $input, string $flow, string $prefix): ?string
    {
        $step = $prefix . '_czip';
        if ($input->isNone()) {
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say(Config::script('invalid_input'))
                    . "\n" . self::cardZipGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        $zip = Format::digits($input->value);
        if (strlen($zip) !== 5) {
            self::cardDebug($step, $input, 'result=invalid');
            if (Ivr::canRetry($state, $step)) {
                $state['step'] = $step;
                return Ivr::say(Config::script('invalid_input'))
                    . "\n" . self::cardZipGather($state, $flow, $step);
            }
            return Ivr::giveUp($state);
        }
        Ivr::clearRetry($state, $step);

        $fields = CardVault::open((string)($state['data']['card_blob'] ?? ''));
        $fields['zip'] = $zip;
        $state['data']['card_blob'] = CardVault::seal($fields);
        self::cardDebug($step, $input, 'result=ok');

        // Safe label: type + last four only.
        $state['data']['card_label'] = Format::cardSpeech([
            'type' => Format::cardType((string)($fields['number'] ?? '')),
            'last_four' => substr((string)($fields['number'] ?? ''), -4),
        ]);

        return null;
    }

    /** Metadata-only card debug line - NEVER log the PAN or security code. */
    private static function cardDebug(string $step, Input $input, string $info): void
    {
        if (!Config::get('ivr.log_card_debug', false)) {
            return;
        }
        $in = $input->isNone() ? 0 : strlen(Format::digits($input->value));
        \App\Log::info('card-debug ' . $step . ' input-digits=' . $in . ' ' . $info);
    }
}
