<?php
/** Log out of the admin portal. */
declare(strict_types=1);

require __DIR__ . '/_layout.php';

portal_start_session();
$_SESSION = [];
session_destroy();
header('Location: login.php');
exit;
