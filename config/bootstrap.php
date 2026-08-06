<?php

declare(strict_types=1);

use App\Handlers\ShutdownHandler;
use DI\ContainerBuilder;
use Dotenv\Dotenv;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Factory\AppFactory;

/**
 * Builds a fully wired Slim application.
 *
 * Kept separate from public/index.php so the test suite can boot the exact
 * same application without going through the web server.
 */
return static function (): App {
    $rootPath = dirname(__DIR__);

    // In production, real environment variables are used and .env may be absent.
    if (file_exists($rootPath . '/.env')) {
        Dotenv::createImmutable($rootPath)->safeLoad();
    }

    $settings = require __DIR__ . '/settings.php';

    date_default_timezone_set($settings['app']['timezone']);

    $containerBuilder = new ContainerBuilder();
    $containerBuilder->addDefinitions(['settings' => $settings]);
    $containerBuilder->addDefinitions(__DIR__ . '/dependencies.php');

    if ($settings['app']['env'] === 'production') {
        $containerBuilder->enableCompilation($rootPath . '/storage/cache');
        $containerBuilder->writeProxiesToFile(true, $rootPath . '/storage/cache/proxies');
    }

    $container = $containerBuilder->build();

    AppFactory::setContainer($container);
    $app = AppFactory::create();
    $app->setBasePath($settings['app']['base_path']);

    // Fatal errors bypass the PSR-15 pipeline, so they get their own net.
    if (PHP_SAPI !== 'cli') {
        register_shutdown_function(new ShutdownHandler(
            (bool) $settings['error']['display_error_details'],
            $container->get(LoggerInterface::class),
        ));
    }

    (require __DIR__ . '/routes.php')($app);
    (require __DIR__ . '/middleware.php')($app);

    return $app;
};
