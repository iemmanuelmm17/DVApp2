<?php
/**
 * Dee Voch Phone IVR - existing customer flow entry point.
 *
 * Point a separate "To Web" dial translation at this URL to run the
 * verification + account management flow on its own.
 */
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

use App\Ivr;

echo Ivr::runEntry('customer', $_REQUEST);
