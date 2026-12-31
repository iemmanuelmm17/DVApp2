<?php
/**
 * Configuration: runtime settings (config/settings.json) merged over
 * built-in defaults. The admin web portal edits this file.
 */
declare(strict_types=1);

namespace App;

final class Config
{
    /** App version shown in the admin portal and README. */
    public const VERSION = '1.2.0';

    /** Verification code channels (ivr.verify_channel, portal Settings). */
    public const VERIFY_EMAIL = 'email';
    public const VERIFY_SMS = 'sms';

    /**
     * Default gather input mode per script: 'dtmf' (keypad - the
     * attribute is omitted since that is the switch default), 'speech',
     * or 'both' (input="dtmf speech"). Scripts not listed default to
     * 'dtmf'; the portal Scripts tab exposes a dropdown per script.
     */
    public const DEFAULT_SCRIPT_INPUT = [
        'verify_ask_phone' => 'dtmf',
        'ask_zip' => 'both',
        'zip_not_served' => 'both',
        'ask_name' => 'both',
        'ask_street' => 'both',
        'ask_apt' => 'both',
        'ask_promo' => 'both',
        'ask_card_length' => 'dtmf',
        'ask_card_number' => 'dtmf',
        'ask_card_expiry' => 'dtmf',
        'ask_card_cvv_size' => 'dtmf',
        'ask_card_cvv' => 'dtmf',
        'ask_card_zip' => 'dtmf',
    ];

    /** Default spoken prompts ("scripts"). Editable in the portal. */
    public const DEFAULT_SCRIPTS = [
        'welcome' => 'Thank you for calling {company}.',
        'opt_account' => 'For your existing account, press 1.',
        'opt_signup' => 'To sign up for a new subscription, press 2.',
        'opt_quotes' => 'For prices and quotes, press 3.',
        'opt_promos' => 'To check a promotion code, press 4.',
        'opt_terms' => 'For terms and conditions, press 5.',
        'opt_office' => 'To speak to the office, press 9.',
        'opt_repeat' => 'To hear these options again, press 0.',
        'opt_review' => 'To review your subscriptions, press 1.',
        'opt_address' => 'To change a delivery address, press 2.',
        'opt_autorenew' => 'To turn automatic renewal on or off, press 3.',
        'opt_changecard' => 'To change the card on a subscription, press 4.',
        'opt_renew' => 'To renew a subscription that has ended, press 5.',
        'opt_cards' => 'To manage your saved cards, press 6.',
        'opt_newsub' => 'To order a new subscription, press 7.',
        'opt_terms_account' => 'For terms and conditions, press 8.',
        'opt_endcall' => 'To end the call, press 9.',
        'goodbye' => 'Thank you for calling {company}. Goodbye.',
        'invalid_input' => 'Sorry, I did not get that.',
        'too_many_retries' => 'We are having trouble understanding. Please try again later. Goodbye.',
        'not_available' => 'That option is not available right now.',
        'rate_limited' => 'One moment please.',
        'system_trouble' => 'We are having trouble reaching the office right now. Please try again in a few minutes. Goodbye.',
        'transfer_office' => 'One moment please, I will transfer you to the office.',
        'verify_intro' => 'To keep your account safe, I need to verify who is calling.',
        'verify_lookup_found' => 'I found an account for this phone number.',
        'verify_lookup_none' => 'I could not find an account for this phone number.',
        'verify_ask_phone' => 'Please say or enter the phone number on the account. Enter it as ten digits.',
        'verify_sending_sms' => 'I will send a six digit code to the phone number on file by text message.',
        'verify_sending_email' => 'I will send a six digit code to the email address on file.',
        'verify_sending_email_fallback' => 'The text message did not go through, so I will send a six digit code to the email address on file instead.',
        'verify_sms_enter' => 'When the text arrives, press 1 to enter the code.',
        'verify_sms_email_option' => 'If the text does not arrive, or this phone cannot receive texts, press 2 and I will send the code by email instead.',
        'verify_sms_office_option' => 'Press 9 to speak to the office.',
        'verify_no_email' => 'I do not have an email address on file for this account, so I cannot send a code by email.',
        'verify_could_not' => 'I could not verify who is calling.',
        'verify_code_prompt' => 'Please enter the six digit code we sent you.',
        'verify_code_wrong' => 'That code is not correct.',
        'verify_code_expired' => 'That code has expired. I will send you a new one.',
        'verify_pick_person' => 'There is more than one person on this phone number. {people} Say the number of the person calling.',
        'verify_done' => 'Thank you. You are verified.',
        'account_menu' => 'To review your subscriptions, press 1. To change a delivery address, press 2. To turn automatic renewal on or off, press 3. To change the card on a subscription, press 4. To renew a subscription that has ended, press 5. To manage your saved cards, press 6. To order a new subscription, press 7. For terms and conditions, press 8. To end the call, press 9.',
        'pick_subscription' => 'Which subscription? {list}',
        'ask_zip' => 'Please say the five digit zip code.',
        'zip_not_served' => 'We\'re sorry, we don\'t deliver to that zip code.',
        'ask_name' => 'Please say your name.',
        'ask_street' => 'Please say the street address, including the house number.',
        'ask_apt' => 'Please say the apartment or suite, or say skip if there is none.',
        'ask_promo' => 'If you have a promotion code, say it now, or say skip.',
        'ask_card_length' => 'Most cards have 16 digits. Enter the number of digits on your card as two digits, from 13 to 19.',
        'ask_card_number' => 'Please enter the {part} digits of your card number.',
        'ask_card_expiry' => 'Please enter the expiration as two digit month and two digit year, for example zero nine twenty nine.',
        'ask_card_cvv_size' => 'If your security code has three digits, press 3. If it has four digits, press 4.',
        'ask_card_cvv' => 'Please enter the security code from the back of the card.',
        'ask_card_zip' => 'Please say the billing zip code for the card.',
        'confirm_charge' => 'To confirm, press 1 to charge {amount} to your {card}. Press 2 to cancel.',
        'quote_total' => 'Your total today is {amount}.',
        'signup_done' => 'Thank you. Your subscription number is {subid}. It starts on {start}.',
        'renew_done' => 'Your subscription is renewed and now ends on {end}.',
        'address_saved' => 'Your new delivery address is saved.',
        'auto_renew_on' => 'Automatic renewal is now on.',
        'auto_renew_off' => 'Automatic renewal is now off.',
        'card_saved' => 'Your card is saved.',
        'card_on_subscription' => 'Your subscription will now be paid with your {card}.',
        'card_declined' => 'The card was declined.',
        'terms_intro' => 'Here are the terms and conditions.',
        'zip_confirm_city' => 'That zip code is in {city}, {state}.',
        'charge_never_completed' => 'I could not confirm that the payment went through. To be safe, please do not try again now. The office has been alerted and will finish the order.',
    ];

