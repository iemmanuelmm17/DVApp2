<?php
/**
 * Smart formatting for phone numbers, ZIP codes, street addresses and
 * currency - both for display and for text-to-speech ("say 3 4 7, 5 5 5,
 * 0 1 2 3" instead of reading a raw string).
 */
declare(strict_types=1);

namespace App;

final class Format
{
    private const STATE_NAMES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas',
        'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware',
        'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii',
        'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa',
        'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine',
        'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
        'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska',
        'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico',
        'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio',
        'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas',
        'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
        'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
        'PR' => 'Puerto Rico', 'VI' => 'U.S. Virgin Islands', 'AA' => 'Armed Forces Americas',
        'AE' => 'Armed Forces Europe', 'AP' => 'Armed Forces Pacific',
    ];

    /** Street-type abbreviations expanded for clear speech. */
    private const STREET_TYPES = [
        'st' => 'Street', 'str' => 'Street', 'street' => 'Street',
        'ave' => 'Avenue', 'av' => 'Avenue', 'avenue' => 'Avenue',
        'rd' => 'Road', 'road' => 'Road',
        'dr' => 'Drive', 'drive' => 'Drive',
        'blvd' => 'Boulevard', 'boulevard' => 'Boulevard',
        'ln' => 'Lane', 'lane' => 'Lane',
        'ct' => 'Court', 'court' => 'Court',
        'pl' => 'Place', 'place' => 'Place',
        'pkwy' => 'Parkway', 'pky' => 'Parkway', 'parkway' => 'Parkway',
        'hwy' => 'Highway', 'highway' => 'Highway',
        'ter' => 'Terrace', 'terr' => 'Terrace', 'terrace' => 'Terrace',
        'cir' => 'Circle', 'circle' => 'Circle',
        'trl' => 'Trail', 'trail' => 'Trail',
        'way' => 'Way',
        'expy' => 'Expressway', 'expressway' => 'Expressway',
        'sq' => 'Square', 'square' => 'Square',
    ];

    private const UNIT_TYPES = [
        'apt' => 'Apartment', 'apartment' => 'Apartment',
        'ste' => 'Suite', 'suite' => 'Suite',
        'fl' => 'Floor', 'floor' => 'Floor',
        'unit' => 'Unit', 'rm' => 'Room', 'room' => 'Room',
        'bldg' => 'Building', 'building' => 'Building',
        'ofc' => 'Office', 'office' => 'Office',
    ];

    /* ------------------------------------------------------------------ */
    /* Digits / phone                                                      */
    /* ------------------------------------------------------------------ */

    public static function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    /** "(718) 555-0199" for display; falls back gracefully for odd lengths. */
    public static function phoneDisplay(?string $phone): string
    {
        $d = self::digits((string)$phone);
        $country = '';
        if (strlen($d) === 11 && str_starts_with($d, '1')) {
            $country = '+1 ';
            $d = substr($d, 1);
        }
        if (strlen($d) === 10) {
            return sprintf('%s(%s) %s-%s', $country, substr($d, 0, 3), substr($d, 3, 3), substr($d, 6, 4));
        }
        return $country . $d;
    }

    /** Spoken form: digit groups, "7 1 8, 5 5 5, 0 1 9 9". */
    public static function phoneSpeech(?string $phone): string
    {
        $d = self::digits((string)$phone);
        if (strlen($d) === 11 && str_starts_with($d, '1')) {
            $d = substr($d, 1);
        }
        if (strlen($d) === 10) {
            return self::spell(substr($d, 0, 3)) . ', ' . self::spell(substr($d, 3, 3)) . ', ' . self::spell(substr($d, 6, 4));
        }
        return self::spell($d);
    }

    /* ------------------------------------------------------------------ */
    /* ZIP                                                                 */
    /* ------------------------------------------------------------------ */

    public static function zipSpeech(?string $zip): string
    {
        return self::spell(self::digits((string)$zip));
    }

    /** Pull a 5-digit US ZIP out of a speech transcript ("one one two one nine"). */
    public static function extractZip(string $speech): ?string
    {
        $s = self::speechToDigitString($speech);
        if (preg_match('/\b(\d{5})(?:\d)?\b/', $s, $m)) {
            return $m[1];
        }
        $digits = self::digits($s);
        if (strlen($digits) === 5) {
            return $digits;
        }
        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Money                                                               */
    /* ------------------------------------------------------------------ */

    public static function moneyDisplay(float|int|string|null $amount, string $currency = 'USD'): string
    {
        $amount = (float)($amount ?? 0);
        if ($currency === 'USD') {
            $formatted = number_format($amount, (fmod($amount, 1) > 0.0001 ? 2 : 0), '.', ',');
            return '$' . $formatted;
        }
        return number_format($amount, 2, '.', ',') . ' ' . $currency;
    }

    /** "399 dollars", "34 dollars and 50 cents", "1 dollar". */
    public static function moneySpeech(float|int|string|null $amount, string $currency = 'USD'): string
    {
        $amount = (float)($amount ?? 0);
        $dollars = (int)floor($amount + 0.0001);
        $cents = (int)round(($amount - $dollars) * 100);
        if ($cents === 100) {
            $dollars++;
            $cents = 0;
        }
        if ($currency !== 'USD') {
            $out = number_format($amount, 2, '.', ',') . ' ' . $currency;
            return $out;
        }
        $parts = [];
        $parts[] = $dollars . ($dollars === 1 ? ' dollar' : ' dollars');
        if ($cents > 0) {
            $parts[] = $cents . ($cents === 1 ? ' cent' : ' cents');
        }
        return implode(' and ', $parts);
    }

    /* ------------------------------------------------------------------ */
    /* Dates                                                               */
    /* ------------------------------------------------------------------ */

    /** "2026-11-09" -> "November 9, 2026". */
    public static function dateSpeech(?string $date): string
    {
        $ts = self::dateTs($date);
        if ($ts === null) {
            return (string)$date;
        }
        return date('F j, Y', $ts);
    }

    /** "2026-11-09" -> "November 9, 2026" (same wording; display alias). */
    public static function dateDisplay(?string $date): string
    {
        return self::dateSpeech($date);
    }

    /** Card expiry "09 / 29", "9/29", "0929", "1229" -> "September 2029". */
    public static function expirySpeech(?string $expires): string
    {
        $d = self::digits((string)$expires);
        if (strlen($d) < 4) {
            return (string)$expires;
        }
        $mm = (int)substr($d, 0, 2);
        $yy = (int)substr($d, 2, 2);
        if ($mm < 1 || $mm > 12) {
            return (string)$expires;
        }
        return date('F Y', mktime(0, 0, 0, $mm, 1, 2000 + $yy));
    }

    /** Card expiry "09 / 29" -> "09 / 29" normalised display "09/29". */
    public static function expiryDisplay(?string $expires): string
    {
        $d = self::digits((string)$expires);
        if (strlen($d) >= 4) {
            return substr($d, 0, 2) . '/' . substr($d, 2, 2);
        }
        return (string)$expires;
    }

    /* ------------------------------------------------------------------ */
    /* Names / promo codes                                                 */
    /* ------------------------------------------------------------------ */

    /** Clean a spoken person name: " yossi o'brien-klein " -> "Yossi O'Brien-Klein". */
    public static function cleanName(string $speech): string
    {
        $s = trim($speech);
        $s = preg_replace('/[.,;:!?"\[\]{}()]+/u', '', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        if ($s === '') {
            return '';
        }
        $words = explode(' ', $s);
        $out = [];
        foreach ($words as $word) {
            $out[] = self::titleWord($word);
        }
        return implode(' ', $out);
    }

    /** Promo code from speech: "chanukah two six" / "c h a n u k a h 26" -> "CHANUKAH26". */
    public static function cleanPromo(string $speech): string
    {
        $s = self::speechToDigitString(strtolower(trim($speech)));
        // Keep letters and digits only, uppercased.
        $s = preg_replace('/[^a-z0-9]+/i', '', strtoupper($s)) ?? '';
        return $s;
    }

    /** Extract the first plausible promo-code token from a transcript. */
    public static function extractPromo(string $speech): ?string
    {
        $code = self::cleanPromo($speech);
        return $code === '' ? null : $code;
    }

    /* ------------------------------------------------------------------ */
    /* Street addresses                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Normalise a spoken street line: "1250 fiftieth st apt 3" ->
     * "1250 50th Street Apt 3". Converts number words ("twelve fifty
     * fiftieth street" -> "1250 50th Street"), expands common
     * abbreviations and normalises "#3" to "Number 3" for clear speech.
     */
    public static function cleanStreet(string $speech): string
    {
        $s = trim($speech);
        $s = preg_replace('/[#]/', ' number ', $s) ?? $s;
        $s = self::speechToDigitString($s);
        $s = self::ordinalsToDigits($s);
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;
        $s = trim($s, " \t.,");
        if ($s === '') {
            return '';
        }
        $words = explode(' ', $s);
        // Join adjacent pure-digit words: "12 50" -> "1250".
        $merged = [];
        foreach ($words as $word) {
            if (preg_match('/^\d+$/', $word) && count($merged) > 0 && preg_match('/^\d+$/', end($merged))) {
                $merged[count($merged) - 1] .= $word;
                continue;
            }
            $merged[] = $word;
        }
        $out = [];
        foreach ($merged as $i => $word) {
            $bare = strtolower(preg_replace('/[^a-z0-9]/i', '', $word) ?? '');
            if ($bare === '') {
                continue;
            }
            if (isset(self::STREET_TYPES[$bare]) && $i > 0) {
                $out[] = self::STREET_TYPES[$bare];
            } elseif (isset(self::UNIT_TYPES[$bare])) {
                $out[] = self::UNIT_TYPES[$bare];
            } elseif (preg_match('/^\d+(st|nd|rd|th)$/i', $bare)) {
                $out[] = strtolower($bare); // 50th stays 50th (TTS reads it well)
            } elseif (preg_match('/^\d+$/', $bare)) {
                $out[] = $bare;
            } else {
                $out[] = self::titleWord($word);
            }
        }
        return implode(' ', $out);
    }

    /**
     * Convert ordinal words to ordinal digits: "fiftieth" -> "50th",
     * "twenty first" -> "21st", "third" -> "3rd".
     */
    private static function ordinalsToDigits(string $text): string
    {
        $unitOrdinals = [
            'first' => '1st', 'second' => '2nd', 'third' => '3rd', 'fourth' => '4th',
            'fifth' => '5th', 'sixth' => '6th', 'seventh' => '7th', 'eighth' => '8th',
            'ninth' => '9th', 'tenth' => '10th', 'eleventh' => '11th', 'twelfth' => '12th',
            'thirteenth' => '13th', 'fourteenth' => '14th', 'fifteenth' => '15th',
            'sixteenth' => '16th', 'seventeenth' => '17th', 'eighteenth' => '18th',
            'nineteenth' => '19th',
        ];
        $tensOrdinals = [
            'twentieth' => '20th', 'thirtieth' => '30th', 'fortieth' => '40th',
            'fiftieth' => '50th', 'sixtieth' => '60th', 'seventieth' => '70th',
            'eightieth' => '80th', 'ninetieth' => '90th',
        ];
        $tensBases = ['twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fourty' => 40, 'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90];

        $words = preg_split('/\s+/', strtolower(trim($text))) ?: [];
        $out = [];
        $n = count($words);
        for ($i = 0; $i < $n; $i++) {
            $w = preg_replace('/[^a-z]/', '', $words[$i]) ?? '';
            if ($w === '') {
                $out[] = $words[$i];
                continue;
            }
            // "twenty first" -> 21st
            if (isset($tensBases[$w])) {
                $next = $i + 1 < $n ? (preg_replace('/[^a-z]/', '', $words[$i + 1]) ?? '') : '';
                if ($next !== '' && isset($unitOrdinals[$next])) {
                    $value = $tensBases[$w] + (int)substr($unitOrdinals[$next], 0, -2);
                    $out[] = $value . substr($unitOrdinals[$next], -2);
                    $i++;
                    continue;
                }
            }
            if (isset($unitOrdinals[$w])) {
                $out[] = $unitOrdinals[$w];
                continue;
            }
            if (isset($tensOrdinals[$w])) {
                $out[] = $tensOrdinals[$w];
                continue;
            }
            $out[] = $words[$i];
        }
        return implode(' ', $out);
    }

    /** Apartment/suite line: "#3" / "apt three" -> "Apartment 3". */
    public static function cleanUnit(string $speech): string
    {
        $s = trim($speech);
        $s = preg_replace('/[#]/', ' number ', $s) ?? $s;
        $s = self::speechToDigitString($s);
        $s = self::ordinalsToDigits($s);
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;
        $s = trim($s, " \t.,");
        if ($s === '' || self::isSkip($speech)) {
            return '';
        }
        $words = explode(' ', $s);
        $out = [];
        foreach ($words as $word) {
            $bare = strtolower(preg_replace('/[^a-z0-9]/i', '', $word) ?? '');
            if ($bare === '') {
                continue;
            }
            if (isset(self::UNIT_TYPES[$bare])) {
                $out[] = self::UNIT_TYPES[$bare];
            } elseif (preg_match('/^\d+(st|nd|rd|th)$/i', $bare)) {
                $out[] = strtolower($bare);
            } elseif (preg_match('/^\d+$/', $bare)) {
                $out[] = $bare;
            } else {
                $out[] = self::titleWord($word);
            }
        }
        return implode(' ', $out);
    }

    /** Full delivery address as one spoken line. */
    public static function addressSpeech(array $delivery): string
    {
        $parts = [];
        $line1 = trim((string)($delivery['address_line_1'] ?? ''));
        if ($line1 !== '') {
            $parts[] = self::cleanStreet($line1);
        }
        $line2 = trim((string)($delivery['address_line_2'] ?? ''));
        if ($line2 !== '') {
            $parts[] = self::cleanUnit($line2);
        }
        $city = trim((string)($delivery['city'] ?? ''));
        if ($city !== '') {
            $parts[] = $city;
        }
        $state = trim((string)($delivery['state'] ?? ''));
        if ($state !== '') {
            $parts[] = self::stateName($state);
        }
        $zip = self::digits((string)($delivery['zip'] ?? ''));
        if ($zip !== '') {
            $parts[] = self::zipSpeech($zip);
        }
        return implode(', ', array_filter($parts, static fn ($p) => $p !== ''));
    }

    /** One-line display form of a delivery address. */
    public static function addressDisplay(array $delivery): string
    {
        $parts = [];
        $line1 = trim((string)($delivery['address_line_1'] ?? ''));
        $line2 = trim((string)($delivery['address_line_2'] ?? ''));
        if ($line1 !== '') {
            $parts[] = $line1;
        }
        if ($line2 !== '') {
            $parts[] = $line2;
        }
        $csz = trim(implode(' ', array_filter([
            trim((string)($delivery['city'] ?? '')),
            strtoupper(trim((string)($delivery['state'] ?? ''))),
            self::digits((string)($delivery['zip'] ?? '')),
        ])));
        if ($csz !== '') {
            $parts[] = $csz;
        }
        return implode(', ', $parts);
    }

    public static function stateName(string $state): string
    {
        $key = strtoupper(trim($state));
        return self::STATE_NAMES[$key] ?? strtoupper($state);
    }

    /* ------------------------------------------------------------------ */
    /* IDs, plans, statuses, cards                                         */
    /* ------------------------------------------------------------------ */

    /** Subscription / order numbers spoken one digit at a time. */
    public static function idSpeech(int|string|null $id): string
    {
        return self::spell(self::digits((string)$id));
    }

    public static function spell(string $digits): string
    {
        return implode(' ', str_split($digits));
    }

    public static function cardTypeSpeech(?string $type): string
    {
        $t = strtolower((string)$type);
        return match ($t) {
            'visa' => 'Visa',
            'mastercard' => 'Mastercard',
            'american-express', 'amex' => 'American Express',
            'discover' => 'Discover',
            default => 'credit card',
        };
    }

    /** Card brand from a number (digits only are ever inspected). */
    public static function cardType(string $number): string
    {
        $d = self::digits($number);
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

    /** Card label safe to read aloud: type + last four only. */
    public static function cardSpeech(array $card): string
    {
        $label = self::cardTypeSpeech($card['type'] ?? null);
        $last4 = (string)($card['last_four'] ?? '');
        if ($last4 !== '') {
            $label .= ' card ending ' . self::spell($last4);
        } else {
            $label .= ' card';
        }
        return $label;
    }

    public static function statusSpeech(?string $status): string
    {
        return match ($status) {
            'active' => 'active',
            'upcoming' => 'not started yet',
            'paused' => 'paused',
            'inactive' => 'ended',
            'canceled' => 'canceled',
            default => (string)$status,
        };
    }

    /* ------------------------------------------------------------------ */
    /* Speech transcript helpers                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Convert spoken number words in a transcript to digits, so
     * "one one two one nine" -> "1 1 2 1 9" and "fifty fifth" survives.
     * Handles zero-ninety-nine style combinations.
     */
    public static function speechToDigitString(string $speech): string
    {
        $words = preg_split('/\s+/', strtolower(trim($speech))) ?: [];
        $small = [
            'zero' => 0, 'oh' => 0, 'o' => 0,
            'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
            'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
            'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13,
            'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
            'eighteen' => 18, 'nineteen' => 19,
        ];
        $tens = [
            'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fourty' => 40,
            'fifty' => 50, 'sixty' => 60, 'seventy' => 70, 'eighty' => 80, 'ninety' => 90,
        ];
        $out = [];
        $n = count($words);
        for ($i = 0; $i < $n; $i++) {
            $w = preg_replace('/[^a-z0-9]/', '', $words[$i]) ?? '';
            if ($w === '') {
                continue;
            }
            if (isset($small[$w])) {
                $out[] = (string)$small[$w];
                continue;
            }
            if (isset($tens[$w])) {
                $val = $tens[$w];
                $next = $i + 1 < $n ? (preg_replace('/[^a-z0-9]/', '', $words[$i + 1]) ?? '') : '';
                if ($next !== '' && isset($small[$next]) && $small[$next] > 0 && $small[$next] < 10) {
                    $val += $small[$next];
                    $i++;
                }
                $out[] = (string)$val;
                continue;
            }
            $out[] = $w;
        }
        return implode(' ', $out);
    }

    /**
     * Did the caller say "skip" / "none" / "no" (etc.) instead of giving
     * a value? Handles punctuation and short phrases like "skip it".
     */
    public static function isSkip(string $speech): bool
    {
        $s = mb_strtolower(trim($speech));
        $s = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $s) ?? $s;
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        if ($s === '') {
            return false;
        }
        $whole = ['skip', 'skipping', 'skipped', 'none', 'no', 'nothing', 'without', 'nope', 'pass', 'cancel', 'next', 'nah', 'none thanks'];
        if (in_array($s, $whole, true)) {
            return true;
        }
        $phrases = ['skip', 'nothing', 'without one', 'no thanks', 'nope thanks', 'not today', 'pass on', 'i dont have', "i don't have", 'no promo', 'no code', 'no coupon'];
        foreach ($phrases as $phrase) {
            if (str_contains($s, $phrase)) {
                return true;
            }
        }
        return false;
    }

    /** Pull the first 10-digit US phone number out of a transcript. */
    public static function extractPhone(string $speech): ?string
    {
        $s = self::speechToDigitString($speech);
        $d = self::digits($s);
        if (strlen($d) === 11 && str_starts_with($d, '1')) {
            $d = substr($d, 1);
        }
        if (strlen($d) === 10) {
            return $d;
        }
        if (preg_match('/\b(\d{10})\b/', $d, $m)) {
            return $m[1];
        }
        return null;
    }

    /** Extract card number digits (13-19) from DTMF input. */
    public static function extractCardNumber(string $digits): ?string
    {
        $d = self::digits($digits);
        $len = strlen($d);
        if ($len >= 13 && $len <= 19) {
            return $d;
        }
        return null;
    }

    private static function titleWord(string $word): string
    {
        // Keep internal apostrophes/hyphens: o'brien-klein -> O'Brien-Klein.
        $segments = preg_split("/([-'])/", $word, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$word];
        foreach ($segments as $i => $seg) {
            if ($seg === '-' || $seg === "'") {
                continue;
            }
            $segments[$i] = ucfirst(strtolower($seg));
        }
        return implode('', $segments);
    }

    private static function dateTs(?string $date): ?int
    {
        $d = trim((string)$date);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m)) {
            return null;
        }
        $ts = mktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
        return $ts === false ? null : $ts;
    }
}
