<?php
/** Portal home: land on the Features tab. */
declare(strict_types=1);

require __DIR__ . '/_layout.php';

portal_require_admin();
header('Location: features.php');
exit;
