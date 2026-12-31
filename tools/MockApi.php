<?php
/**
 * In-process mock of the Dee Voch Phone API for local development and
 * automated tests. Mirrors the documented endpoints and error codes.
 *
 * Test behaviour:
 *  - Any 6-digit verification code works except "000000".
 *  - Card 4111 1111 1111 1111 is accepted; every other card is declined
 *    on charges (like the real dev site).
 *  - Phone 718-555-0100 acts as a landline: SMS fails, email fallback works.
 *  - Phone 718-555-0177 has no email on file (email-only verification
 *    cannot reach the caller).
 *
 * THIS IS A DEV TOOL ONLY - never deploy it to production.
 */
declare(strict_types=1);

namespace App\Mock;

final class MockApi
{
    public static bool $persist = true;
    private static ?array $data = null;

    /* ---------------------------------------------------------------- */

    public static function reset(): void
    {
        self::$data = self::fixture();
        self::flush();
    }

    private static function &data(): array
    {
        if (self::$data === null) {
            $file = dirname(__DIR__) . '/tools/mock-data.json';
            if (self::$persist && is_file($file)) {
                $decoded = json_decode((string)file_get_contents($file), true);
                self::$data = is_array($decoded) ? $decoded : self::fixture();
            } else {
                self::$data = self::fixture();
            }
        }
        return self::$data;
    }

