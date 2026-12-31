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
    $GLOBALS['__api'][] = $method . ' ' . $url;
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
    if ($next === null) {
        ok(false, 'internal: expected a next step but the call ended');
        echo "\n----------------------------------------\n";
        printf("Passed: %d   Failed: %d\n", $GLOBALS['__pass'], $GLOBALS['__fail']);
        exit(1);
    }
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

/** Answer the speech-value confirmation ("That's ..., is that correct?") with 1 = yes. */
function confirm_yes(string $xml): string
{
    return step(sim_next($xml), '1');
}

/* ------------------------------------------------------------------ */
/* S1: main menu -> quotes / promos / terms                             */
/* ------------------------------------------------------------------ */

scenario('Main menu, quotes, promos, terms');

$xml = entry('index', ['NmsAni' => '17185550199', 'NmsDnis' => '18005551234', 'OrigCallID' => 'call-1']);
ok(str_contains(sim_texts($xml), 'Thank you for calling'), 'welcome plays', sim_texts($xml));
ok(!str_contains($xml, 'input='), 'menu gather uses keypad (input omitted)');

$next = sim_next($xml);
$xml = step($next, '3'); // quotes
ok(str_contains(sim_texts($xml), 'say the five digit zip code') || str_contains($xml, 'q_zip'), 'quote flow asks for ZIP (speech)', sim_texts($xml));
ok(str_contains($xml, 'input="dtmf speech"'), 'ZIP collects keypad and speech');

$next = sim_next($xml);
$xml = step($next, null, 'one one two one nine');
$xml = confirm_yes($xml); // confirm the spoken ZIP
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
$xml = confirm_yes($xml); // confirm the spoken promo code
$next = sim_next($xml);
$xml = step($next, null, '11219');
$xml = confirm_yes($xml); // confirm the spoken ZIP
$texts = sim_texts($xml);
ok(str_contains($texts, '20 percent off'), 'promo discount spoken', $texts);
ok(str_contains($texts, 'December 22, 2026'), 'promo end date spoken', $texts);
ok(sim_next($xml) !== null && sim_next($xml)['step'] === 'q_menu', 'promo from a quote returns to the quote menu');

$next = sim_next($xml);
$xml = step($next, '9'); // leave the quote menu
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'menu', 'returns to main menu');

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
ok(str_contains($xml, 'input="dtmf speech"'), 'ZIP collects keypad and speech');

$next = sim_next($xml);
$xml = step($next, null, 'the zip is 1 1 2 1 9');
$xml = confirm_yes($xml); // confirm the spoken ZIP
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
$xml = confirm_yes($xml); // confirm the spoken name
$next = sim_next($xml);
$xml = step($next, null, 'twelve fifty fiftieth street');
$xml = confirm_yes($xml); // confirm the spoken street
ok(str_contains($xml, 's_apt'), 'then apartment (speech)');

$next = sim_next($xml);
$xml = step($next, null, 'apartment three');
$xml = confirm_yes($xml); // confirm the spoken apartment
ok(str_contains($xml, 's_promo'), 'then promo (speech)');
$next = sim_next($xml);
$xml = step($next, null, 'skip');

$texts = sim_texts($xml);
ok(str_contains($texts, '399 dollars') || str_contains($texts, 'total'), 'quote total spoken', $texts);
ok(str_contains($xml, 's_card_num'), 'asks card number via DTMF');

$next = sim_next($xml);
$xml = step($next, '16');
foreach (['4111', '1111', '1111', '1111'] as $i => $part) {
    $next = sim_next($xml);
    $xml = step($next, $part);
}
$next = sim_next($xml);
$xml = step($next, '1229');
$next = sim_next($xml);
$xml = step($next, '3');
$next = sim_next($xml);
$xml = step($next, '123');
$next = sim_next($xml);
$xml = step($next, '11219'); // billing ZIP by keypad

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

// Email codes are the live default (text codes pending approval).
Config::set('ivr.verify_channel', 'email');

$xml = entry('signup', ['NmsAni' => '19995551234', 'OrigCallID' => 'call-3']);
$next = sim_next($xml);
$xml = step($next, '7185550199');
$texts = sim_texts($xml);
ok(str_contains($texts, 'already has an account'), 'explains the account exists', $texts);
ok(str_contains($texts, 'email address on file'), 'email code is sent before it is asked for', $texts);
ok(!str_contains($texts, 'text message'), 'no text code while the channel setting is email', $texts);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_code', 'verification flow gathers the code');

/* ------------------------------------------------------------------ */
/* S4: customer verification + review                                  */
/* ------------------------------------------------------------------ */

