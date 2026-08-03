<?php

declare(strict_types=1);

use App\Handlers\HttpErrorHandler;
use App\Middleware\CorsMiddleware;
use App\Middleware\JsonBodyParserMiddleware;
use App\Middleware\RequestIdMiddleware;
use Psr\Log\LoggerInterface;
use Slim\App;

/**
 * The middleware pipeline.
 *
 * Slim runs middleware LIFO - the LAST one added is the OUTERMOST. The
 * resulting request flow is:
 *
 *   CORS -> RequestId -> ErrorHandling -> Routing -> JsonBodyParser -> route
 *
 * CORS sits outside the error handler on purpose: without that, an exception
 * would short-circuit past it and the browser would report a CORS failure
 * instead of showing the real error.
 */
return static function (App $app): void {
    $container = $app->getContainer();
    $settings  = $container->get('settings');

    // Innermost: only runs once a route has matched.
    $app->add(JsonBodyParserMiddleware::class);

    $app->addRoutingMiddleware();

    $errorMiddleware = $app->addErrorMiddleware(
        (bool) $settings['error']['display_error_details'],
        (bool) $settings['error']['log_errors'],
        (bool) $settings['error']['log_error_details'],
        $container->get(LoggerInterface::class),
    );

    $errorMiddleware->setDefaultErrorHandler(new HttpErrorHandler(
        $app->getCallableResolver(),
        $app->getResponseFactory(),
        $container->get(LoggerInterface::class),
    ));

    // Outermost: these must decorate every response, errors included.
    $app->add(RequestIdMiddleware::class);
    $app->add(CorsMiddleware::class);
};
