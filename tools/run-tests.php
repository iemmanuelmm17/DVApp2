<?php
/**
 * End-to-end IVR flow tests against the in-process mock API.
 *
 * Run:  php tools/run-tests.php
 *
 * Exercises the real entry points and flows (no web server needed):
 * menus, speech input for ZIP/name/street/promo, DTMF everywhere else,
 * verification, address change, auto-renew, cards, renewal with a
 * declined card, signup, quotes, promos, terms, feature gating and the
 * card-data safety rules.
 */
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/MockApi.php';
require __DIR__ . '/simlib.php';

use App\Config;
use App\Http;
use App\Ivr;
use App\Mock\MockApi;

/* ------------------------------------------------------------------ */
/* Test transport: Dee Voch API -> MockApi, zippopotam -> stub          */
/* ------------------------------------------------------------------ */

MockApi::$persist = false;
MockApi::reset();

// Clean slate: remove call state and logs from earlier runs so the safety
// checks only look at what this run produces.
array_map('unlink', glob(DVAPP_VAR . '/state/*.json') ?: []);
array_map('unlink', glob(DVAPP_VAR . '/logs/*.log') ?: []);

Http::setTransport(static function (string $method, string $url, array $headers, ?string $body, int $timeout): array {
    if (str_contains($url, 'zippopotam')) {
        preg_match('#(\d{5})#', $url, $m);
        $zone = MockApi::zones($m[1] ?? '');
        if ($zone['status'] === 200) {
            $json = ['places' => [[
                'place name' => $zone['json']['data']['city'],
                'state' => $zone['json']['data']['state'],
            ]]];
            return ['status' => 200, 'body' => json_encode($json), 'error' => null, 'timed_out' => false];
        }
        return ['status' => 404, 'body' => '{"error":"not found"}', 'error' => null, 'timed_out' => false];
    }
    $response = MockApi::http($method, $url, $body, $headers);
    return [
        'status' => $response['status'],
        'body' => json_encode($response['json'], JSON_UNESCAPED_SLASHES),
        'error' => null,
        'timed_out' => false,
    ];
});

/* ------------------------------------------------------------------ */
/* Harness                                                             */
/* ------------------------------------------------------------------ */

$GLOBALS['__pass'] = 0;
$GLOBALS['__fail'] = 0;

function ok(bool $cond, string $label, string $extra = ''): void
{
    if ($cond) {
        $GLOBALS['__pass']++;
        echo "  ok  {$label}\n";
    } else {
        $GLOBALS['__fail']++;
        echo "  FAIL {$label}\n";
        if ($extra !== '') {
            echo '       ' . substr(preg_replace('/\s+/', ' ', $extra) ?? '', 0, 220) . "\n";
        }
    }
}

function entry(string $name, array $params = []): string
{
    return Ivr::runEntry($name, $params);
}

function step(array $next, ?string $digits = null, ?string $speech = null): string
{
    $request = [
        'flow' => $next['flow'],
        'step' => $next['step'],
        'sid' => $next['sid'],
    ];
    if ($digits !== null) {
        $request['Digits'] = $digits;
    }
    if ($speech !== null) {
        $request['SpeechResult'] = $speech;
    }
    return Ivr::handleStep($request);
}

function scenario(string $title): void
{
    echo "\n== {$title} ==\n";
}

/* ------------------------------------------------------------------ */
/* S1: main menu -> quotes / promos / terms                             */
/* ------------------------------------------------------------------ */

scenario('Main menu, quotes, promos, terms');

$xml = entry('index', ['NmsAni' => '17185550199', 'NmsDnis' => '18005551234', 'OrigCallID' => 'call-1']);
ok(str_contains(sim_texts($xml), 'Thank you for calling'), 'welcome plays', sim_texts($xml));
ok(str_contains($xml, 'input="dtmf"'), 'menu uses DTMF');

$next = sim_next($xml);
$xml = step($next, '3'); // quotes
ok(str_contains(sim_texts($xml), 'say the five digit zip code') || str_contains($xml, 'q_zip'), 'quote flow asks for ZIP (speech)', sim_texts($xml));
ok(str_contains($xml, 'input="speech"'), 'ZIP collected by speech');

$next = sim_next($xml);
$xml = step($next, null, 'one one two one nine');
$texts = sim_texts($xml);
ok(str_contains($texts, 'Boro Park'), 'zone name spoken', $texts);
ok(str_contains($texts, '6 Months'), 'plans listed', $texts);
ok(str_contains($texts, 'dollars'), 'prices in words', $texts);
ok(str_contains($texts, 'Brooklyn'), 'zippopotam city confirmation spoken', $texts);