    private static function flush(): void
    {
        if (!self::$persist) {
            return;
        }
        $file = dirname(__DIR__) . '/tools/mock-data.json';
        @file_put_contents($file, json_encode(self::$data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    /** @return array{status:int, json:array} */
    public static function handle(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $data = &self::data();
        $path = '/' . trim($path, '/');
        $method = strtoupper($method);
        $sessionToken = self::headerValue($headers, 'X-Session-Token');
        $session = null;
        if ($sessionToken !== null) {
            $session = $data['sessions'][$sessionToken] ?? null;
            if ($session === null) {
                return self::err(401, 'session_required', 'Your session has expired. Please verify again.');
            }
        }

        /* ---- verification ---- */
        if ($method === 'POST' && $path === '/callers/lookup') {
            $phone = self::phone($body['phone'] ?? '');
            $accounts = array_values(array_filter($data['customers'], static fn ($c) => $c['phone'] === $phone));
            $hasEmail = false;
            foreach ($accounts as $account) {
                if (($account['email'] ?? null) !== null) {
                    $hasEmail = true;
                }
            }
            return self::ok([
                'phone' => $phone,
                'is_customer' => count($accounts) > 0,
                'accounts' => count($accounts),
                'has_email_on_file' => $hasEmail,
                'caller_id_sessions_allowed' => false,
            ]);
        }

        if ($method === 'POST' && $path === '/verifications') {
            $type = (string)($body['type'] ?? '');
            $value = self::phone($body['value'] ?? $body['email'] ?? '');
            $accounts = array_values(array_filter($data['customers'], static fn ($c) => $c['phone'] === $value));
            if (count($accounts) === 0) {
                return self::err(404, 'customer_not_found', 'We could not find an account for that information.');
            }
            $key = $type . ':' . $value;
            $recent = $data['code_sends'][$key] ?? [];
            $recent = array_values(array_filter($recent, static fn ($t) => $t > time() - 900));
            if (count($recent) >= 3) {
                return self::err(429, 'too_many_codes', 'Too many codes were requested. Please wait 15 minutes.');
            }
            $recent[] = time();
            $data['code_sends'][$key] = $recent;

            if ($type === 'phone' && $value === '7185550100') {
                return self::err(502, 'sms_failed', 'The text message could not be sent.');
            }
            if ($type === 'email' && !$accounts[0]['email']) {
                return self::err(404, 'customer_not_found', 'There is no email address on file.');
            }

            $id = bin2hex(random_bytes(16));
            $data['verifications'][$id] = [
                'value' => $value,
                'type' => $type,
                'attempts' => 0,
                'expires' => time() + 600,
            ];
            self::flush();
            return self::ok([
                'verification_id' => $id,
                'sent_to' => $type === 'email'
                    ? preg_replace('/^(.).*@/', '$1***@', (string)$accounts[0]['email'])
                    : '•••-•••-' . substr($value, -4),
                'expires_in_minutes' => 10,
            ]);
        }

        if ($method === 'POST' && preg_match('#^/verifications/([^/]+)/check$#', $path, $m)) {
            $verification = $data['verifications'][$m[1]] ?? null;
            if ($verification === null || $verification['expires'] < time()) {
                return self::err(410, 'code_expired', 'That code has expired. Please request a new one.');
            }
            $code = (string)($body['code'] ?? '');
            if ($code === '000000') {
                $verification['attempts']++;
                $data['verifications'][$m[1]] = $verification;
                self::flush();
                if ($verification['attempts'] >= 5) {
                    unset($data['verifications'][$m[1]]);
                    self::flush();
                    return self::err(410, 'code_expired', 'That code has expired. Please request a new one.');
                }
                return self::err(422, 'wrong_code', 'That code is not correct.', [
                    'attempts_left' => 5 - $verification['attempts'],
                ]);
            }
            if (!preg_match('/^\d{6}$/', $code)) {
                return self::err(422, 'wrong_code', 'That code is not correct.', ['attempts_left' => 4]);
            }

            $phone = (string)$verification['value'];
            $customers = array_values(array_filter($data['customers'], static fn ($c) => $c['phone'] === $phone));
            $token = bin2hex(random_bytes(24));
            $data['sessions'][$token] = [
                'phone' => $phone,
                'customer_ids' => array_map(static fn ($c) => $c['id'], $customers),
            ];
            unset($data['verifications'][$m[1]]);
            self::flush();
            return self::ok([
                'session_token' => $token,
                'expires_in_minutes' => 30,
                'verified_by' => $verification['type'] === 'email' ? 'email_code' : 'sms_code',
                'customers' => array_map(static fn ($c) => [
                    'id' => $c['id'],
                    'name' => $c['name'],
                    'active_subscriptions' => count(array_filter($c['subscriptions'], static fn ($s) => $s['status'] === 'active')),
                ], $customers),
            ]);
        }

        if ($method === 'POST' && $path === '/sessions/caller-id') {
            return self::err(403, 'caller_id_not_trusted', 'Caller ID verification is not enabled.');
        }

        if ($method === 'GET' && $path === '/session') {
            return self::ok(self::sessionBody($data, $session));
        }

        if ($method === 'DELETE' && $path === '/session') {
            if ($sessionToken !== null) {
                unset($data['sessions'][$sessionToken]);
                self::flush();
            }
            return self::ok(['closed' => true]);
        }

        /* ---- everything below needs a session ---- */
        if ($session === null) {
            return self::err(401, 'session_required', 'Please verify who is calling first.');
        }

        /* ---- customer ---- */
        if (preg_match('#^/customers/(\d+)$#', $path, $m)) {
            $ci = self::customerIndex($data, (int)$m[1], $session);
            if (isset($ci['error'])) {
                return $ci;
            }
            $customer = &$data['customers'][$ci['index']];
            if ($method === 'GET') {
                return self::ok(self::profile($customer));
            }
            if ($method === 'PATCH') {
                foreach (['name', 'email', 'phone', 'secondary_phone', 'newsletter'] as $field) {
                    if (array_key_exists($field, (array)$body)) {
                        $customer[$field] = $body[$field];
                    }
                }
                self::flush();
                return self::ok(self::profile($customer));
            }
        }

        /* ---- subscriptions ---- */
        if (preg_match('#^/customers/(\d+)/subscriptions$#', $path, $m)) {
            $ci = self::customerIndex($data, (int)$m[1], $session);
            if (isset($ci['error'])) {
                return $ci;
            }
            $customer = &$data['customers'][$ci['index']];
            if ($method === 'GET') {
                $subs = array_map(static fn ($s) => self::subDetail($s, true), $customer['subscriptions']);
                usort($subs, static fn ($a, $b) => ($b['id'] ?? 0) <=> ($a['id'] ?? 0));
                return self::ok($subs);
            }
            if ($method === 'POST') {
                return self::order($data, $customer, (array)$body);
            }
        }

        if (preg_match('#^/customers/(\d+)/subscriptions/(\d+)(/renew|/card|/renewal)?$#', $path, $m)) {
            $ci = self::customerIndex($data, (int)$m[1], $session);
            if (isset($ci['error'])) {
                return $ci;
            }
            $customer = &$data['customers'][$ci['index']];
            $subIndex = self::subIndex($customer, (int)$m[2]);
            if ($subIndex === null) {
                return self::err(404, 'not_found', 'We could not find that subscription.');
            }
            $sub = &$customer['subscriptions'][$subIndex];
            $tail = $m[3] ?? '';

            if ($tail === '' && $method === 'GET') {
                return self::ok(self::subDetail($sub, true));
            }
            if ($tail === '' && $method === 'PATCH') {
                if ($sub['status'] === 'canceled') {
                    return self::err(409, 'subscription_canceled', 'This subscription is canceled. Please call the office.');
                }
                if (isset($body['delivery'])) {
                    $delivery = array_merge($sub['delivery'], $body['delivery']);
                    if (isset($delivery['zip']) && !isset($data['zones'][$delivery['zip']])) {
                        return self::err(422, 'zip_not_served', 'We do not deliver to that zip code.');
                    }
                    $sub['delivery'] = $delivery;
                    $warnings = [];
                    if (($delivery['zip'] ?? '') !== '10952') {
                        $warnings[] = 'The new address is in the ' . ($data['zones'][$delivery['zip']]['zone']['name'] ?? 'other') . ' delivery area; renewals will be at that area\'s price.';
                    }
                    $warnings[] = 'It is past this week\'s cutoff, so this week\'s issue may still go to the old address.';
                    self::flush();
                    return ['status' => 200, 'json' => [
                        'data' => self::subDetail($sub, true),
                        'warnings' => $warnings,
                    ]];
                }
                if (array_key_exists('auto_renew', (array)$body)) {
                    if (in_array($sub['status'], ['inactive', 'canceled'], true)) {
                        return self::err(409, 'cannot_change_auto_renew', 'This subscription has ended. Renew it first.');
                    }
                    if (($sub['plan']['cycle_id'] ?? 0) === 6 && empty($body['auto_renew'])) {
                        return self::err(409, 'auto_renew_required', 'The Monthly plan always renews automatically.');
                    }
                    if (!empty($body['auto_renew']) && empty($sub['card'])) {
                        return self::err(409, 'card_required', 'Automatic renewal needs a card on the subscription.');
                    }
                    $sub['auto_renew'] = (bool)$body['auto_renew'];
                    self::flush();
                    return self::ok(self::subDetail($sub, true));
                }
                return self::err(422, 'invalid_input', 'Nothing to change.');
            }
            if ($tail === '/card' && $method === 'PUT') {
                $card = self::resolveCard($data, $customer, (array)$body);
                if (isset($card['error'])) {
                    return $card;
                }
                $sub['payment_type'] = 'Credit Card';
                $sub['card'] = $card;
                self::flush();
                return self::ok(self::subDetail($sub, true));
            }
            if ($tail === '/renewal' && $method === 'GET') {
                if ($sub['status'] !== 'inactive') {
                    return self::err(409, 'cannot_renew', 'Only ended subscriptions can be renewed.');
                }
                if (empty($sub['card'])) {
                    return self::err(409, 'card_required', 'There is no card on this subscription. Put a card on it first.');
                }
                $warnings = [];
                if (!empty($sub['card']['expired'])) {
                    $warnings[] = 'The card on this subscription has expired and will probably be declined. Put a new card on it first.';
                }
                return ['status' => 200, 'json' => [
                    'data' => [
                        'subscription_id' => $sub['id'],
                        'plan' => $sub['plan']['name'],
                        'price' => $sub['renewal_price'],
                        'currency' => 'USD',
                        'promo' => null,
                        'start' => self::nextMonday(),
                        'end' => date('Y-m-d', strtotime(self::nextMonday() . ' +52 weeks -2 days')),
                        'card' => $sub['card'],
                        'warnings' => $warnings,
                    ],
                ]];
            }
            if ($tail === '/renew' && $method === 'POST') {
                if ($sub['status'] !== 'inactive') {
                    return self::err(409, 'cannot_renew', 'Only ended subscriptions can be renewed.');
                }
                if (($body['expected_amount'] ?? null) != $sub['renewal_price']) {
                    return self::err(409, 'price_changed', 'The price has changed.', [
                        'quote' => [
                            'price' => $sub['renewal_price'],
                            'currency' => 'USD',
                        ],
                    ]);
                }
                $charge = self::charge($data, $customer, $sub['card'] ?? []);
                if ($charge !== null) {
                    return $charge;
                }
                $sub['status'] = 'active';
                $sub['end'] = date('Y-m-d', strtotime(self::nextMonday() . ' +52 weeks -2 days'));
                if (!empty($body['auto_renew'])) {
                    $sub['auto_renew'] = true;
                }
                $order = ['id' => random_int(20000, 29999), 'amount' => $sub['renewal_price']];
                $sub['orders'][] = $order + ['date' => date('Y-m-d'), 'promo' => null, 'payment_type' => 'Credit Card'];
                self::flush();
                return self::ok(['subscription' => self::subDetail($sub, true), 'order' => $order]);
            }
        }

        /* ---- cards ---- */
        if (preg_match('#^/customers/(\d+)/cards$#', $path, $m)) {
            $ci = self::customerIndex($data, (int)$m[1], $session);
            if (isset($ci['error'])) {
                return $ci;
            }
            $customer = &$data['customers'][$ci['index']];
            if ($method === 'GET') {
                return self::ok(array_values($customer['cards']));
            }
            if ($method === 'POST') {
                $card = self::resolveCard($data, $customer, (array)$body);
                if (isset($card['error'])) {
                    return $card;
                }
                return self::ok($card);
            }
        }

        if (preg_match('#^/customers/(\d+)/cards/(\d+)$#', $path, $m) && $method === 'DELETE') {
            $ci = self::customerIndex($data, (int)$m[1], $session);
            if (isset($ci['error'])) {
                return $ci;
            }
            $customer = &$data['customers'][$ci['index']];
            $cardId = (int)$m[2];
            foreach ($customer['subscriptions'] as $sub) {
                if ((int)($sub['card']['id'] ?? 0) === $cardId) {
                    return self::err(409, 'card_in_use', 'A subscription still pays with this card. Put another card on it first.');
                }
            }
            foreach ($customer['cards'] as $i => $card) {
                if ((int)$card['id'] === $cardId) {
                    unset($customer['cards'][$i]);
                    $customer['cards'] = array_values($customer['cards']);
                    self::flush();
                    return self::ok(['deleted' => true]);
                }
            }
            return self::err(404, 'not_found', 'We could not find that card.');
        }

        return self::err(404, 'not_found', 'We could not find that.');
    }

    /* ---------------------------------------------------------------- */
    /* Public helpers also used for direct in-process test calls          */
    /* ---------------------------------------------------------------- */

    public static function zones(string $zip): array
    {
        $data = self::data();
        return isset($data['zones'][$zip]) ? self::ok($data['zones'][$zip]) : self::err(404, 'zip_not_served', 'We do not deliver to that zip code.');
    }

    public static function promo(string $code, array $query = []): array
    {
        $data = self::data();
        $code = strtoupper($code);
        $promo = $data['promos'][$code] ?? null;
        if ($promo === null) {
            return self::err(404, 'promo_not_found', 'We do not know that promotion code.');
        }
        return self::ok($promo);
    }

    public static function terms(): array
    {
        return self::ok(['text' =>
            "When signing up to a subscription plan, you will be charged the full amount of the subscription package.\n\n"
            . "Subscriptions cannot be canceled and/or refunded. Delivery dates and prices may change with notice.\n\n"
            . "By placing an order you agree to these terms and to the privacy policy."]);
    }

    /* ---------------------------------------------------------------- */
    /* Routing shims for the HTTP server and the test transport           */
    /* ---------------------------------------------------------------- */

    /** Route a raw HTTP call (used by mock-api.php and test transports). */
    public static function http(string $method, string $url, ?string $bodyJson = null, array $headers = []): array
    {
        $parts = parse_url($url);
        $path = (string)($parts['path'] ?? '/');
        // Strip the API prefix if present.
        $path = (string)preg_replace('#^/api/phone/v1#', '', $path);
        parse_str((string)($parts['query'] ?? ''), $query);

        if ($method === 'GET' && preg_match('#^/zippopotam/([^/]+)$#', $path, $m)) {
            // zippopotam.us-shaped response for local ZIP-lookup testing.
            $zone = self::zones(urldecode($m[1]));
            if ($zone['status'] === 200) {
                $response = self::ok(['places' => [[
                    'place name' => $zone['json']['data']['city'],
                    'state' => $zone['json']['data']['state'],
                ]]]);
            } else {
                $response = self::err(404, 'not_found', 'zip not found');
            }
        } elseif ($method === 'GET' && preg_match('#^/zones/([^/]+)$#', $path, $m)) {
            $response = self::zones(urldecode($m[1]));
        } elseif ($method === 'GET' && preg_match('#^/promos/([^/]+)$#', $path, $m)) {
            $response = self::promo(urldecode($m[1]), $query);
        } elseif ($method === 'GET' && $path === '/terms') {
            $response = self::terms();
        } elseif ($method === 'POST' && $path === '/quote') {
            $response = self::quote((array)json_decode((string)$bodyJson, true));
        } elseif ($method === 'POST' && $path === '/signups') {
            $response = self::signup((array)json_decode((string)$bodyJson, true));
        } else {
            $response = self::handle($method, $path, json_decode((string)$bodyJson, true), $headers);
        }

        return ['status' => $response['status'], 'json' => $response['json']];
    }

    /* ---------------------------------------------------------------- */
    /* Internals                                                         */
    /* ---------------------------------------------------------------- */

    private static function quote(array $body): array
    {
        $data = self::data();
        $subs = [];
        $total = 0;
        $isNew = empty($body['customer_id']);
        foreach ((array)($body['subscriptions'] ?? []) as $i => $draft) {
            $zip = (string)($draft['zip'] ?? '');
            $zone = $data['zones'][$zip] ?? null;
            if ($zone === null) {
                return self::err(422, 'zip_not_served', 'We do not deliver to that zip code.');
            }
            $plan = null;
            foreach ($zone['plans'] as $candidate) {
                if ((int)$candidate['cycle_id'] === (int)($draft['cycle_id'] ?? 0)) {
                    $plan = $candidate;
                }
            }
            if ($plan === null) {
                return self::err(422, 'plan_not_offered', 'That plan is not offered in this area.');
            }
            $price = (float)$plan['price'];
            $discount = null;
            $promoNote = null;
            $code = strtoupper((string)($body['promo_code'] ?? ''));
            if ($code !== '') {
                $promo = $data['promos'][$code] ?? null;
                if ($promo !== null && !empty($promo['valid'])) {
                    $off = (float)$promo['discount']['amount'];
                    $price = $promo['discount']['type'] === 'percent'
                        ? round($price * (1 - $off / 100), 2)
                        : max(0, $price - $off);
                    $discount = ['name' => $promo['name'], 'code' => $code, 'new_customer_discount' => false];
                } elseif ($promo !== null) {
                    $promoNote = (string)($promo['reason'] ?? 'The code does not apply.');
                }
            }
            $total += $price;
            $subs[] = [
                'index' => $i,
                'zone' => $zone['zone'],
                'plan' => ['cycle_id' => $plan['cycle_id'], 'name' => $plan['name'], 'publications' => $plan['publications']],
                'start' => $draft['start'] ?? $zone['first_start_week'],
                'end' => date('Y-m-d', strtotime(($draft['start'] ?? $zone['first_start_week']) . ' +' . $plan['weeks'] . ' weeks -2 days')),
                'auto_renew' => (bool)($draft['auto_renew'] ?? !empty($plan['auto_renew_required'])),
                'free_gift' => null,
                'price_before_discount' => (float)$plan['price'],
                'price' => $price,
                'discount' => $discount,
                'promo_note' => $promoNote,
            ];
        }
        return self::ok([
            'is_new_customer' => $isNew,
            'currency' => 'USD',
            'subscriptions' => $subs,
            'total' => $total,
            'card_required' => true,
        ]);
    }

    private static function signup(array $body): array
    {
        $data = &self::data();
        $phone = self::phone((string)($body['customer']['phone'] ?? ''));
        foreach ($data['customers'] as $customer) {
            if ($customer['phone'] === $phone) {
                return self::err(409, 'customer_exists', 'This phone number already has an account.');
            }
        }

        $cardFields = (array)($body['card'] ?? []);
        $tempHolder = ['cards' => [], 'id' => 0];
        $card = self::resolveCard($data, $tempHolder, $cardFields);
        if (isset($card['error'])) {
            return $card;
        }

        // Price check BEFORE any charge.
        $quote = self::quote(array_merge($body, ['customer_id' => null]));
        $expected = (float)($body['expected_total'] ?? 0);
        $total = (float)($quote['json']['data']['total'] ?? 0);
        if (($body['expected_total'] ?? null) !== null && abs($expected - $total) > 0.001) {
            return self::err(409, 'price_changed', 'The price has changed.', ['quote' => $quote['json']['data']]);
        }

        $charge = self::charge($data, null, $card);
        if ($charge !== null) {
            return $charge;
        }

        $id = random_int(5600, 5999);
        $customer = [
            'id' => $id,
            'name' => (string)($body['customer']['name'] ?? ''),
            'phone' => $phone,
            'email' => $body['customer']['email'] ?? null,
            'secondary_phone' => $body['customer']['secondary_phone'] ?? null,
            'newsletter' => (bool)($body['newsletter'] ?? false),
            'cards' => [$card],
            'subscriptions' => [],
        ];
        foreach ((array)($body['subscriptions'] ?? []) as $draft) {
            $customer['subscriptions'][] = self::makeSub($data, $draft, $card, $id);
        }
        $data['customers'][] = $customer;
        $token = bin2hex(random_bytes(24));
        $data['sessions'][$token] = ['phone' => $phone, 'customer_ids' => [$id]];
        self::flush();

        return self::ok([
            'complete' => true,
            'customer' => ['id' => $id, 'name' => $customer['name'], 'phone' => $phone, 'email' => $customer['email']],
            'card' => $card,
            'subscriptions' => array_map(static fn ($s) => self::subDetail($s, true), $customer['subscriptions']),
            'total_charged' => $total,
            'session_token' => $token,
        ]);
    }

    private static function order(array &$data, array &$customer, array $body): array
    {
        $card = self::resolveCard($data, $customer, (array)($body['card'] ?? []));
        if (isset($card['error'])) {
            return $card;
        }
        $charge = self::charge($data, $customer, $card);
        if ($charge !== null) {
            return $charge;
        }
        $subs = [];
        foreach ((array)($body['subscriptions'] ?? []) as $draft) {
            $sub = self::makeSub($data, $draft, $card, $customer['id']);
            $customer['subscriptions'][] = $sub;
            $subs[] = self::subDetail($sub, true);
        }
        self::flush();
        return self::ok(['subscriptions' => $subs, 'complete' => true]);
    }

    private static function makeSub(array &$data, array $draft, array $card, int $customerId): array
    {
        $zip = (string)($draft['zip'] ?? '');
        $zone = $data['zones'][$zip] ?? null;
        $plan = null;
        foreach (($zone['plans'] ?? []) as $candidate) {
            if ((int)$candidate['cycle_id'] === (int)($draft['cycle_id'] ?? 0)) {
                $plan = $candidate;
            }
        }
        $start = (string)($draft['start'] ?? ($zone['first_start_week'] ?? date('Y-m-d')));
        $weeks = (int)($plan['weeks'] ?? 52);
        return [
            'id' => random_int(250000, 259999),
            'customer_id' => $customerId,
            'status' => $start > date('Y-m-d') ? 'upcoming' : 'active',
            'plan' => [
                'cycle_id' => (int)($plan['cycle_id'] ?? 2),
                'name' => (string)($plan['name'] ?? '1 Year'),
                'publications' => (int)($plan['publications'] ?? 50),
                'weeks' => $weeks,
                'auto_renew_required' => !empty($plan['auto_renew_required']),
            ],
            'start' => $start,
            'end' => date('Y-m-d', strtotime($start . ' +' . $weeks . ' weeks -2 days')),
            'paused' => null,
            'auto_renew' => (bool)($draft['auto_renew'] ?? false),
            'next_renewal_date' => !empty($draft['auto_renew']) ? date('Y-m-d', strtotime($start . ' +' . $weeks . ' weeks -2 days +2 days')) : null,
            'renewal_price' => (float)($plan['price'] ?? 399),
            'renewal_promo' => null,
            'currency' => 'USD',
            'zone' => $zone['zone'] ?? ['id' => 0, 'name' => 'Unknown'],
            'delivery' => array_merge([
                'name' => $draft['delivery']['name'] ?? '',
                'address_line_1' => '',
                'address_line_2' => '',
                'city' => (string)($zone['city'] ?? ''),
                'state' => (string)($zone['state'] ?? ''),
                'zip' => $zip,
            ], (array)($draft['delivery'] ?? [])),
            'is_gift' => !empty($draft['is_gift']),
            'gift_note' => $draft['gift_note'] ?? null,
            'free_gift' => null,
            'payment_type' => 'Credit Card',
            'card' => $card,
            'orders' => [],
        ];
    }

    private static function resolveCard(array &$data, array &$customer, array $payload): mixed
    {
        if (isset($payload['card_id'])) {
            foreach ($customer['cards'] as $card) {
                if ((int)$card['id'] === (int)$payload['card_id']) {
                    return $card;
                }
            }
            return self::err(422, 'card_invalid', 'That saved card was not found.');
        }
        $card = (array)(!empty($payload['number']) ? $payload : ($payload['card'] ?? []));
        $number = preg_replace('/\D+/', '', (string)($card['number'] ?? '')) ?? '';
        if (strlen($number) < 13 || strlen($number) > 19) {
            return self::err(422, 'card_invalid', 'The card number is not valid.');
        }
        if (!preg_match('/^\d{2}\/?\d{2}$/', (string)($card['expires'] ?? ''))) {
            return self::err(422, 'card_invalid', 'The card expiration is not valid.');
        }
        $expires = preg_replace('/\D+/', '', (string)$card['expires']) ?? '';
        // Reuse an existing copy instead of duplicating.
        foreach ($customer['cards'] as $existing) {
            if ($existing['last_four'] === substr($number, -4)) {
                return $existing;
            }
        }
        $new = [
            'id' => random_int(9000, 9999),
            'type' => self::cardType($number),
            'last_four' => substr($number, -4),
            'expires' => substr($expires, 0, 2) . '/' . substr($expires, 2, 2),
            'expired' => false,
            'zip' => (string)($card['zip'] ?? ''),
        ];
        $customer['cards'][] = $new;
        return $new;
    }

    /** Returns an error array on decline, or null when the charge is fine. */
    private static function charge(array &$data, ?array $customer, array $card): ?array
    {
        $last4 = (string)($card['last_four'] ?? '');
        if ($last4 !== '1111') {
            return self::err(402, 'card_declined', 'The card was declined: Card Declined: Insufficient funds');
        }
        return null;
    }

    private static function cardType(string $number): string
    {
        if (preg_match('/^3[47]/', $number)) {
            return 'american-express';
        }
        if (preg_match('/^4/', $number)) {
            return 'visa';
        }
        if (preg_match('/^6/', $number)) {
            return 'discover';
        }
        return 'mastercard';
    }

    /**
     * Locate a customer the session may access.
     * @return array{index:int}|array{error:array}
     */
    private static function customerIndex(array &$data, int $id, ?array $session): array
    {
        foreach ($data['customers'] as $i => $customer) {
            if ($customer['id'] === $id) {
                if ($session !== null && !in_array($id, $session['customer_ids'], true)) {
                    return self::err(403, 'not_your_account', 'This account is not part of your session.');
                }
                return ['index' => $i];
            }
        }
        return self::err(404, 'not_found', 'We could not find that customer.');
    }

    private static function subIndex(array $customer, int $subId): ?int
    {
        foreach ($customer['subscriptions'] as $i => $sub) {
            if ($sub['id'] === $subId) {
                return $i;
            }
        }
        return null;
    }

    private static function subDetail(array $sub, bool $full = false): array
    {
        $detail = [
            'id' => $sub['id'],
            'customer_id' => $sub['customer_id'],
            'status' => $sub['status'],
            'plan' => $full ? $sub['plan'] : $sub['plan']['name'],
            'delivery_name' => $sub['delivery']['name'] ?? null,
            'address' => trim(($sub['delivery']['address_line_1'] ?? '') . ' ' . ($sub['delivery']['address_line_2'] ?? '')) . ', ' . ($sub['delivery']['city'] ?? '') . ', ' . ($sub['delivery']['state'] ?? '') . ' ' . ($sub['delivery']['zip'] ?? ''),
            'start' => $sub['start'],
            'end' => $sub['end'],
            'auto_renew' => $sub['auto_renew'],
        ];
        if (!$full) {
            return $detail;
        }
        return [
            'id' => $sub['id'],
            'customer_id' => $sub['customer_id'],
            'status' => $sub['status'],
            'plan' => $sub['plan'],
            'start' => $sub['start'],
            'end' => $sub['end'],
            'paused' => $sub['paused'],
            'auto_renew' => $sub['auto_renew'],
            'next_renewal_date' => $sub['next_renewal_date'],
            'renewal_price' => $sub['renewal_price'],
            'renewal_promo' => $sub['renewal_promo'],
            'currency' => $sub['currency'],
            'zone' => $sub['zone'],
            'delivery' => $sub['delivery'],
            'is_gift' => $sub['is_gift'],
            'gift_note' => $sub['gift_note'],
            'free_gift' => $sub['free_gift'],
            'payment_type' => $sub['payment_type'],
            'card' => $sub['card'],
            'can' => [
                'change_address' => $sub['status'] !== 'canceled',
                'change_auto_renew' => !in_array($sub['status'], ['inactive', 'canceled'], true),
                'change_card' => $sub['status'] !== 'canceled',
                'renew_now' => $sub['status'] === 'inactive',
            ],
            'orders' => $sub['orders'],
        ];
    }

    private static function profile(array $customer): array
    {
        return [
            'id' => $customer['id'],
            'name' => $customer['name'],
            'phone' => $customer['phone'],
            'secondary_phone' => $customer['secondary_phone'] ?? null,
            'email' => $customer['email'] ?? null,
            'newsletter' => !empty($customer['newsletter']),
            'subscriptions' => array_map(static fn ($s) => self::subDetail($s, false), $customer['subscriptions']),
            'cards' => array_values($customer['cards']),
        ];
    }

    private static function sessionBody(array $data, ?array $session): array
    {
        $customers = [];
        foreach (($session['customer_ids'] ?? []) as $id) {
            foreach ($data['customers'] as $customer) {
                if ($customer['id'] === $id) {
                    $customers[] = [
                        'id' => $customer['id'],
                        'name' => $customer['name'],
                        'active_subscriptions' => count(array_filter($customer['subscriptions'], static fn ($s) => $s['status'] === 'active')),
                    ];
                }
            }
        }
        return [
            'expires_in_minutes' => 30,
            'verified_by' => 'sms_code',
            'customers' => $customers,
        ];
    }

    private static function phone(string $value): string
    {
        $d = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($d) === 11 && str_starts_with($d, '1')) {
            $d = substr($d, 1);
        }
        return $d;
    }

    private static function nextMonday(): string
    {
        return date('Y-m-d', strtotime('monday next week'));
    }

    private static function ok(array $data, array $warnings = []): array
    {
        $json = ['data' => $data];
        if ($warnings !== []) {
            $json['warnings'] = $warnings;
        }
        return ['status' => 200, 'json' => $json];
    }

    private static function err(int $status, string $code, string $message, array $extra = []): array
    {
        return ['status' => $status, 'json' => ['error' => array_merge([
            'code' => $code,
            'message' => $message,
        ], $extra)]];
    }

    private static function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $header) {
            if (stripos($header, $name . ':') === 0) {
                return trim(substr($header, strlen($name) + 1));
            }
        }
        return null;
    }

