<?php
/**
 * Admin login. One administrator account, configured in Settings.
 */
declare(strict_types=1);

require __DIR__ . '/_layout.php';

use App\Config;

portal_start_session();

if (!empty($_SESSION['admin_user'])) {
    header('Location: features.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    portal_check_csrf();
    if (portal_login_throttled()) {
        $error = 'Too many failed attempts. Please wait 5 minutes and try again.';
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $okUser = hash_equals((string)Config::get('admin.username', 'admin'), $username);
        $okPass = password_verify($password, (string)Config::get('admin.password_hash', ''));
        if ($okUser && $okPass) {
            session_regenerate_id(true);
            $_SESSION['admin_user'] = $username;
            portal_login_ok();
            header('Location: features.php');
            exit;
        }
        portal_login_fail();
        $error = 'Wrong username or password.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Log in · <?= portal_e(Config::get('ivr.company_name', 'Dee Voch')) ?> IVR</title>
<link rel="stylesheet" href="assets/portal.css">
</head>
<body class="login-body">
<div class="login-card">
  <div class="brand brand-center">
    <span class="logo">☎</span>
    <div>
      <strong><?= portal_e(Config::get('ivr.company_name', 'Dee Voch')) ?> IVR</strong>
      <small>Admin portal</small>
    </div>
  </div>
  <?php if ($error !== ''): ?>
    <div class="banner banner-err"><?= portal_e($error) ?></div>
  <?php endif; ?>
  <?php if (Config::usingDefaultAdminPassword()): ?>
    <div class="banner banner-warn">Initial credentials: <b>admin</b> / <b>changeme</b> — change the password after you log in.</div>
  <?php endif; ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= portal_e(portal_csrf_token()) ?>">
    <label>Username
      <input type="text" name="username" required autofocus>
    </label>
    <label>Password
      <input type="password" name="password" required>
    </label>
    <button class="btn btn-primary btn-block" type="submit">Log in</button>
  </form>
</div>
</body>
</html>
