<?php
/**
 * Dee Voch Phone IVR - sign-up flow entry point.
 *
 * Point a separate "To Web" dial translation at this URL to run the new
 * customer sign-up flow on its own.
 */
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

use App\Ivr;

echo Ivr::runEntry('signup', $_REQUEST);
