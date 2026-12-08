<?php
/**
 * Dee Voch Phone IVR - Gather callback endpoint.
 *
 * Every <Gather>/<Say action> posts back here with the flow, step and
 * call session id (sid) in the query string.
 */
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

use App\Ivr;

echo Ivr::handleStep($_REQUEST);