    /** Built-in defaults for the whole settings file. */
    public const DEFAULTS = [
        'api' => [
            'base_url' => 'https://dev.deevoch.com/api/phone/v1',
            'api_key' => '',
            'timeout_seconds' => 20,
        ],
        'ivr' => [
            'company_name' => 'Dee Voch',
            'voice' => 'female',
            'language' => 'en-US',
            'office_transfer' => '',
            // Verification code channel (portal: Settings > Verification codes).
            // 'email' (default - use on live until the new texting service is
            // approved for verification codes): codes go to the email address
            // on file only. 'sms': a text code is sent first, the caller is
            // told it is coming by text and offered an email code if it does
            // not arrive (landlines cannot receive texts); a failed text
            // falls back to email automatically. Flip this one setting when
            // text codes go live - no code or API change is needed.
            'verify_channel' => 'email',
            'caller_id_sessions' => false,
            'url_secret' => '',
            'action_base' => '',
            'max_retries' => 3,
            // Off by default: speech transcripts contain names and
            // addresses (PII). Turning this on writes them to var/logs
            // for troubleshooting; card data is always redacted.
            'log_speech' => false,
            // Off by default: card-step troubleshooting metadata (digit
            // counts, brand, last four, validity) in var/logs. Never the
            // card number or security code values themselves.
            'log_card_debug' => false,
            // true: every prompt/retry <Say> before a <Gather> is folded
            // inside the gather, so input is collected while the prompt
            // speaks (digits pressed during it are not lost). false: the
            // Says are spoken before the gather opens.
            'say_inside_gather' => true,
        ],
        'zip_lookup' => [
            'url' => 'https://api.zippopotam.us/us/{zip}',
        ],
        'features' => [
            'verification' => 'on',
            'renewal' => 'on',
            'add_subscription' => 'on',
            'update_subscription' => 'on',
            'add_card' => 'on',
            'update_card' => 'on',
            'auto_renew' => 'on',
            'quotes' => 'on',
            'promos' => 'on',
            'update_address' => 'on',
            'signup' => 'on',
            'terms' => 'on',
            'zip_lookup' => 'on',
        ],
        'admin' => [
            'username' => 'admin',
            // Hash of the initial password "changeme" - portal warns until changed.
            'password_hash' => '$2y$12$rIFgU4CJ0.b31W6EoIKSS.qaD7.G.SKH9zwhX0hOtMd1HcuU55xV6',
        ],
    ];

    /** Human-readable labels for the feature dropdowns in the portal. */
    public const FEATURE_LABELS = [
        'verification' => 'Caller verification (codes by email or text - see Settings)',
        'renewal' => 'Subscription renewal',
        'add_subscription' => 'Add subscriptions (order new ones)',
        'update_subscription' => 'Update subscriptions (review and manage)',
        'add_card' => 'Add saved cards',
        'update_card' => 'Update cards (change card on subscription, remove saved cards)',
        'auto_renew' => 'Auto-renew on and off',
        'quotes' => 'Price quotes',
        'promos' => 'Promotion codes',
        'update_address' => 'Update delivery address',
        'signup' => 'Sign up new customer',
        'terms' => 'Read terms and conditions',
        'zip_lookup' => 'ZIP lookup (zippopotam.us city confirmation)',
    ];

