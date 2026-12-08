<?php
/**
 * Dee Voch Phone IVR - main Web Responder entry point.
 *
 * Configure this URL as the "To Web" dial translation target for the
 * main number. A browser visit shows a short status page instead.
 */
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

use App\Ivr;

// Browser splash (not for the phone switch).
$accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
if (($_REQUEST['NmsAni'] ?? null) === null && str_contains($accept, 'text/html')) {
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    $company = htmlspecialchars(Ivr::company(), ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$company} Phone IVR</title>
<style>
  body { font-family: system-ui, -apple-system, Segoe UI, sans-serif; background:#0f172a; color:#e2e8f0;
         display:flex; align-items:center; justify-content:center; min-height:100vh; margin:0; }
  .card { background:#1e293b; border-radius:16px; padding:2.5rem 3rem; max-width:520px; box-shadow:0 20px 50px rgba(0,0,0,.4); }
  h1 { margin:0 0 .5rem; font-size:1.6rem; }
  p { line-height:1.6; color:#94a3b8; margin:.4rem 0; }
  code { background:#0f172a; padding:.15rem .45rem; border-radius:6px; color:#7dd3fc; }
  a { color:#7dd3fc; }
</style>
</head>
<body>
  <div class="card">
    <h1>{$company} Phone IVR</h1>
    <p>This is the NetSapiens Web Responder endpoint. It answers phone calls with XML and is not meant to be opened in a browser.</p>
    <p>Entry points: <code>index.php</code> (main menu), <code>signup.php</code> (sign-up flow), <code>customer.php</code> (existing customer flow).</p>
    <p>Manage features, scripts and settings in the <a href="portal/">admin portal</a>.</p>
  </div>
</body>
</html>
HTML;
    exit;
}

echo Ivr::runEntry('index', $_REQUEST);