$next = sim_next($xml);
$xml = step($next, '2'); // promo check
ok(str_contains($xml, 'p_code'), 'promo flow starts');
$next = sim_next($xml);
$xml = step($next, null, 'chanukah twenty six');
$next = sim_next($xml);
$xml = step($next, null, '11219');
$texts = sim_texts($xml);
ok(str_contains($texts, '20 percent off'), 'promo discount spoken', $texts);
ok(str_contains($texts, 'December 22, 2026'), 'promo end date spoken', $texts);
ok(sim_next($xml) !== null && sim_next($xml)['step'] === 'menu', 'returns to main menu');

$next = sim_next($xml);
$xml = step($next, '5'); // terms
$texts = sim_texts($xml);
ok(str_contains($texts, 'terms and conditions'), 'terms intro', $texts);
ok(str_contains($texts, 'cannot be canceled'), 'terms text read', $texts);
ok(sim_next($xml) !== null && sim_next($xml)['step'] === 'menu', 'terms returns to menu');

/* ------------------------------------------------------------------ */
/* S2: full signup with card                                           */
/* ------------------------------------------------------------------ */

scenario('New customer signup (full)');

$xml = entry('signup', ['NmsAni' => '13475550123', 'OrigCallID' => 'call-2']);
ok(str_contains($xml, 's_phone'), 'signup asks for phone first');
$next = sim_next($xml);
$xml = step($next, '3475550123');
ok(str_contains($xml, 's_zip'), 'then asks for ZIP (speech)');
ok(str_contains($xml, 'input="speech"'), 'ZIP by speech');

$next = sim_next($xml);
$xml = step($next, null, 'the zip is 1 1 2 1 9');
$texts = sim_texts($xml);
ok(str_contains($texts, 'Boro Park'), 'zip resolved from speech words', $texts);
ok(str_contains($texts, '1 Year'), 'plans offered', $texts);

$next = sim_next($xml);
$xml = step($next, '2'); // 1 Year plan
ok(str_contains($xml, 's_start_week'), 'asks start week');
$next = sim_next($xml);
$xml = step($next, '1'); // first start week
ok(str_contains($xml, 's_ar'), 'asks auto-renew');
$next = sim_next($xml);
$xml = step($next, '1'); // auto-renew on
ok(str_contains($xml, 's_name'), 'asks name (speech)');

$next = sim_next($xml);
$xml = step($next, null, 'yossi testman');
$next = sim_next($xml);
$xml = step($next, null, 'twelve fifty fiftieth street');
ok(str_contains($xml, 's_apt'), 'then apartment (speech)');

$next = sim_next($xml);
$xml = step($next, null, 'apartment three');
ok(str_contains($xml, 's_promo'), 'then promo (speech)');
$next = sim_next($xml);
$xml = step($next, null, 'skip');

$texts = sim_texts($xml);
ok(str_contains($texts, '399 dollars') || str_contains($texts, 'total'), 'quote total spoken', $texts);
ok(str_contains($xml, 's_card_num'), 'asks card number via DTMF');

$next = sim_next($xml);
$xml = step($next, '4111111111111111');
$next = sim_next($xml);
$xml = step($next, '1229');
$next = sim_next($xml);
$xml = step($next, '123');
$next = sim_next($xml);
$xml = step($next, null, '1 1 2 1 9');

$texts = sim_texts($xml);
ok(str_contains($texts, '399 dollars'), 'confirm names exact amount', $texts);
ok(str_contains($texts, 'Visa card ending 1 1 1 1'), 'confirm names card last four only', $texts);
ok(!preg_match('/1111111111111111/', $texts), 'full card number never spoken');
ok(str_contains($xml, 's_confirm'), 'waits for clear yes');

$next = sim_next($xml);
$xml = step($next, '1'); // YES
$texts = sim_texts($xml);
ok(str_contains($texts, 'subscription number'), 'signup success reads subscription number', $texts);
ok(str_contains($texts, 'starts on'), 'and start date', $texts);
ok(str_contains($xml, 's_done'), 'offers account menu');

/* ------------------------------------------------------------------ */
/* S3: signup with an existing phone routes to verification            */
/* ------------------------------------------------------------------ */

scenario('Signup with existing phone routes to verification');

$xml = entry('signup', ['NmsAni' => '19995551234', 'OrigCallID' => 'call-3']);
$next = sim_next($xml);
$xml = step($next, '7185550199');
$texts = sim_texts($xml);
ok(str_contains($texts, 'already has an account'), 'explains the account exists', $texts);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_send', 'verification flow starts (sends code)');

/* ------------------------------------------------------------------ */
/* S4: customer verification + review                                  */
/* ------------------------------------------------------------------ */

scenario('Customer verification (family phone) + review');

