<?php

declare(strict_types=1);

/**
 * Front controller - the single entry point for every HTTP request.
 *
 * The document root must point at this directory so that nothing outside
 * public/ (source, config, .env, logs) is reachable over the web.
 */

require __DIR__ . '/../vendor/autoload.php';

/** @var callable(): \Slim\App $bootstrap */
$bootstrap = require __DIR__ . '/../config/bootstrap.php';

$bootstrap()->run();