    /* ---------------------------------------------------------------- */
    /* Fixture                                                           */
    /* ---------------------------------------------------------------- */

    private static function fixture(): array
    {
        $zones = [];
        foreach ([
            ['11219', 11, 'Boro Park', 'Brooklyn', 'NY', 209, 399, 749, 34],
            ['10952', 12, 'Monsey', 'Monsey', 'NY', 209, 399, 749, 34],
            ['10001', 3, 'Manhattan', 'New York', 'NY', 219, 419, 789, 36],
        ] as [$zip, $id, $name, $city, $state, $p6, $p1, $p2, $pm]) {
            $zones[$zip] = [
                'zip' => $zip,
                'zone' => ['id' => $id, 'name' => $name],
                'city' => $city,
                'state' => $state,
                'country' => 'US',
                'currency' => 'USD',
                'plans' => [
                    ['cycle_id' => 1, 'name' => '6 Months', 'publications' => 25, 'weeks' => 26, 'price' => $p6, 'percent_saved' => null, 'auto_renew_required' => false, 'free_gifts' => []],
                    ['cycle_id' => 2, 'name' => '1 Year', 'publications' => 50, 'weeks' => 52, 'price' => $p1, 'percent_saved' => null, 'auto_renew_required' => false, 'free_gifts' => []],
                    ['cycle_id' => 3, 'name' => '2 Years', 'publications' => 100, 'weeks' => 104, 'price' => $p2, 'percent_saved' => null, 'auto_renew_required' => false, 'free_gifts' => []],
                    ['cycle_id' => 6, 'name' => 'Monthly', 'publications' => 4, 'weeks' => 4, 'price' => $pm, 'percent_saved' => null, 'auto_renew_required' => true, 'free_gifts' => []],
                ],
                'start_weeks' => [
                    ['date' => date('Y-m-d', strtotime('monday next week')), 'label' => 'Parshat Toldot'],
                    ['date' => date('Y-m-d', strtotime('monday next week +7 days')), 'label' => 'Parshat Vayetzei'],
                ],
                'first_start_week' => date('Y-m-d', strtotime('monday next week')),
            ];
        }

        return [
            'code_sends' => [],
            'verifications' => [],
            'sessions' => [],
            'zones' => $zones,
            'promos' => [
                'CHANUKAH26' => [
                    'code' => 'CHANUKAH26',
                    'name' => 'Chanukah sale',
                    'valid' => true,
                    'reason' => null,
                    'discount' => ['type' => 'percent', 'amount' => '20.00'],
                    'new_customers_only' => false,
                    'ends' => '2026-12-22',
                ],
                'SUKKOT50' => [
                    'code' => 'SUKKOT50',
                    'name' => 'Sukkot special',
                    'valid' => false,
                    'reason' => 'The promo code SUKKOT50 has expired.',
                    'discount' => ['type' => 'fixed', 'amount' => '50.00'],
                    'new_customers_only' => false,
                    'ends' => '2026-10-20',
                ],
            ],
            'customers' => [
                [
                    'id' => 34,
                    'name' => 'Yossi Klein',
                    'phone' => '7185550199',
                    'email' => 'yklein@example.com',
                    'secondary_phone' => null,
                    'newsletter' => false,
                    'cards' => [
                        ['id' => 8617, 'type' => 'mastercard', 'last_four' => '4861', 'expires' => '09 / 29', 'expired' => false, 'zip' => '10952'],
                        ['id' => 3735, 'type' => 'american-express', 'last_four' => '1001', 'expires' => '05 / 26', 'expired' => true, 'zip' => '10952'],
                    ],
                    'subscriptions' => [
                        [
                            'id' => 250905,
                            'customer_id' => 34,
                            'status' => 'active',
                            'plan' => ['cycle_id' => 2, 'name' => '1 Year', 'publications' => 50, 'weeks' => 52, 'auto_renew_required' => false],
                            'start' => '2026-05-18',
                            'end' => '2027-05-16',
                            'paused' => null,
                            'auto_renew' => true,
                            'next_renewal_date' => '2027-05-17',
                            'renewal_price' => 399,
                            'renewal_promo' => null,
                            'currency' => 'USD',
                            'zone' => ['id' => 12, 'name' => 'Monsey'],
                            'delivery' => [
                                'name' => 'Yossi Klein',
                                'address_line_1' => '12 Maple Ave',
                                'address_line_2' => '#3',
                                'city' => 'Monsey',
                                'state' => 'NY',
                                'zip' => '10952',
                            ],
                            'is_gift' => false,
                            'gift_note' => null,
                            'free_gift' => null,
                            'payment_type' => 'Credit Card',
                            'card' => ['id' => 8617, 'type' => 'mastercard', 'last_four' => '4861', 'expires' => '09 / 29', 'expired' => false, 'zip' => '10952'],
                            'orders' => [],
                        ],
                        [
                            'id' => 235808,
                            'customer_id' => 34,
                            'status' => 'inactive',
                            'plan' => ['cycle_id' => 2, 'name' => '1 Year', 'publications' => 50, 'weeks' => 52, 'auto_renew_required' => false],
                            'start' => '2020-12-21',
                            'end' => '2025-03-16',
                            'paused' => null,
                            'auto_renew' => false,
                            'next_renewal_date' => null,
                            'renewal_price' => 399,
                            'renewal_promo' => null,
                            'currency' => 'USD',
                            'zone' => ['id' => 12, 'name' => 'Monsey'],
                            'delivery' => [
                                'name' => 'Yossi Klein',
                                'address_line_1' => '12 Maple Ave',
                                'address_line_2' => '#3',
                                'city' => 'Monsey',
                                'state' => 'NY',
                                'zip' => '10952',
                            ],
                            'is_gift' => false,
                            'gift_note' => null,
                            'free_gift' => null,
                            'payment_type' => 'Credit Card',
                            'card' => ['id' => 3735, 'type' => 'american-express', 'last_four' => '1001', 'expires' => '05 / 26', 'expired' => true, 'zip' => '10952'],
                            'orders' => [
                                ['id' => 5410, 'date' => '2024-03-04', 'amount' => 399, 'promo' => null, 'payment_type' => 'Credit Card'],
                                ['id' => 3753, 'date' => '2023-03-21', 'amount' => 399, 'promo' => null, 'payment_type' => 'Credit Card'],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 43,
                    'name' => 'Rivky Klein',
                    'phone' => '7185550199',
                    'email' => 'rklein@example.com',
                    'secondary_phone' => null,
                    'newsletter' => false,
                    'cards' => [],
                    'subscriptions' => [
                        [
                            'id' => 260001,
                            'customer_id' => 43,
                            'status' => 'active',
                            'plan' => ['cycle_id' => 6, 'name' => 'Monthly', 'publications' => 4, 'weeks' => 4, 'auto_renew_required' => true],
                            'start' => '2026-09-07',
                            'end' => '2027-09-05',
                            'paused' => null,
                            'auto_renew' => true,
                            'next_renewal_date' => '2027-09-06',
                            'renewal_price' => 34,
                            'renewal_promo' => null,
                            'currency' => 'USD',
                            'zone' => ['id' => 12, 'name' => 'Monsey'],
                            'delivery' => [
                                'name' => 'Rivky Klein',
                                'address_line_1' => '12 Maple Ave',
                                'address_line_2' => '#3',
                                'city' => 'Monsey',
                                'state' => 'NY',
                                'zip' => '10952',
                            ],
                            'is_gift' => false,
                            'gift_note' => null,
                            'free_gift' => null,
                            'payment_type' => 'Credit Card',
                            'card' => ['id' => 8617, 'type' => 'mastercard', 'last_four' => '4861', 'expires' => '09 / 29', 'expired' => false, 'zip' => '10952'],
                            'orders' => [],
                        ],
                    ],
                ],
                [
                    'id' => 55,
                    'name' => 'Moishe Landline',
                    'phone' => '7185550100',
                    'email' => 'moishe@example.com',
                    'secondary_phone' => null,
                    'newsletter' => false,
                    'cards' => [],
                    'subscriptions' => [],
                ],
                [
                    // No email on file: email-only verification cannot
                    // reach this caller, so they go to the office.
                    'id' => 66,
                    'name' => 'Ned Noemail',
                    'phone' => '7185550177',
                    'email' => null,
                    'secondary_phone' => null,
                    'newsletter' => false,
                    'cards' => [],
                    'subscriptions' => [],
                ],
            ],
        ];
    }
}
