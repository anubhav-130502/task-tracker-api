<?php

declare(strict_types=1);

use App\Controllers\IndexController;
use App\Controllers\PasswordController;
use App\Database\Database;
use App\Middleware\CorsMiddleware;
use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\HealthService;
use App\Services\PasswordResetService;
use App\Services\PasswordService;
use App\Services\TokenService;
use App\Validators\ChangePasswordRequestValidator;
use App\Validators\ForgotPasswordRequestValidator;
use App\Validators\ResetPasswordRequestValidator;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Monolog\Processor\UidProcessor;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory;

/**
 * Container definitions.
 *
 * Anything not listed here is autowired by PHP-DI from its constructor type
 * hints, so controllers, services and repositories need no registration.
 */
return [
    LoggerInterface::class => static function (ContainerInterface $c): LoggerInterface {
        $config = $c->get('settings')['logger'];

        $logger = new Logger($config['name']);
        $logger->pushProcessor(new UidProcessor());
        $logger->pushProcessor(new PsrLogMessageProcessor());
        $logger->pushHandler(new StreamHandler(
            base_path($config['path']),
            Level::fromName($config['level']),
        ));

        return $logger;
    },

    ResponseFactoryInterface::class => static fn (): ResponseFactoryInterface => new ResponseFactory(),

    Database::class => static fn (ContainerInterface $c): Database => new Database($c->get('settings')['db']),

    // Convenience binding so repositories may type-hint PDO directly if preferred.
    PDO::class => static fn (ContainerInterface $c): PDO => $c->get(Database::class)->connection(),

    TokenService::class => static fn (ContainerInterface $c): TokenService => new TokenService($c->get('settings')['jwt']),

    PasswordService::class => static fn (ContainerInterface $c): PasswordService => new PasswordService(
        $c->get('settings')['security']['bcrypt_cost'],
    ),

    PasswordResetService::class => static function (ContainerInterface $c): PasswordResetService {
        $security = $c->get('settings')['security'];

        return new PasswordResetService(
            $c->get(UserRepository::class),
            $c->get(PasswordResetRepository::class),
            $c->get(PasswordService::class),
            $c->get(AuthService::class),
            $c->get(LoggerInterface::class),
            $security['password_reset_ttl'],
            $security['password_reset_throttle'],
        );
    },

    PasswordController::class => static fn (ContainerInterface $c): PasswordController => new PasswordController(
        $c->get(PasswordResetService::class),
        $c->get(ForgotPasswordRequestValidator::class),
        $c->get(ResetPasswordRequestValidator::class),
        $c->get(ChangePasswordRequestValidator::class),
        (bool) $c->get('settings')['security']['expose_reset_token'],
    ),

    CorsMiddleware::class => static fn (ContainerInterface $c): CorsMiddleware => new CorsMiddleware(
        $c->get(ResponseFactoryInterface::class),
        $c->get('settings')['cors'],
    ),

    HealthService::class => static function (ContainerInterface $c): HealthService {
        $settings = $c->get('settings');

        return new HealthService(
            $c->get(Database::class),
            $settings['app'] + ['db_driver' => $settings['db']['driver']],
        );
    },

    IndexController::class => static fn (ContainerInterface $c): IndexController => new IndexController(
        $c->get('settings')['app'],
    ),
];
