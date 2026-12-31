<?php
/**
 * IVR engine glue: entry points, step callbacks, shared speak/gather
 * helpers and safety rules (no account details before verification, no
 * full card numbers ever spoken, charges only after a clear "yes" to the
 * exact amount and card).
 */
declare(strict_types=1);

namespace App;

final class Ivr
{
    /* ---------------------------------------------------------------- */
    /* Entry / callback handling                                         */
    /* ---------------------------------------------------------------- */

    /** Entry point handler for index.php / signup.php / customer.php. */
    public static function runEntry(string $entry, array $request): string
    {
        if (!self::secretOk($request)) {
            self::deny();
            return Xml::send(Xml::say('Access denied.'));
        }

        $state = CallState::start($entry, $request);
        return self::dispatch($state, Input::none());
    }

    /** Gather callback handler for step.php. */
    public static function handleStep(array $request): string
    {
        if (!self::secretOk($request)) {
            self::deny();
            return Xml::send(Xml::say('Access denied.'));
        }

        $state = CallState::resume($request);
        if ($state === null) {
            return Xml::send(Xml::say(Config::script('goodbye', ['company' => self::company()])) . "\n" . Xml::hangup());
        }

        // The action URL is authoritative about where the input goes.
        if (isset($request['flow']) && is_string($request['flow'])) {
            $state['flow'] = $request['flow'];
        }
        if (isset($request['step']) && is_string($request['step'])) {
            $state['step'] = $request['step'];
        }

        return self::dispatch($state, Input::fromRequest($request));
    }

    /** Run a flow for the current state/input and persist the state. */
    public static function dispatch(array &$state, Input $input): string
    {
        $inner = Router::dispatch($state, $input);
        CallState::save($state);
        return Xml::send($inner);
    }

    /** Jump to another flow/step inside the current HTTP response. */
    public static function jump(array &$state, string $flow, string $step, ?Input $input = null): string
    {
        $state['flow'] = $flow;
        $state['step'] = $step;
        return Router::dispatch($state, $input ?? Input::none());
    }

    /* ---------------------------------------------------------------- */
    /* Shared building blocks for flows                                  */
    /* ---------------------------------------------------------------- */

    public static function company(): string
    {
        return (string)Config::get('ivr.company_name', 'Dee Voch');
    }

    /** Action URL for a step, carrying the call session id. */
    public static function actionUrl(array $state, string $flow, string $step): string
    {
        $base = rtrim((string)Config::get('ivr.action_base', ''), '/');
        $script = $base === '' ? 'step.php' : $base . '/step.php';
        return sprintf('%s?flow=%s&step=%s&sid=%s', $script, rawurlencode($flow), rawurlencode($step), rawurlencode((string)$state['sid']));
    }

    /** <Say> with the configured default voice/language. */
    public static function say(string $text, array $attrs = []): string
    {
        $attrs += [
            'voice' => (string)Config::get('ivr.voice', 'female'),
            'language' => (string)Config::get('ivr.language', 'en-US'),
        ];
        return Xml::say($text, $attrs);
    }

    /** <Say> that posts control back to an action URL after playing. */
    public static function sayTo(string $text, string $actionUrl): string
    {
        return self::say($text, ['action' => $actionUrl]);
    }

    /**
     * Transfer control to another step immediately, inside the current
     * response. The target handler runs with no input (it re-prompts).
     * This avoids bare Gather/Say round trips that can leave callers in
     * silence on some switches.
     */
    public static function goto(array &$state, string $flow, string $step): string
    {
        $state['flow'] = $flow;
        $state['step'] = $step;
        return Router::dispatch($state, Input::none());
    }

    /**
     * Gather with the prompt and a short cue.
     *
     * Placement of the prompt <Say> is configurable (ivr.say_inside_gather):
     * true nests both lines inside the <Gather> (classic NetSapiens form);
     * false speaks the prompt first and opens the gather with only the cue.
     */
    public static function gatherPrompt(array $state, string $flow, string $step, array $gatherAttrs, string $prompt): string
    {
        $attrs = array_merge([
            'action' => self::actionUrl($state, $flow, $step),
        ], $gatherAttrs);

        // Short cue after the prompt: a quiet moment where a press or a
        // few words land cleanly.
        $cue = ((string)($gatherAttrs['numDigits'] ?? '')) === '1'
            ? 'Please press a key now.'
            : 'Please go ahead.';

        if (Config::get('ivr.say_inside_gather', true)) {
            return Xml::gather($attrs, self::say($prompt . ' ' . $cue));
        }
        return self::say($prompt . ' ' . $cue) . "\n" . Xml::gather($attrs);
    }