$xml = entry('customer', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-4']);
$texts = sim_texts($xml);
ok(str_contains($texts, 'found an account'), 'caller id lookup found', $texts);
$next = sim_next($xml);
ok($next['step'] === 'v_send', 'verification send step (SMS first)');

$xml = step($next); // v_send: sends the code, gathers it
$texts = sim_texts($xml);
ok(str_contains($texts, 'text message'), 'SMS prioritized', $texts);
ok(str_contains($texts, '0199'), 'masked number shown', $texts);
$next = sim_next($xml);
ok($next['step'] === 'v_code', 'code gather shown');

$xml = step($next, '123456');
$texts = sim_texts($xml);
ok(str_contains($texts, 'Yossi Klein') && str_contains($texts, 'Rivky Klein'), 'both family members listed (post-verification)', $texts);
ok(str_contains($xml, 'v_pick'), 'asks which person');

$next = sim_next($xml);
$xml = step($next, '1'); // Yossi
$next = sim_next($xml);
ok($next['step'] === 'c_menu', 'landed on account menu');

$xml = step($next, '1'); // review subscriptions
$texts = sim_texts($xml);
ok(str_contains($texts, '1 Year plan'), 'subscription summary spoken', $texts);
ok(str_contains($texts, 'Monsey'), 'delivery address spoken (verified caller)', $texts);
ok(str_contains($texts, 'Mastercard card ending 4 8 6 1'), 'card last four only', $texts);

$next = sim_next($xml);
ok($next['step'] === 'c_menu', 'back to menu');

/* ------------------------------------------------------------------ */
/* S5: change delivery address                                         */
/* ------------------------------------------------------------------ */

scenario('Change delivery address');

$xml = step($next, '2'); // address
ok(str_contains($xml, 'c_pick'), 'asks which subscription first');
$next = sim_next($xml);
$xml = step($next, '1'); // the active subscription
ok(str_contains($xml, 'c_addr_zip'), 'asks new ZIP (speech)');
$next = sim_next($xml);
$xml = step($next, null, '1 1 2 1 9');
$texts = sim_texts($xml);
ok(str_contains($texts, 'Brooklyn'), 'city confirmation', $texts);

$next = sim_next($xml);
$xml = step($next, null, 'twelve fifty fiftieth street');
$next = sim_next($xml);
$xml = step($next, null, 'apt three');
$texts = sim_texts($xml);
ok(str_contains($texts, '50th Street'), 'street normalised', $texts);
ok(str_contains($texts, 'Apartment 3'), 'unit normalised', $texts);
ok(str_contains($texts, 'Brooklyn'), 'city from zip lookup', $texts);
ok(str_contains($xml, 'c_addr_confirm'), 'confirms before saving');

$next = sim_next($xml);
$xml = step($next, '1');
$texts = sim_texts($xml);
ok(str_contains($texts, 'saved'), 'address saved', $texts);
ok(str_contains($texts, 'cutoff') || stripos($texts, 'delivery area') !== false, 'API warnings read to caller', $texts);
$next = sim_next($xml);
ok($next['step'] === 'c_menu', 'back to menu');

/* ------------------------------------------------------------------ */
/* S6: auto-renew off                                                  */
/* ------------------------------------------------------------------ */

scenario('Auto-renew off');

$xml = step($next, '3'); // auto-renew
$next = sim_next($xml);
$xml = step($next, '1'); // the active subscription
ok(str_contains($xml, 'c_ar_choose'), 'asks auto-renew choice');
$next = sim_next($xml);
$xml = step($next, '2');
$texts = sim_texts($xml);
ok(str_contains($texts, 'Automatic renewal is now off'), 'auto-renew turned off', $texts);
$next = sim_next($xml);
ok($next['step'] === 'c_menu', 'back to menu');

/* ------------------------------------------------------------------ */
/* S7: renewal: declined card -> new card -> renewed                    */
/* ------------------------------------------------------------------ */

scenario('Renew ended subscription (declined card, then new card)');

$xml = step($next, '5'); // renew
ok(str_contains($xml, 'c_pick'), 'picks a subscription');
$next = sim_next($xml);
$xml = step($next, '1'); // the ended subscription (235808, only candidate)
$texts = sim_texts($xml);
ok(str_contains($texts, '399 dollars'), 'renewal price spoken', $texts);
ok(stripos($texts, 'expired') !== false, 'expired-card warning read', $texts);
ok(str_contains($xml, 'c_ren_cardask'), 'offers a new card first');

$next = sim_next($xml);
$xml = step($next, '2'); // try the card on file
$next = sim_next($xml);
ok($next['step'] === 'c_ren_ar', 'auto-renew question');
$xml = step($next, '2');
$texts = sim_texts($xml);
ok(str_contains($texts, '399 dollars'), 'exact amount in confirm', $texts);
ok(str_contains($texts, 'American Express card ending 1 0 0 1'), 'card named in confirm', $texts);

$next = sim_next($xml);
$xml = step($next, '1'); // yes -> declined
$texts = sim_texts($xml);
ok(str_contains($texts, 'declined'), 'declined message', $texts);
ok(str_contains($xml, 'c_ren_cardask'), 'offers another card');

$next = sim_next($xml);
$xml = step($next, '1'); // new card
$next = sim_next($xml);
$xml = step($next, '4111111111111111');
$next = sim_next($xml);
$xml = step($next, '1229');
$next = sim_next($xml);
$xml = step($next, '123');
$next = sim_next($xml);
$xml = step($next, null, '1 0 9 5 2');
$texts = sim_texts($xml);
ok(str_contains($texts, 'Visa card ending 1 1 1 1'), 'new card confirmed on subscription', $texts);
ok(str_contains($xml, 'c_ren_quote'), 'returns to renewal quote');

$next = sim_next($xml);
$xml = step($next); // goto c_ren_quote -> re-read the quote
$texts = sim_texts($xml);
ok(str_contains($texts, '399 dollars'), 'quote re-read', $texts);
$next2 = sim_next($xml);
ok($next2['step'] === 'c_ren_ar', 'auto-renew question again');
$xml = step($next2, '1'); // auto-renew on
$next = sim_next($xml);
$xml = step($next, '1'); // confirm charge
$texts = sim_texts($xml);
ok(str_contains($texts, 'renewed'), 'renewal success', $texts);
ok(stripos($texts, 'ends on') !== false, 'new end date read', $texts);
$next = sim_next($xml);
ok($next['step'] === 'c_menu', 'back to menu');

/* ------------------------------------------------------------------ */
/* S8: saved cards add + delete                                        */
/* ------------------------------------------------------------------ */

scenario('Saved cards: add and remove');

$xml = step($next, '6'); // cards menu
$next = sim_next($xml);
$xml = step($next, '2'); // add
$next = sim_next($xml);
$xml = step($next, '4111111111111111');
$next = sim_next($xml);
$xml = step($next, '1229');
$next = sim_next($xml);
$xml = step($next, '123');
$next = sim_next($xml);
$xml = step($next, null, '1 0 9 5 2');
$texts = sim_texts($xml);
ok(stripos($texts, 'saved') !== false, 'card saved', $texts);

$next = sim_next($xml);
$xml = step($next, '3'); // remove
ok(str_contains($xml, 'c_cards_del'), 'card picker');
$next = sim_next($xml);
$xml = step($next, '2'); // remove a card that no subscription uses
$texts = sim_texts($xml);
ok(stripos($texts, 'removed') !== false, 'card removed', $texts);

/* ------------------------------------------------------------------ */
/* S9: feature gating                                                  */
/* ------------------------------------------------------------------ */

scenario('Feature gating');

Config::set('features.quotes', 'off');
$xml = entry('index', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-9']);
$texts = sim_texts($xml);
ok(!stripos($texts, 'prices and quotes'), 'disabled option hidden from menu', $texts);
$next = sim_next($xml);
$xml = step($next, '3'); // try it anyway
$texts = sim_texts($xml);
ok(stripos($texts, 'not available') !== false, 'disabled option replies not available', $texts);
$next = sim_next($xml);
ok($next['step'] === 'menu', 'back to main menu');
Config::set('features.quotes', 'on');

/* ------------------------------------------------------------------ */
/* S10: safety checks                                                  */
/* ------------------------------------------------------------------ */

scenario('Safety: card data never saved in the clear');

$leaked = false;
foreach (glob(DVAPP_VAR . '/state/*.json') ?: [] as $file) {
    $raw = (string)file_get_contents($file);
    if (str_contains($raw, '4111111111111111') || str_contains($raw, '"number"')) {
        $leaked = true;
    }
}
ok(!$leaked, 'no plaintext card number in call state files');

$logDir = DVAPP_VAR . '/logs';
$logLeak = false;
foreach (glob($logDir . '/*.log') ?: [] as $file) {
    $raw = (string)file_get_contents($file);
    if (preg_match('/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/', $raw)) {
        $logLeak = true;
    }
}
ok(!$logLeak, 'no card-like digit runs in logs');

scenario('Feature gating round 2 (terms)');
Config::set('features.terms', 'off');
$xml = entry('index', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-10']);
$next = sim_next($xml);
$xml = step($next, '5');
ok(stripos(sim_texts($xml), 'not available') !== false, 'terms gated when off', sim_texts($xml));
Config::set('features.terms', 'on');

/* ------------------------------------------------------------------ */

echo "\n----------------------------------------\n";
printf("Passed: %d   Failed: %d\n", $GLOBALS['__pass'], $GLOBALS['__fail']);
exit($GLOBALS['__fail'] === 0 ? 0 : 1);
