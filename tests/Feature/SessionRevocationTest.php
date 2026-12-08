<?php

declare(strict_types=1);

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Tests\DatabaseTestCase;

/**
 * Ending sessions must end the ACCESS tokens already handed out, not only the
 * refresh tokens - and tokens minted for another audience are refused.
 */
final class SessionRevocationTest extends DatabaseTestCase
{
    private function me(string $accessToken): int
    {
        return $this->request('GET', '/api/v1/auth/me', null, $this->bearer($accessToken))->getStatusCode();
    }

    public function testChangingThePasswordEndsOtherSessionsButNotTheNewOne(): void
    {
        $this->createUser('user@example.test');
        $laptop = $this->login('user@example.test');
        $phone  = $this->login('user@example.test');

        $changed = $this->request('POST', '/api/v1/auth/change-password', [
            'current_password'      => self::PASSWORD,
            'password'              => 'N3w-Passw0rd!x',
            'password_confirmation' => 'N3w-Passw0rd!x',
        ], $this->bearer($laptop['access_token']));
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());

        $fresh = $this->decode($changed)['data'];

        // The phone's access token used to keep working for up to an hour.
        self::assertSame(401, $this->me($phone['access_token']));
        self::assertSame(401, $this->me($laptop['access_token']));
        // The pair handed back by the change itself must work right away.
        self::assertSame(200, $this->me((string) $fresh['access_token']));
    }

    public function testSigningOutEverywhereEndsAccessTokensImmediately(): void
    {
        $this->createUser('user@example.test');
        $a = $this->login('user@example.test');
        $b = $this->login('user@example.test');

        $logout = $this->request('POST', '/api/v1/auth/logout', [], $this->bearer($a['access_token']));
        self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());

        self::assertSame(401, $this->me($b['access_token']));
    }

    public function testSigningOutOneSessionLeavesTheOthersWorking(): void
    {
        $this->createUser('user@example.test');
        $a = $this->login('user@example.test');
        $b = $this->login('user@example.test');

        $this->request('POST', '/api/v1/auth/logout', ['refresh_token' => $a['refresh_token']], $this->bearer($a['access_token']));

        self::assertSame(200, $this->me($b['access_token']));
    }

    public function testASignInAfterRevocationWorksNormally(): void
    {
        $this->createUser('user@example.test');
        $old = $this->login('user@example.test');
        $this->request('POST', '/api/v1/auth/logout', [], $this->bearer($old['access_token']));

        self::assertSame(200, $this->me($this->login('user@example.test')['access_token']));
    }

    public function testATokenForAnotherAudienceIsRefused(): void
    {
        $id     = $this->createUser('user@example.test');
        $config = $this->app()->getContainer()->get('settings')['jwt'];
        $now    = time();

        $token = JWT::encode([
            'iss'  => $config['issuer'],
            'aud'  => 'some-other-app',
            'iat'  => $now,
            'nbf'  => $now,
            'exp'  => $now + 600,
            'jti'  => bin2hex(random_bytes(16)),
            'type' => 'access',
            'sub'  => $id,
        ], (string) $config['secret'], (string) $config['algo']);

        self::assertSame(401, $this->me($token));
    }
}