    private static array $settings = [];
    private static bool $loaded = false;

    public static function boot(): void
    {
        self::load();
    }

    public static function load(bool $reload = false): void
    {
        if (self::$loaded && !$reload) {
            return;
        }
        $file = [];
        if (is_file(DVAPP_CONFIG_FILE)) {
            $raw = file_get_contents(DVAPP_CONFIG_FILE);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $file = $decoded;
            }
        }
        self::$settings = self::merge(self::DEFAULTS, $file);
        self::$loaded = true;
    }

    private static function merge(array $defaults, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($defaults[$key]) && is_array($defaults[$key]) && !array_is_list($value)) {
                $defaults[$key] = self::merge($defaults[$key], $value);
            } else {
                $defaults[$key] = $value;
            }
        }
        return $defaults;
    }

    /** Dot-notation getter: Config::get('api.base_url'). */
    public static function get(string $key, mixed $default = null): mixed
    {
        self::load();
        $node = self::$settings;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        return $node;
    }

    /** Dot-notation setter (in memory; call save() to persist). */
    public static function set(string $key, mixed $value): void
    {
        self::load();
        $parts = explode('.', $key);
        $node = &self::$settings;
        foreach ($parts as $i => $part) {
            if ($i === count($parts) - 1) {
                $node[$part] = $value;
                break;
            }
            if (!isset($node[$part]) || !is_array($node[$part])) {
                $node[$part] = [];
            }
            $node = &$node[$part];
        }
    }

    /** Feature flag: true when the portal dropdown is "on". */
    public static function feature(string $name): bool
    {
        return self::get('features.' . $name, 'off') === 'on';
    }

    /**
     * Verification code channel: 'email' (email codes only) or 'sms'
     * (text first, email offered/fallback). Anything unrecognised falls
     * back to 'email' - the safe live default while text codes are not
     * yet approved.
     */
    public static function verifyChannel(): string
    {
        $channel = strtolower(trim((string)self::get('ivr.verify_channel', self::VERIFY_EMAIL)));
        return in_array($channel, [self::VERIFY_EMAIL, self::VERIFY_SMS], true)
            ? $channel
            : self::VERIFY_EMAIL;
    }

    /** Spoken script text with {placeholder} substitution. */
    public static function script(string $key, array $replace = []): string
    {
        $text = self::get('scripts.' . $key);
        if (!is_string($text) || $text === '') {
            $text = self::DEFAULT_SCRIPTS[$key] ?? $key;
        }
        foreach ($replace as $name => $value) {
            $text = str_replace('{' . $name . '}', (string)$value, $text);
        }
        return $text;
    }

    /** Gather input mode for one script: 'dtmf', 'speech', or 'both'. */
    public static function scriptInputMode(string $key): string
    {
        $map = (array)self::get('script_input', []);
        $mode = (string)($map[$key] ?? '');
        if ($mode === '') {
            $mode = (string)(self::DEFAULT_SCRIPT_INPUT[$key] ?? 'dtmf');
        }
        return in_array($mode, ['dtmf', 'speech', 'both'], true) ? $mode : 'dtmf';
    }

    /** The <Gather input="..."> value for a script ('' = omit; keypad is the switch default). */
    public static function gatherInput(string $key): string
    {
        return match (self::scriptInputMode($key)) {
            'both' => 'dtmf speech',
            'speech' => 'speech',
            default => '',
        };
    }

    /** Whether the admin password is still the initial one. */
    public static function usingDefaultAdminPassword(): bool
    {
        $hash = (string)self::get('admin.password_hash', '');
        return $hash !== '' && password_verify('changeme', $hash);
    }

    /**
     * Persist settings atomically (Windows-safe: unlink + rename fallback).
     */
    public static function save(): bool
    {
        self::load();
        $dir = dirname(DVAPP_CONFIG_FILE);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $json = json_encode(self::$settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }
        $tmp = DVAPP_CONFIG_FILE . '.tmp';
        if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            return false;
        }
        if (!@rename($tmp, DVAPP_CONFIG_FILE)) {
            // Windows: rename cannot overwrite.
            @unlink(DVAPP_CONFIG_FILE);
            if (!@rename($tmp, DVAPP_CONFIG_FILE)) {
                return false;
            }
        }
        return true;
    }

    /** Full settings array (portal). */
    public static function all(): array
    {
        self::load();
        return self::$settings;
    }

    /** Replace a whole top-level section (portal). */
    public static function replaceSection(string $section, array $value): void
    {
        self::set($section, $value);
    }
}