    /** A single-key menu gather. */
    public static function menuGather(array $state, string $flow, string $step, string $prompt): string
    {
        return self::gatherPrompt($state, $flow, $step, [
            'numDigits' => '1',
            'timeout' => '20',
            'digitEndTimeout' => '2',
        ], $prompt);
    }

    /**
     * Retry bookkeeping: returns true when the caller may try again,
     * false after the retry budget is used up.
     */
    public static function canRetry(array &$state, string $key): bool
    {
        $max = (int)Config::get('ivr.max_retries', 3);
        $used = (int)($state['retries'][$key] ?? 0);
        if ($used >= $max) {
            return false;
        }
        $state['retries'][$key] = $used + 1;
        return true;
    }

    public static function clearRetry(array &$state, string $key): void
    {
        unset($state['retries'][$key]);
    }

    /** End the call after too many bad inputs. */
    public static function giveUp(array $state): string
    {
        self::closeSessionQuietly($state);
        return self::say(Config::script('too_many_retries')) . "\n" . Xml::hangup();
    }

    /**
     * Transfer the caller to the office (ivr.office_transfer), saying an
     * optional lead-in line first. Used for callers who cannot be verified
     * for an existing account: they reach a person instead of being hung
     * up on. Falls back to a polite goodbye only when no office number is
     * configured.
     */
    public static function transferToOffice(array $state, ?string $extraSay = null): string
    {
        $office = trim((string)Config::get('ivr.office_transfer', ''));
        if ($office === '') {
            return self::endCall($state, $extraSay);
        }
        $out = '';
        if ($extraSay !== null && trim($extraSay) !== '') {
            $out .= self::say($extraSay) . "\n";
        }
        $out .= self::say(Config::script('transfer_office')) . "\n";
        $out .= Xml::forward($office);
        return $out;
    }

    /** Standard goodbye + hangup, closing any API session first. */
    public static function endCall(array $state, ?string $extraSay = null): string
    {
        self::closeSessionQuietly($state);
        $out = '';
        if ($extraSay !== null && $extraSay !== '') {
            $out .= self::say($extraSay) . "\n";
        }
        $out .= self::say(Config::script('goodbye', ['company' => self::company()])) . "\n";
        $out .= Xml::hangup();
        return $out;
    }

    /** "One moment please" + wait, then retry the same step. */
    public static function rateLimitedRetry(array $state, string $flow, string $step): string
    {
        $url = self::actionUrl($state, $flow, $step);
        return Xml::wait(3) . "\n" . self::sayTo(Config::script('rate_limited'), $url);
    }

    /** Speakable version of an API error, or a generic line. */
    public static function errorSpeech(array $error, string $fallback = ''): string
    {
        $message = trim((string)($error['message'] ?? ''));
        if ($message !== '') {
            return $message;
        }
        return $fallback !== '' ? $fallback : Config::script('system_trouble');
    }

    /** Collect the Dee Voch client for this call's session. */
    public static function client(array &$state): DeeVochClient
    {
        $client = new DeeVochClient();
        $token = $state['dv_session'] ?? null;
        if (is_string($token) && $token !== '') {
            $client->setSessionToken($token);
        }
        return $client;
    }

    /**
     * Charge confirmation prompt: the caller must hear the exact amount
     * and the card (type + last four only) before pressing 1.
     */
    public static function chargeConfirmPrompt(float|int|string $amount, string $cardSpeech, string $currency = 'USD'): string
    {
        return Config::script('confirm_charge', [
            'amount' => Format::moneySpeech($amount, $currency),
            'card' => $cardSpeech,
        ]);
    }

    /* ---------------------------------------------------------------- */
    /* Internals                                                         */
    /* ---------------------------------------------------------------- */

    private static function closeSessionQuietly(array $state): void
    {
        $token = $state['dv_session'] ?? null;
        if (!is_string($token) || $token === '') {
            return;
        }
        try {
            $client = new DeeVochClient();
            $client->setSessionToken($token);
            $client->closeSession();
            Log::info('session closed');
        } catch (\Throwable) {
            // Never let cleanup break the goodbye.
        }
    }

    private static function secretOk(array $request): bool
    {
        $secret = (string)Config::get('ivr.url_secret', '');
        if ($secret === '') {
            return true;
        }
        $provided = (string)($request['key'] ?? '');
        return hash_equals($secret, $provided);
    }

    private static function deny(): void
    {
        if (!headers_sent()) {
            http_response_code(403);
        }
        Log::warn('rejected request: bad or missing url secret');
    }
}
