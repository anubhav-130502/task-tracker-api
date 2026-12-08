<?php

declare(strict_types=1);

use App\Controllers\IndexController;
use App\Controllers\PasswordController;
use App\Database\Database;
use App\Helpers\RefreshTokenCookie;
use App\Middleware\CorsMiddleware;
use App\Repositories\MailQueueRepository;
use App\Repositories\PasswordResetRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\RefreshTokenRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\HealthService;
use App\Services\MailService;
use App\Services\PasswordResetService;
use App\Services\PasswordService;
use App\Services\RateLimiterService;
use App\Services\SettingsService;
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

    RefreshTokenCookie::class => static fn (ContainerInterface $c): RefreshTokenCookie => new RefreshTokenCookie(
        $c->get('settings')['jwt']['refresh_cookie'] + [
            'lifetime' => $c->get('settings')['jwt']['refresh_ttl'],
            'app_url'  => $c->get('settings')['app']['url'],
        ],
    ),

    PasswordService::class => static fn (ContainerInterface $c): PasswordService => new PasswordService(
        $c->get('settings')['security']['bcrypt_cost'],
    ),

    AuthService::class => static function (ContainerInterface $c): AuthService {
        $security = $c->get('settings')['security'];

        return new AuthService(
            $c->get(UserRepository::class),
            $c->get(RefreshTokenRepository::class),
            $c->get(TokenService::class),
            $c->get(PasswordService::class),
            $c->get(LoggerInterface::class),
            $c->get(RateLimiterService::class),
            $c->get(PermissionRepository::class),
            $security['login_max_attempts_per_account'],
            $security['login_max_attempts_per_ip'],
            $security['throttle_window'],
            $security['login_max_attempts_per_account_global'],
        );
    },

    PasswordResetService::class => static function (ContainerInterface $c): PasswordResetService {
        $security = $c->get('settings')['security'];

        return new PasswordResetService(
            $c->get(UserRepository::class),
            $c->get(PasswordResetRepository::class),
            $c->get(PasswordService::class),
            $c->get(AuthService::class),
            $c->get(MailService::class),
            $c->get(LoggerInterface::class),
            $security['password_reset_ttl'],
            $security['password_reset_throttle'],
            $c->get(RateLimiterService::class),
            $security['password_reset_max_attempts_per_ip'],
            $security['throttle_window'],
        );
    },

    PasswordController::class => static fn (ContainerInterface $c): PasswordController => new PasswordController(
        $c->get(PasswordResetService::class),
        $c->get(ForgotPasswordRequestValidator::class),
        $c->get(ResetPasswordRequestValidator::class),
        $c->get(ChangePasswordRequestValidator::class),
        (bool) $c->get('settings')['security']['expose_reset_token'],
        $c->get(RefreshTokenCookie::class),
    ),

    // .env supplies the starting values; any row saved in the `settings`
    // table (via the Settings page) overrides them - see SettingsService
    // and SettingsRepository::forGroup(). A fresh install with no rows yet
    // behaves exactly as it did before this table existed.
    MailService::class => static function (ContainerInterface $c): MailService {
        $defaults = $c->get('settings')['mail'];
        $override = $c->get(SettingsRepository::class)->forGroup('smtp');

        return new MailService(
            $override + $defaults,
            $c->get(LoggerInterface::class),
            $c->get(MailQueueRepository::class),
        );
    },

    SettingsService::class => static function (ContainerInterface $c): SettingsService {
        $mail = $c->get('settings')['mail'];
        $app  = $c->get('settings')['app'];

        return new SettingsService(
            $c->get(SettingsRepository::class),
            $c->get(MailService::class),
            $c->get(PermissionRepository::class),
            $mail,
            [
                'name'          => $app['name'],
                'support_email' => $mail['from_address'],
                'timezone'      => $app['timezone'],
            ],
        );
    },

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
