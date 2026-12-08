<?php
/**
 * Interactive IVR simulator - talk to a running instance of the app the
 * way the NetSapiens Core Module does: read the XML, send Digits or a
 * SpeechResult to the action URL, repeat.
 *
 * Usage:
 *   php tools/ivr-sim.php [base-url] [entry]
 *
 *   base-url  default http://127.0.0.1:8080   (php -S 0.0.0.0:8080)
 *   entry     index.php | signup.php | customer.php  (default index.php)
 *
 * At the "You:" prompt:
 *   type digits        -> sent as Digits
 *   say: some words    -> sent as SpeechResult
 *   :quit              -> stop
 */
declare(strict_types=1);

require __DIR__ . '/simlib.php';

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$entryPoint = $argv[2] ?? 'index.php';

echo "Dee Voch IVR simulator\n";
echo "Target: {$base}/{$entryPoint}\n";
echo "Digits go as DTMF, 'say: ...' goes as speech input.\n\n";

$params = ['NmsAni' => '17185550199', 'NmsDnis' => '18005551234', 'OrigCallID' => 'sim-' . getmypid()];
$url = $base . '/' . $entryPoint;

while (true) {
    $xml = sim_http('GET', $url, $params);
    if ($xml === null) {
        fwrite(STDERR, "Request failed: {$url}\n");
        exit(1);
    }
    echo "--- system says ---\n" . sim_texts($xml) . "\n";
    if (sim_hangs_up($xml)) {
        echo "[call ended]\n";
        exit(0);
    }
    $next = sim_next($xml);
    if ($next === null) {
        echo "[no next action - call flow finished]\n";
        exit(0);
    }
    echo "[next: {$next['flow']}/{$next['step']}]\n";

    echo "You: ";
    $line = fgets(STDIN);
    if ($line === false) {
        exit(0);
    }
    $line = trim($line);
    if ($line === ':quit') {
        exit(0);
    }

    $params = ['flow' => $next['flow'], 'step' => $next['step'], 'sid' => $next['sid']];
    if (stripos($line, 'say:') === 0) {
        $params['SpeechResult'] = trim(substr($line, 4));
    } elseif ($line !== '') {
        $params['Digits'] = preg_replace('/\D+/', '', $line) ?? '';
    }
    $url = $base . '/' . $next['url'];
}

function sim_http(string $method, string $url, array $params): ?string
{
    if ($method === 'GET' && count($params) > 0) {
        // First call: params go as query string.
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
    }
    $context = stream_context_create(['http' => [
        'method' => $method === 'GET' && count($params) === 0 ? 'GET' : 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: text/xml\r\n",
        'content' => http_build_query($params),
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $body = @file_get_contents($url, false, $context);
    return $body === false ? null : $body;
}
