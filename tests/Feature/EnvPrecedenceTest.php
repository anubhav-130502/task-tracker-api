<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Helpers\Env;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for configuration precedence.
 *
 * Under the web SAPI (variables_order = "GPCS") $_ENV and $_SERVER do not carry
 * real environment variables, so phpdotenv fills them with .env values. If
 * Env::get() consulted $_ENV first, a stale .env on a production server would
 * silently override injected secrets. Real environment must always win.
 */
final class EnvPrecedenceTest extends TestCase
{
    private const KEY = 'TT_ENV_PRECEDENCE_PROBE';

    protected function tearDown(): void
    {
        putenv(self::KEY);
        unset($_ENV[self::KEY], $_SERVER[self::KEY]);

        parent::tearDown();
    }

    public function testRealEnvironmentBeatsDotEnvValues(): void
    {
        // getenv() = the real environment; $_ENV = where phpdotenv puts .env.
        putenv(self::KEY . '=from-real-environment');
        $_ENV[self::KEY]    = 'from-dotenv-file';
        $_SERVER[self::KEY] = 'from-dotenv-file';

        self::assertSame('from-real-environment', Env::get(self::KEY));
    }

    public function testFallsBackToDotEnvWhenNoRealVariableExists(): void
    {
        putenv(self::KEY);
        $_ENV[self::KEY] = 'from-dotenv-file';

        self::assertSame('from-dotenv-file', Env::get(self::KEY));
    }

    public function testFallsBackToTheDefaultWhenNothingIsSet(): void
    {
        putenv(self::KEY);
        unset($_ENV[self::KEY], $_SERVER[self::KEY]);

        self::assertSame('fallback', Env::get(self::KEY, 'fallback'));
    }

    public function testCoercesScalarsFromTheRealEnvironment(): void
    {
        putenv(self::KEY . '=true');
        self::assertTrue(Env::get(self::KEY));

        putenv(self::KEY . '=false');
        self::assertFalse(Env::get(self::KEY));

        // "null" is an EXPLICIT null, distinct from an unset variable: the
        // default applies only when nothing is set at all.
        putenv(self::KEY . '=null');
        self::assertNull(Env::get(self::KEY, 'default'));
    }

    public function testBoolAndIntHelpersReadTheRealEnvironment(): void
    {
        putenv(self::KEY . '=1');
        self::assertTrue(Env::bool(self::KEY));

        putenv(self::KEY . '=42');
        self::assertSame(42, Env::int(self::KEY));
    }

    public function testListSplitsAndTrimsCommaSeparatedValues(): void
    {
        putenv(self::KEY . '= a , b ,, c ');

        self::assertSame(['a', 'b', 'c'], Env::list(self::KEY));
    }
}