scenario('Customer verification (family phone) + review');

Config::set('ivr.verify_channel', 'email');

$xml = entry('customer', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-4']);
$texts = sim_texts($xml);
ok(str_contains($texts, 'found an account'), 'caller id lookup found', $texts);
ok(str_contains($texts, 'email address on file'), 'email code sent (live default channel)', $texts);
ok(str_contains($texts, '***@'), 'masked email shown', $texts);
ok(!str_contains($texts, 'Yossi Klein'), 'no account details before verification', $texts);
$next = sim_next($xml);
ok($next['step'] === 'v_code', 'verification sends code (POST) before gathering it', json_encode($next));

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
ok($next['step'] === 'c_review_menu', 'review offers repeat / back options');

$xml = step($next, '0'); // hear the subscriptions again
ok(str_contains(sim_texts($xml), '1 Year plan'), 'repeat lists the subscriptions again');
$next = sim_next($xml);
ok($next['step'] === 'c_review_menu', 'review menu returns after repeat');

$xml = step($next, '1'); // back to the menu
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
$xml = confirm_yes($xml); // confirm the spoken ZIP
$texts = sim_texts($xml);
ok(str_contains($texts, 'Brooklyn'), 'city confirmation', $texts);

$next = sim_next($xml);
$xml = step($next, null, 'twelve fifty fiftieth street');
$xml = confirm_yes($xml); // confirm the spoken street
$next = sim_next($xml);
$xml = step($next, null, 'apt three');
$xml = confirm_yes($xml); // confirm the spoken unit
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
$xml = step($next, '16');
foreach (['4111', '1111', '1111', '1111'] as $i => $part) {
    $next = sim_next($xml);
    $xml = step($next, $part);
}
$next = sim_next($xml);
$xml = step($next, '1229');
$next = sim_next($xml);
$xml = step($next, '3');
$next = sim_next($xml);
$xml = step($next, '123');
$next = sim_next($xml);
$xml = step($next, '10952'); // billing ZIP by keypad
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
$xml = step($next, '16');
foreach (['4111', '1111', '1111', '1111'] as $i => $part) {
    $next = sim_next($xml);
    $xml = step($next, $part);
}
$next = sim_next($xml);
$xml = step($next, '1229');
$next = sim_next($xml);
$xml = step($next, '3');
$next = sim_next($xml);
$xml = step($next, '123');
$next = sim_next($xml);
$xml = step($next, '10952'); // billing ZIP by keypad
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
/* S11: live-testing regressions (2026-12-08)                          */
/* ------------------------------------------------------------------ */

scenario('Regressions: promo skip, repeat lists, re-ask on silence');

// (a) Spoken "skip." for a promo must never call GET /promos/SKIP.
$GLOBALS['__api'] = [];
$xml = entry('index', ['NmsAni' => '17185550199', 'NmsDnis' => '18005551234', 'OrigCallID' => 'call-20']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, null, '11219'); // ZIP -> confirm -> plans + q_menu
$xml = confirm_yes($xml); // confirm the spoken ZIP
$next = sim_next($xml);
$xml = step($next, '2'); // promo check from the quote menu
$next = sim_next($xml);
$xml = step($next, null, 'skip.'); // spoken skip with punctuation
$texts = sim_texts($xml);
$promoCalls = array_values(array_filter($GLOBALS['__api'], static fn($u) => stripos($u, '/promos/') !== false));
ok($promoCalls === [], 'promo skip never calls the promos API', implode(' | ', $promoCalls));
ok($texts !== '' && stripos($texts, 'goodbye') === false, 'promo skip answered politely, call continues', $texts);
ok(sim_next($xml) !== null, 'a next step is offered after promo skip');

// (b) A second quote check in the same call must speak again (never silence).
$next = sim_next($xml);
$xml = step($next, '9'); // back to the main menu
$next = sim_next($xml);
$xml = step($next, '3'); // quotes again
$next = sim_next($xml);
ok(str_contains($xml, 'q_zip') || stripos(sim_texts($xml), 'zip') !== false, 'second quote asks for ZIP again');
$xml = step($next, null, '1 1 2 1 9');
$xml = confirm_yes($xml); // confirm the spoken ZIP
$texts = sim_texts($xml);
ok(str_contains($texts, '6 Months'), 'second quote lists plans again (not silent)', $texts);
ok(str_contains($xml, 'q_menu'), 'second quote gathers a menu choice');

// (c) q_menu press 0 re-reads the plans and prices.
$next = sim_next($xml);
$xml = step($next, '0');
ok(str_contains(sim_texts($xml), '6 Months'), 'press 0 re-reads the plan list', sim_texts($xml));

// (d) s_start_week with NO input must re-ask, never end the call.
$xml = entry('signup', ['NmsAni' => '15550001111', 'OrigCallID' => 'call-21']);
$next = sim_next($xml);
$xml = step($next, '5551234567'); // phone (not an existing customer)
$next = sim_next($xml);
$xml = step($next, null, '11219'); // ZIP -> confirm -> plan list
$xml = confirm_yes($xml); // confirm the spoken ZIP
$next = sim_next($xml);
$xml = step($next, '1'); // first plan -> start week question
$next = sim_next($xml);
ok($next['step'] === 's_start_week', 'start week gather shown');
$xml = step($next); // NO input at all
$texts = sim_texts($xml);
ok(stripos($texts, 'first available start week') !== false, 'empty input at start week re-asks the question', $texts);
ok(stripos($texts, 'goodbye') === false && !str_contains($xml, '<Hangup'), 'empty input at start week never ends the call', $texts);
ok(str_contains($xml, 's_start_week'), 'start week gather offered again');

// (e) press 0 repeats the start week options.
$next = sim_next($xml);
$xml = step($next, '0');
ok(stripos(sim_texts($xml), 'first available start week') !== false, 'press 0 re-reads the start week options', sim_texts($xml));

// (f) press 2 shows start weeks; empty input there re-asks; press 0 re-lists.
$next = sim_next($xml);
$xml = step($next, '2');
$next = sim_next($xml);
ok($next['step'] === 's_start_pick', 'start week list shown');
$xml = step($next); // NO input
ok(stripos(sim_texts($xml), 'Press 1 for') !== false, 'empty input on start week list re-asks', sim_texts($xml));
ok(str_contains($xml, 's_start_pick'), 'start week list gather offered again');
$next = sim_next($xml);
$xml = step($next, '0');
ok(stripos(sim_texts($xml), 'Press 1 for') !== false, 'press 0 re-lists the start weeks', sim_texts($xml));

// (g) c_pick press 0 re-lists the subscriptions.
$xml = entry('customer', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-22']);
$next = sim_next($xml); // v_code (code already sent in-process)
$xml = step($next, '123456'); // verify
$next = sim_next($xml);
$xml = step($next, '1'); // pick Yossi
$next = sim_next($xml);
$xml = step($next, '2'); // change delivery address -> subscription picker
$next = sim_next($xml);
$xml = step($next, '0'); // hear the list again
ok(stripos(sim_texts($xml), 'Press 1 for') !== false, 'press 0 re-lists the subscriptions', sim_texts($xml));

// (h) quote -> signup carries the ZIP without asking again.
$xml = entry('index', ['NmsAni' => '15550002222', 'OrigCallID' => 'call-23']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, null, '10001'); // ZIP by speech
$xml = confirm_yes($xml); // confirm the spoken ZIP
$next = sim_next($xml);
ok($next['step'] === 'q_menu', 'quote list reached before signup');
$xml = step($next, '1'); // sign up now (prefilled ZIP)
$texts = sim_texts($xml);
ok(stripos($texts, 'five digit zip') === false, 'signup from quote does not re-ask the ZIP', $texts);
ok(stripos($texts, 'phone number') !== false, 'signup from quote asks for the phone number first', $texts);

/* ------------------------------------------------------------------ */
/* S12: security - speech logging policy + masked API paths            */
/* ------------------------------------------------------------------ */

scenario('Security: speech transcripts gated by log_speech');

$readLogs = static function (): string {
    $out = '';
    foreach (glob(DVAPP_VAR . '/logs/*.log') ?: [] as $file) {
        $out .= (string)file_get_contents($file);
    }
    return $out;
};
$logMark = static function () use ($readLogs): int {
    return strlen($readLogs());
};
$newLogs = static function (int $mark) use ($readLogs): string {
    return substr($readLogs(), $mark);
};

// (a) log_speech off: speech transcripts never reach the logs.
Config::set('ivr.log_speech', false);
$mark = $logMark();
$xml = entry('index', ['NmsAni' => '15550004444', 'OrigCallID' => 'call-30']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, null, 'one zero nine five two'); // spoken ZIP (words)
$xml = confirm_yes($xml); // confirm the spoken ZIP
$next = sim_next($xml);
$xml = step($next, '2'); // promo check from the quote menu
$next = sim_next($xml);
$xml = step($next, null, 'chanukah twenty six'); // spoken promo code (words)
$xml = confirm_yes($xml); // confirm the spoken code
$next = sim_next($xml);
$xml = step($next, null, 'one zero nine five two'); // spoken ZIP: promo lookup fires now
$xml = confirm_yes($xml); // confirm the spoken ZIP
$delta = $newLogs($mark);
ok(!str_contains($delta, 'one zero nine five two'), 'log_speech off: zip transcript not logged', $delta);
ok(!str_contains($delta, 'chanukah twenty six'), 'log_speech off: promo transcript not logged', $delta);
ok(!str_contains($delta, '10952'), 'log_speech off: zip digits not logged (paths masked)', $delta);
ok(!str_contains($delta, 'CHANUKAH26'), 'promo code path segments masked from logs', $delta);
ok(str_contains($delta, '/zones/{zip}'), 'API paths log placeholders');
ok(str_contains($delta, '/promos/{code}'), 'promo lookup logged with the {code} placeholder');

// (b) log_speech on: transcripts are logged for troubleshooting.
Config::set('ivr.log_speech', true);
$mark = $logMark();
$xml = entry('index', ['NmsAni' => '15550005555', 'OrigCallID' => 'call-31']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, null, 'one zero zero zero one'); // spoken ZIP (words)
$xml = confirm_yes($xml); // confirm the spoken ZIP
$delta = $newLogs($mark);
ok(str_contains($xml, 'q_menu'), 'quote flow continues', $xml);
ok(str_contains($delta, 'one zero zero zero one'), 'log_speech on: transcript logged', $delta);
ok(str_contains($delta, 'text='), 'log_speech on: transcript is clearly marked');

// (c) Even with transcripts on, API paths stay masked and DTMF is never
// logged; spoken digits as words still do not appear as digits.
ok(str_contains($delta, '/zones/{zip}'), 'API paths stay masked with log_speech on', $delta);
ok(!str_contains($delta, '10001'), 'zip digits still absent with log_speech on', $delta);

// (d) Promo code segment masked too (driven with transcripts on).
$next = sim_next($xml);
$xml = step($next, '2'); // promo check
$next = sim_next($xml);
$xml = step($next, null, 'chanukah twenty six');
$xml = confirm_yes($xml); // confirm the spoken code
$next = sim_next($xml);
$xml = step($next, null, 'one one two one nine'); // ZIP: promo lookup fires now
$xml = confirm_yes($xml); // confirm the spoken ZIP
$delta = $newLogs($mark);
ok(str_contains($delta, '/promos/{code}'), 'promo path logs the {code} placeholder', $delta);
ok(!str_contains($delta, 'CHANUKAH26'), 'promo code never in logs, even with log_speech on', $delta);

// Restore the safe default.
Config::set('ivr.log_speech', false);

/* ------------------------------------------------------------------ */
/* S13: zip not served + prompt/gather layout for input collection     */
/* ------------------------------------------------------------------ */

scenario('ZIP not served: dedicated script + exit options');

// (a) quote: unserved ZIP speaks the script and offers press 0 / another ZIP.
$xml = entry('index', ['NmsAni' => '15550006666', 'OrigCallID' => 'call-40']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, '99999'); // ZIP outside all zones
$xml = confirm_yes($xml); // confirm the spoken ZIP
$texts = sim_texts($xml);
ok(stripos($texts, 'deliver to that zip code') !== false, 'we-dont-deliver script spoken', $texts);
ok(stripos($texts, 'Press 0 to go back to the main menu, or enter another zip code') !== false, 'press 0 / another zip options offered', $texts);
ok(str_contains($xml, '<Gather'), 'a gather collects the next input');
ok(str_contains($xml, 'q_zip'), 'retry gather stays on the zip step');

// (b) pressing 0 leaves for the main menu.
$next = sim_next($xml);
$xml = step($next, '0');
$texts = sim_texts($xml);
ok(stripos($texts, 'goodbye') === false && stripos($texts, 'For your existing account') !== false, 'press 0 returns to the main menu', $texts);

// (c) entering another ZIP works from the not-served prompt.
$xml = entry('index', ['NmsAni' => '15550007777', 'OrigCallID' => 'call-41']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, '99999'); // not served
$xml = confirm_yes($xml); // confirm the spoken ZIP
$next = sim_next($xml);
$xml = step($next, null, 'one one two one nine'); // another ZIP by speech
$xml = confirm_yes($xml); // confirm the spoken ZIP
$texts = sim_texts($xml);
ok(str_contains($texts, '6 Months'), 'another zip code accepted from the not-served prompt', $texts);

// (d) signup flow gets the same script and its own back label.
$xml = entry('signup', ['NmsAni' => '15550008888', 'OrigCallID' => 'call-42']);
$next = sim_next($xml);
$xml = step($next, '5551234567'); // phone
$next = sim_next($xml);
$xml = step($next, '99999'); // ZIP outside all zones
$xml = confirm_yes($xml); // confirm the spoken ZIP
$texts = sim_texts($xml);
ok(stripos($texts, 'deliver to that zip code') !== false, 'signup: we-dont-deliver script spoken', $texts);
ok(stripos($texts, 'Press 0 to go back to the main menu') !== false, 'signup: press 0 goes to the main menu', $texts);
$next = sim_next($xml);
$xml = step($next, '0');
ok(stripos(sim_texts($xml), 'For your existing account') !== false, 'signup: press 0 lands on the main menu');

scenario('Gather prompt placement (ivr.say_inside_gather)');

// Default (inside): the prompt <Say> is nested inside the <Gather>,
// followed by the short cue - the classic NetSapiens form.
Config::set('ivr.say_inside_gather', true);
$xml = entry('index', ['NmsAni' => '15550009999', 'OrigCallID' => 'call-43']);
$menuPos = strpos($xml, 'For your existing account');
$gatherPos = strpos($xml, '<Gather');
$endPos = strpos($xml, '</Gather>');
ok(
    $menuPos !== false && $gatherPos !== false && $endPos !== false
        && $gatherPos < $menuPos && $menuPos < $endPos,
    'default: menu prompt is inside the gather',
    substr($xml, 0, 320)
);
ok(str_contains($xml, 'Please press a key now.'), 'gather carries the short cue');
ok(!str_contains($xml, 'input='), 'menu gather uses keypad (input omitted)');
$next = sim_next($xml);
ok($next['step'] === 'menu', 'menu gather posts back to the menu');

// Alternative (outside): the prompt is a top-level Say before the gather.
Config::set('ivr.say_inside_gather', false);
$xml = entry('index', ['NmsAni' => '15550009999', 'OrigCallID' => 'call-44']);
$menuPos = strpos($xml, 'For your existing account');
$gatherPos = strpos($xml, '<Gather');
ok($menuPos !== false && $gatherPos !== false && $menuPos < $gatherPos, 'setting off: menu prompt is spoken before the gather', substr($xml, 0, 320));
ok(str_contains($xml, 'Please press a key now.'), 'setting off: gather still carries the short cue');
Config::set('ivr.say_inside_gather', true);

// Both placements keep the cue after the prompt.
ok(strpos($xml, 'For your existing account') < strpos($xml, 'Please press a key now.'), 'cue always follows the prompt');

/* ------------------------------------------------------------------ */
/* S14: speech reconfirmation, Say inside gather, card debug, version   */
/* ------------------------------------------------------------------ */

scenario('Speech input is reconfirmed before use');

// (a) the name is echoed back and confirmed with 1 = yes, 2 = no.
$xml = entry('signup', ['NmsAni' => '15550001212', 'OrigCallID' => 'call-50']);
$next = sim_next($xml);
$xml = step($next, '5551234567'); // phone
$next = sim_next($xml);
$xml = step($next, null, '1 1 2 1 9'); // spoken ZIP
$xml = confirm_yes($xml);
$next = sim_next($xml);
$xml = step($next, '1'); // first plan
$next = sim_next($xml);
$xml = step($next, '1'); // first start week
$next = sim_next($xml);
$xml = step($next, '1'); // auto-renew on -> name
ok(str_contains($xml, 'input="dtmf speech"'), 'name gather collects keypad and speech');
$next = sim_next($xml);
$xml = step($next, null, 'yossi testman');
$texts = sim_texts($xml);
ok(str_contains($texts, 'Yossi Testman, is that correct?'), 'name confirmation spoken', $texts);
ok(str_contains($texts, 'Press 1 for yes, press 2 for no'), 'confirmation offers 1 yes / 2 no', $texts);
ok(str_contains($xml, 'say_confirm'), 'confirmation gathers a key');
ok(substr_count($xml, '<Say') === 1, 'confirmation response has exactly one Say', $xml);

// (b) press 2 = no: "No problem." and the question repeats.
$next = sim_next($xml);
$xml = step($next, '2');
$texts = sim_texts($xml);
ok(str_contains($texts, 'No problem'), 'pressing 2 answers No problem', $texts);
ok(stripos($texts, 'your name') !== false, 'name question repeated after no', $texts);
ok(str_contains($xml, 's_name'), 're-ask stays on the name step');

// (c) re-answer + 1 = yes proceeds to the street question.
$next = sim_next($xml);
$xml = step($next, null, 'chana leah');
$next = sim_next($xml);
$xml = step($next, '1');
ok(str_contains($xml, 's_street'), 'confirmed name proceeds to the street', substr($xml, 0, 200));

scenario('Card entry: 16 digits, retry Say inside gather, debug metadata');

// Drive quickly to the card number step.
$next = sim_next($xml);
$xml = step($next, null, 'twelve fifty fiftieth street');
$xml = confirm_yes($xml); // confirm the spoken street
$next = sim_next($xml);
$xml = step($next); // no apartment
$next = sim_next($xml);
$xml = step($next, null, 'skip'); // no promo -> quote + card
ok(str_contains($xml, 's_card_num'), 'card number gather reached', substr($xml, 0, 160));

// (a) the retry message for a wrong length answer sits INSIDE the gather.
Config::set('ivr.log_card_debug', true);
$mark = $logMark();
$next = sim_next($xml);
$xml = step($next, '123'); // wrong length -> retry
ok(
    preg_match('/<Gather[^>]*>(?:(?!<\/Gather>).)*That does not look right/s', $xml) === 1,
    'card retry Say is inside the Gather',
    substr($xml, 0, 300)
);
ok(substr_count($xml, '<Say') === 1, 'card retry response has exactly one Say', $xml);

// (b) the number is asked in parts with exact digit counts.
$next = sim_next($xml);
$xml = step($next, '16');
ok(str_contains($xml, 'numDigits="4"'), 'first part gathers four digits', substr($xml, 0, 200));
ok(stripos(sim_texts($xml), 'first four') !== false, 'first part names the part', sim_texts($xml));
foreach (['4111', '1111', '1111', '1111'] as $i => $part) {
    $next = sim_next($xml);
    $xml = step($next, $part);
}
ok(str_contains($xml, 's_card_exp'), '16-digit card number accepted', substr($xml, 0, 160));

// (c) the debug log records metadata only, never the card values.
$delta = $newLogs($mark);
ok(str_contains($delta, 'card-debug s_card_num input-digits=3'), 'card debug logs digit counts', $delta);
ok(str_contains($delta, 'result=ok length=16'), 'card debug logs validity and length', $delta);
ok(str_contains($delta, 'last4=1111'), 'card debug logs last four only', $delta);
ok(!str_contains($delta, '4111111111111111'), 'card debug never logs the full card number', $delta);
Config::set('ivr.log_card_debug', false);

scenario('Single Say per response (NetSapiens plays only the first)');

// The menu must emit exactly one <Say> carrying welcome + options + cue.
$xml = entry('index', ['NmsAni' => '15550001414', 'OrigCallID' => 'call-60']);
ok(substr_count($xml, '<Say') === 1, 'menu response has exactly one Say', $xml);
ok(
    str_contains($xml, 'Thank you for calling')
        && str_contains($xml, 'For your existing account')
        && str_contains($xml, 'Please press a key now.'),
    'the single Say carries welcome, options and cue'
);

// Multi-line prompts (plan lists) collapse into one Say too.
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, null, '1 1 2 1 9');
$xml = confirm_yes($xml); // confirm the spoken ZIP
ok(substr_count($xml, '<Say') === 1, 'plan list response has exactly one Say', $xml);
ok(str_contains($xml, 'Press 1 for') && str_contains($xml, 'Press 2 for'), 'the single Say lists every plan');

// Both layout settings keep one Say per response.
Config::set('ivr.say_inside_gather', false);
$xml = entry('index', ['NmsAni' => '15550001414', 'OrigCallID' => 'call-61']);
ok(substr_count($xml, '<Say') === 1, 'setting off: prompt + cue still one Say', $xml);
Config::set('ivr.say_inside_gather', true);

scenario('Keypad fallback and four-part card entry');

// (a) an empty answer at a speech ZIP gather falls back to a keypad gather.
$xml = entry('index', ['NmsAni' => '15550001515', 'OrigCallID' => 'call-70']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next); // nothing said, nothing pressed
ok(stripos(sim_texts($xml), 'keypad') !== false, 'keypad fallback offered for the ZIP', sim_texts($xml));
ok(str_contains($xml, 'numDigits="5"'), 'fallback gather collects five keypad digits');
$next = sim_next($xml);
$xml = step($next, '11219'); // ZIP by keypad
$xml = confirm_yes($xml);
$texts = sim_texts($xml);
ok(str_contains($texts, '6 Months'), 'keypad ZIP flows on to the plans', $texts);

// (b) the card number is collected in exact-count parts.
$xml = entry('signup', ['NmsAni' => '15550001516', 'OrigCallID' => 'call-71']);
$next = sim_next($xml);
$xml = step($next, '5551234567'); // phone
$next = sim_next($xml);
$xml = step($next, null, '1 1 2 1 9'); // spoken ZIP
$xml = confirm_yes($xml);
$next = sim_next($xml);
$xml = step($next, '1'); // first plan
$next = sim_next($xml);
$xml = step($next, '1'); // first start week
$next = sim_next($xml);
$xml = step($next, '1'); // auto-renew on
$next = sim_next($xml);
$xml = step($next, null, 'yossi testman');
$xml = confirm_yes($xml);
$next = sim_next($xml);
$xml = step($next, null, 'twelve fifty fiftieth street');
$xml = confirm_yes($xml);
$next = sim_next($xml);
$xml = step($next); // no apartment
$next = sim_next($xml);
$xml = step($next, null, 'skip'); // no promo -> quote + card
ok(str_contains($xml, 'numDigits="2"'), 'card entry starts with the two digit length', $xml);
$next = sim_next($xml);
$xml = step($next, '16');
ok(stripos(sim_texts($xml), 'first four') !== false, 'card prompt names the part', sim_texts($xml));
ok(str_contains($xml, 'numDigits="4"'), 'each part gather has an exact digit count', $xml);
foreach (['4111', '1111', '1111', '1111'] as $i => $part) {
    $next = sim_next($xml);
    $xml = step($next, $part);
}
ok(str_contains($xml, 's_card_exp'), 'four-part card number accepted', substr($xml, 0, 160));

scenario('Gather input-attribute grammar and portal defaults');

ok(\App\Config::gatherInput('ask_zip') === 'dtmf speech', 'ask_zip default collects both');
ok(\App\Config::gatherInput('ask_name') === 'dtmf speech', 'ask_name default collects both');
ok(\App\Config::gatherInput('ask_card_number') === '', 'keypad scripts omit the input attribute');
ok(\App\Config::scriptInputMode('ask_card_zip') === 'dtmf', 'keypad scripts default to keypad mode');
ok(\App\Config::scriptInputMode('ask_promo') === 'both', 'speech scripts default to both mode');
$xml = entry('index', ['NmsAni' => '15550001616', 'OrigCallID' => 'call-80']);
ok(!str_contains($xml, 'input="dtmf"'), 'no gather ever writes input="dtmf"', $xml);

scenario('Version');
ok(preg_match('/^\d+\.\d+\.\d+$/', \App\Config::VERSION) === 1, 'Config::VERSION is a version string', \App\Config::VERSION);

/* ------------------------------------------------------------------ */
/* S15: verification channel setting, gating, office transfer          */
/* ------------------------------------------------------------------ */

scenario('Verification channel setting, gating and office transfer');

// (a) The setting itself: anything unrecognised falls back to email.
Config::set('ivr.verify_channel', 'bogus');
ok(Config::verifyChannel() === Config::VERIFY_EMAIL, 'unknown channel setting falls back to email');
Config::set('ivr.verify_channel', 'sms');
ok(Config::verifyChannel() === Config::VERIFY_SMS, 'sms channel selected');
Config::set('ivr.verify_channel', 'email');
ok(Config::verifyChannel() === Config::VERIFY_EMAIL, 'email channel selected');
Config::set('ivr.office_transfer', '+15550001000');

// (b) Email mode (live default): nothing about the account before the code.
MockApi::reset();
$xml = entry('customer', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-v1']);
$texts = sim_texts($xml);
ok(str_contains($texts, 'email address on file') && !str_contains($texts, 'text message'), 'email mode: code promised by email, not text', $texts);
ok(!str_contains($texts, 'Klein') && !str_contains($texts, '1 Year plan'), 'email mode: no account details before verification', $texts);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_code', 'email mode gathers the code directly');
$xml = step($next, '123456');
ok(str_contains(sim_texts($xml), 'Yossi Klein'), 'email mode: correct code verifies', sim_texts($xml));

// (c) SMS mode: told a text is coming, email offered if it does not arrive.
MockApi::reset();
Config::set('ivr.verify_channel', 'sms');
$xml = entry('customer', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-v2']);
$texts = sim_texts($xml);
ok(str_contains($texts, 'text message'), 'sms mode: caller told a code is coming by text', $texts);
ok(str_contains($texts, 'does not arrive') && str_contains($texts, 'by email instead'), 'sms mode: email offered if the text does not arrive', $texts);
ok(!str_contains($texts, 'Klein'), 'sms mode: no account details before verification', $texts);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_sms_menu', 'sms mode waits at the enter/email menu');
$xml = step($next, '2'); // the text never arrived -> email instead
$texts = sim_texts($xml);
ok(str_contains($texts, 'email address on file'), 'sms mode: press 2 sends an email code', $texts);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_code', 'email fallback gathers the code');
$xml = step($next, '123456');
ok(str_contains(sim_texts($xml), 'Rivky Klein'), 'sms mode: email code verifies', sim_texts($xml));

// Press 1 path: the text arrived, enter it.
MockApi::reset();
$xml = entry('customer', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-v3']);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_sms_menu', 'sms mode (again) at the menu');
$xml = step($next, '1');
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_code', 'press 1 goes to code entry');
$xml = step($next, '123456');
ok(str_contains(sim_texts($xml), 'Yossi Klein'), 'sms mode: text code verifies', sim_texts($xml));

// (d) SMS mode landline: the text cannot be sent, so email fallback speaks up.
MockApi::reset();
$xml = entry('customer', ['NmsAni' => '17185550100', 'OrigCallID' => 'call-v4']);
$texts = sim_texts($xml);
ok(str_contains($texts, 'did not go through'), 'landline: failed text explained', $texts);
ok(str_contains($texts, 'email address on file'), 'landline: email code sent instead', $texts);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_code', 'landline goes straight to code entry');
$xml = step($next, '123456');
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'c_menu', 'landline caller verified into the account menu');
Config::set('ivr.verify_channel', 'email');

// (e) Email mode with no email on file: office transfer, and no text behind the setting's back.
MockApi::reset();
$xml = entry('customer', ['NmsAni' => '17185550177', 'OrigCallID' => 'call-v5']);
$texts = sim_texts($xml);
ok(str_contains($texts, 'email address on file for this account'), 'no-email account: told no email code is possible', $texts);
ok(str_contains($xml, '<Forward'), 'no-email account: transferred to the office');
ok(!str_contains($texts, 'text message'), 'no-email account: no text code promised', $texts);
ok(!sim_hangs_up($xml), 'no-email account: call is transferred, not ended');

// (f) Cannot produce a working code: office transfer after the retries run out.
MockApi::reset();
$xml = entry('customer', ['NmsAni' => '17185550199', 'OrigCallID' => 'call-v6']);
$next = sim_next($xml);
for ($i = 0; $i < 4 && $next !== null; $i++) {
    $xml = step($next, '123'); // never a full six digit code
    $next = sim_next($xml);
}
ok(str_contains($xml, '<Forward'), 'unverifiable caller transferred to the office');
ok(str_contains(sim_texts($xml), 'transfer you to the office'), 'transfer is announced', sim_texts($xml));
ok(!str_contains(sim_texts($xml), 'Klein'), 'unverifiable caller sees no account details', sim_texts($xml));

// (g) A direct account step with no verified session restarts verification.
$xml = entry('customer', ['NmsAni' => '15550001900', 'OrigCallID' => 'call-v7']);
$sid = sim_sid($xml);
$xml = step(['flow' => 'customer', 'step' => 'c_review', 'sid' => $sid], '1');
$texts = sim_texts($xml);
ok(str_contains($texts, 'verify who is calling first'), 'direct account step is gated', $texts);
ok(!str_contains($texts, '1 Year plan') && !str_contains($texts, 'Klein'), 'gate leaks no account details', $texts);
$next = sim_next($xml);
ok($next !== null && $next['step'] === 'v_phone', 'gate restarts verification at the phone question');
ok(!str_contains($xml, '<Forward'), 'gate offers verification before any transfer');

// (h) New customers never need a code: quotes answer with no verification at all.
$xml = entry('index', ['NmsAni' => '15550001901', 'OrigCallID' => 'call-v8']);
$next = sim_next($xml);
$xml = step($next, '3'); // quotes
$next = sim_next($xml);
$xml = step($next, null, '11219');
$xml = confirm_yes($xml);
$texts = sim_texts($xml);
ok(str_contains($texts, 'Boro Park') && str_contains($texts, '6 Months'), 'quote answered without any code', $texts);
ok(!str_contains($texts, 'six digit code'), 'quote path never asks for a verification code', $texts);

// Restore safe defaults for anything running after this scenario.
Config::set('ivr.verify_channel', 'email');
Config::set('ivr.office_transfer', '');
MockApi::reset();

/* ------------------------------------------------------------------ */

echo "\n----------------------------------------\n";
printf("Passed: %d   Failed: %d\n", $GLOBALS['__pass'], $GLOBALS['__fail']);
exit($GLOBALS['__fail'] === 0 ? 0 : 1);
