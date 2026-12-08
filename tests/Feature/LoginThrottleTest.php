<?php

declare(strict_types=1);

namespace Tests\Feature;

use Psr\Http\Message\ResponseInterface;
use Tests\DatabaseTestCase;

/**
 * Login throttling must stop guessing without letting an attacker lock a
 * real user out of their own account (defaults: 5 failures per account per
 * IP, 20 per IP, 50 per account across all IPs, in a 15-minute window).
 */
final class LoginThrottleTest extends DatabaseTestCase
{
    private const ATTACKER = '203.0.113.66';
    private const VICTIM   = '198.51.100.7';

    private function attempt(string $email, string $password, string $ip): ResponseInterface
    {
        return $this->request(
            'POST',
            '/api/v1/auth/login',
            ['email' => $email, 'password' => $password],
            [],
            ['REMOTE_ADDR' => $ip],
        );
    }

    private function failTimes(int $times, string $email, string $ip): void
    {
        for ($i = 0; $i < $times; $i++) {
            self::assertSame(401, $this->attempt($email, 'WrongPassword1', $ip)->getStatusCode(), "attempt {$i}");
        }
    }

    public function testFiveFailuresBlockThatAccountFromThatIp(): void
    {
        $this->createUser('ada@example.test');

        $this->failTimes(5, 'ada@example.test', self::ATTACKER);

        // Even the right password is refused from the attacking IP now.
        self::assertSame(429, $this->attempt('ada@example.test', self::PASSWORD, self::ATTACKER)->getStatusCode());
    }

    public function testAnAttackerCannotLockTheRealUserOut(): void
    {
        $this->createUser('ada@example.test');

        $this->failTimes(5, 'ada@example.test', self::ATTACKER);

        // The owner, from their own machine, still gets in.
        self::assertSame(200, $this->attempt('ada@example.test', self::PASSWORD, self::VICTIM)->getStatusCode());
    }

    public function testSuccessfulLoginsDoNotCountTowardTheIpLimit(): void
    {
        // A busy office behind one NAT address: many people signing in
        // successfully must never trip the per-IP limit (20).
        for ($i = 0; $i < 25; $i++) {
            $this->createUser("user{$i}@example.test");
            self::assertSame(200, $this->attempt("user{$i}@example.test", self::PASSWORD, self::VICTIM)->getStatusCode(), "user {$i}");
        }
    }

    public function testTheIpLimitStopsSprayingManyAccounts(): void
    {
        for ($i = 0; $i < 20; $i++) {
            self::assertSame(401, $this->attempt("nobody{$i}@example.test", 'WrongPassword1', self::ATTACKER)->getStatusCode());
        }

        self::assertSame(429, $this->attempt('another@example.test', 'WrongPassword1', self::ATTACKER)->getStatusCode());
    }

    public function testLoggingIntoYourOwnAccountDoesNotResetTheIpLimit(): void
    {
        $this->createUser('attacker@example.test');

        for ($i = 0; $i < 19; $i++) {
            $this->attempt("victim{$i}@example.test", 'WrongPassword1', self::ATTACKER);
        }

        // Previously this cleared the IP bucket, buying another 20 guesses.
        self::assertSame(200, $this->attempt('attacker@example.test', self::PASSWORD, self::ATTACKER)->getStatusCode());

        $this->attempt('victim19@example.test', 'WrongPassword1', self::ATTACKER);
        self::assertSame(429, $this->attempt('victim20@example.test', 'WrongPassword1', self::ATTACKER)->getStatusCode());
    }

    public function testADistributedAttackOnOneAccountIsEventuallyStopped(): void
    {
        $this->createUser('ada@example.test');

        // 50 failures spread over 25 IPs - each IP stays under its own limits.
        for ($i = 0; $i < 50; $i++) {
            $this->attempt('ada@example.test', 'WrongPassword1', '192.0.2.' . ($i % 25 + 1));
        }

        self::assertSame(429, $this->attempt('ada@example.test', self::PASSWORD, '192.0.2.200')->getStatusCode());
    }

    public function testASuccessfulLoginResetsThatAccountsCounter(): void
    {
        $this->createUser('ada@example.test');

        $this->failTimes(4, 'ada@example.test', self::VICTIM);
        self::assertSame(200, $this->attempt('ada@example.test', self::PASSWORD, self::VICTIM)->getStatusCode());

        // A fresh allowance of 5 failures, not 1.
        $this->failTimes(5, 'ada@example.test', self::VICTIM);
    }

    public function testAVeryLongEmailDoesNotBreakLogin(): void
    {
        $email = str_repeat('a', 240) . '@example.test';

        $status = $this->attempt($email, 'WrongPassword1', self::ATTACKER)->getStatusCode();

        // 401 (unknown account) or 422 (validator rejects the length) - never a 500.
        self::assertContains($status, [401, 422]);
    }
}
