<?php
/**
 * Admin portal shared layout, auth guard and CSRF helpers.
 * The portal is for administrators only.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config;

const DVPORTAL_SESSION = 'dvportal_admin';

function portal_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(DVPORTAL_SESSION);
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function portal_require_admin(): void
{
    portal_start_session();
    if (empty($_SESSION['admin_user'])) {
        header('Location: login.php');
        exit;
    }
}

function portal_csrf_token(): string
{
    portal_start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return (string)$_SESSION['csrf'];
}

function portal_check_csrf(): void
{
    portal_start_session();
    $sent = (string)($_POST['csrf'] ?? '');
    if (!hash_equals((string)($_SESSION['csrf'] ?? ''), $sent)) {
        http_response_code(403);
        exit('Invalid CSRF token. Go back and try again.');
    }
}

function portal_flash_set(string $message, string $type = 'ok'): void
{
    portal_start_session();
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function portal_flash_take(): ?array
{
    portal_start_session();
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function portal_e(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function portal_header(string $title, string $active = ''): void
{
    portal_start_session();
    $flash = portal_flash_take();
    $user = (string)($_SESSION['admin_user'] ?? '');
    $defaultPw = Config::usingDefaultAdminPassword();
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= portal_e($title) ?> · <?= portal_e(Config::get('ivr.company_name', 'Dee Voch')) ?> IVR</title>
<link rel="stylesheet" href="assets/portal.css">
</head>
<body>
<header class="topbar">
  <div class="brand">
    <span class="logo">☎</span>
    <div>
      <strong><?= portal_e(Config::get('ivr.company_name', 'Dee Voch')) ?> IVR</strong>
      <small>Admin portal</small>
    </div>
  </div>
  <nav class="tabs">
    <a href="features.php" class="<?= $active === 'features' ? 'active' : '' ?>">Features</a>
    <a href="scripts.php" class="<?= $active === 'scripts' ? 'active' : '' ?>">Scripts</a>
    <a href="settings.php" class="<?= $active === 'settings' ? 'active' : '' ?>">Settings</a>
  </nav>
  <div class="userbox">
    <span><?= portal_e($user) ?></span>
    <a class="btn btn-ghost" href="logout.php">Log out</a>
  </div>
</header>
<?php if ($defaultPw): ?>
<div class="banner banner-warn">You are still using the initial admin password. Please <a href="settings.php">change it now</a>.</div>
<?php endif; ?>
<?php if ($flash !== null): ?>
<div class="banner banner-<?= portal_e((string)$flash['type']) ?>"><?= portal_e((string)$flash['message']) ?></div>
<?php endif; ?>
<main class="wrap">
<?php
}

function portal_footer(): void
{
    ?>
</main>
<footer class="foot">Dee Voch Phone IVR v<?= portal_e(\App\Config::VERSION) ?> · NetSapiens Web Responder · Card data is never stored or shown here.</footer>
</body>
</html>
    <?php
}

/** Throttled login attempts (per IP) in var/login-attempts.json. */
function portal_login_throttled(): bool
{
    $file = DVAPP_VAR . '/login-attempts.json';
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    $data = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $entry = $data[$ip] ?? ['count' => 0, 'until' => 0];
    return (int)$entry['until'] > time();
}

function portal_login_fail(): void
{
    $file = DVAPP_VAR . '/login-attempts.json';
    if (!is_dir(DVAPP_VAR)) {
        @mkdir(DVAPP_VAR, 0775, true);
    }
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    $data = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    $count = (int)($data[$ip]['count'] ?? 0) + 1;
    $data[$ip] = ['count' => $count, 'until' => $count >= 5 ? time() + 300 : 0];
    @file_put_contents($file, json_encode($data), LOCK_EX);
}

function portal_login_ok(): void
{
    $file = DVAPP_VAR . '/login-attempts.json';
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    $data = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
    unset($data[$ip]);
    @file_put_contents($file, json_encode($data), LOCK_EX);
}
