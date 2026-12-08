<?php
/**
 * Dev mock of the Dee Voch Phone API - HTTP router.
 *
 * Run with:  php -S 127.0.0.1:8099 tools/mock-api.php
 * then set the "API base URL" in the portal to http://127.0.0.1:8099/api/phone/v1
 *
 * DEV TOOL ONLY - never deploy to production.
 */
declare(strict_types=1);

require __DIR__ . '/MockApi.php';

use App\Mock\MockApi;

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$body = file_get_contents('php://input') ?: null;

// Collect request headers (X-Session-Token etc.).
$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $name = trim(str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5))))));
        $headers[] = $name . ': ' . $value;
    }
}

$response = MockApi::http($method, $uri, $body, $headers);

http_response_code($response['status']);
echo json_encode($response['json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
