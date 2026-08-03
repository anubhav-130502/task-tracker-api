<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * End-to-end coverage of the authentication module against a real database.
 */
final class AuthTest extends DatabaseTestCase
{
    // ---------------------------------------------------------------- login

    public function testLoginReturnsATokenPairAndTheUser(): void
    {
        $this->createUser('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/login', [
            'email'    => 'ada@example.test',
            'password' => self::PASSWORD,
        ]);

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, true);

        self::assertSame('Bearer', $payload['data']['token_type']);
        self::assertNotEmpty($payload['data']['access_token']);
        self::assertNotEmpty($payload['data']['refresh_token']);
        self::assertGreaterThan(0, $payload['data']['expires_in']);
        self::assertSame('ada@example.test', $payload['data']['user']['email']);
        self::assertSame('employee', $payload['data']['user']['role']['slug']);
    }

    public function testLoginNeverLeaksThePasswordHash(): void
    {
        $this->createUser('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/login', [
            'email'    => 'ada@example.test',
            'password' => self::PASSWORD,
        ]);

        $response->getBody()->rewind();

        self::assertStringNotContainsString('password_hash', (string) $response->getBody());
        self::assertStringNotContainsString('$2y$', (string) $response->getBody());
    }

    public function testLoginWithWrongPasswordIsRejected(): void
    {
        $this->createUser('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/login', [
            'email'    => 'ada@example.test',
            'password' => 'WrongPassword1',
        ]);

        self::assertSame(401, $response->getStatusCode());
        $this->assertEnvelope($response, false);
    }

    public function testUnknownAndWrongPasswordGiveTheSameMessage(): void
    {
        $this->createUser('ada@example.test');

        $unknown = $this->decode($this->request('POST', '/api/v1/auth/login', [
            'email' => 'nobody@example.test', 'password' => 'WrongPassword1',
        ]));

        $wrong = $this->decode($this->request('POST', '/api/v1/auth/login', [
            'email' => 'ada@example.test', 'password' => 'WrongPassword1',
        ]));

        // Identical wording is what stops the endpoint enumerating accounts.
        self::assertSame($unknown['message'], $wrong['message']);
    }

    public function testSuspendedAccountCannotLogIn(): void
    {
        $this->createUser('banned@example.test', 'employee', 'suspended');

        $response = $this->request('POST', '/api/v1/auth/login', [
            'email'    => 'banned@example.test',
            'password' => self::PASSWORD,
        ]);

        self::assertSame(403, $response->getStatusCode());
        $this->assertEnvelope($response, false);
    }

    public function testLoginValidatesItsInput(): void
    {
        $response = $this->request('POST', '/api/v1/auth/login', ['email' => 'not-an-email']);

        self::assertSame(422, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, false);

        $fields = array_column($payload['errors'], 'field');
        self::assertContains('email', $fields);
        self::assertContains('password', $fields);
    }

    public function testLoginRecordsTheSessionAndLastLogin(): void
    {
        $id = $this->createUser('ada@example.test');

        $this->login('ada@example.test');

        self::assertSame(1, $this->activeSessionCount($id));

        $statement = $this->pdo()->prepare('SELECT last_login_at FROM users WHERE id = :id');
        $statement->execute(['id' => $id]);
        self::assertNotNull($statement->fetchColumn());
    }

    public function testRefreshTokenIsStoredOnlyAsAHash(): void
    {
        $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $stored = $this->pdo()->query('SELECT token_hash FROM refresh_tokens')->fetchColumn();

        self::assertNotSame($data['refresh_token'], $stored, 'The raw refresh token must never be stored.');
        self::assertSame(hash('sha256', $data['refresh_token']), $stored);
    }

    // -------------------------------------------------------------- refresh

    public function testRefreshRotatesTheTokenPair(): void
    {
        $this->createUser('ada@example.test');
        $first = $this->login('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/refresh', [
            'refresh_token' => $first['refresh_token'],
        ]);

        self::assertSame(200, $response->getStatusCode());
        $second = $this->assertEnvelope($response, true)['data'];

        self::assertNotSame($first['refresh_token'], $second['refresh_token'], 'Refresh must rotate the token.');
        self::assertNotEmpty($second['access_token']);
    }

    public function testRotatedRefreshTokenCannotBeUsedAgain(): void
    {
        $this->createUser('ada@example.test');
        $first = $this->login('ada@example.test');

        $this->request('POST', '/api/v1/auth/refresh', ['refresh_token' => $first['refresh_token']]);

        $replay = $this->request('POST', '/api/v1/auth/refresh', ['refresh_token' => $first['refresh_token']]);

        self::assertSame(401, $replay->getStatusCode());
        $this->assertEnvelope($replay, false);
    }

    public function testReusingARotatedTokenRevokesEverySession(): void
    {
        $id    = $this->createUser('ada@example.test');
        $first = $this->login('ada@example.test');

        $second = $this->decode(
            $this->request('POST', '/api/v1/auth/refresh', ['refresh_token' => $first['refresh_token']])
        )['data'];

        self::assertSame(1, $this->activeSessionCount($id));

        // Replaying the retired token is the signal that it leaked.
        $this->request('POST', '/api/v1/auth/refresh', ['refresh_token' => $first['refresh_token']]);

        self::assertSame(0, $this->activeSessionCount($id), 'Reuse detection must revoke all sessions.');

        // ...which means the thief's newer token is dead too.
        $after = $this->request('POST', '/api/v1/auth/refresh', ['refresh_token' => $second['refresh_token']]);
        self::assertSame(401, $after->getStatusCode());
    }

    public function testAnAccessTokenIsRejectedAtTheRefreshEndpoint(): void
    {
        $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/refresh', [
            'refresh_token' => $data['access_token'],
        ]);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testRefreshRequiresAToken(): void
    {
        $response = $this->request('POST', '/api/v1/auth/refresh', []);

        self::assertSame(422, $response->getStatusCode());
    }

    // ------------------------------------------------------------------ me

    public function testMeReturnsTheAuthenticatedUser(): void
    {
        $this->createUser('ada@example.test', 'manager');
        $data = $this->login('ada@example.test');

        $response = $this->request('GET', '/api/v1/auth/me', null, $this->bearer($data['access_token']));

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, true);

        self::assertSame('ada@example.test', $payload['data']['user']['email']);
        self::assertSame('manager', $payload['data']['user']['role']['slug']);
        self::assertArrayNotHasKey('password_hash', $payload['data']['user']);
    }

    public function testMeRequiresAToken(): void
    {
        $response = $this->request('GET', '/api/v1/auth/me');

        self::assertSame(401, $response->getStatusCode());
        $this->assertEnvelope($response, false);
    }

    public function testMeRejectsAMalformedAuthorizationHeader(): void
    {
        $response = $this->request('GET', '/api/v1/auth/me', null, ['Authorization' => 'Token abc123']);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testMeRejectsATamperedToken(): void
    {
        $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $response = $this->request('GET', '/api/v1/auth/me', null, $this->bearer($data['access_token'] . 'x'));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testSuspendingAUserInvalidatesTheirLiveAccessToken(): void
    {
        $id   = $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        // The JWT is still cryptographically valid, but the account is not.
        $this->pdo()->exec("UPDATE users SET status = 'suspended' WHERE id = {$id}");

        $response = $this->request('GET', '/api/v1/auth/me', null, $this->bearer($data['access_token']));

        self::assertSame(403, $response->getStatusCode());
    }

    public function testSoftDeletingAUserInvalidatesTheirLiveAccessToken(): void
    {
        $id   = $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $this->pdo()->exec("UPDATE users SET deleted_at = NOW() WHERE id = {$id}");

        $response = $this->request('GET', '/api/v1/auth/me', null, $this->bearer($data['access_token']));

        self::assertSame(401, $response->getStatusCode());
    }

    // -------------------------------------------------------------- logout

    public function testLogoutEndsTheSuppliedSession(): void
    {
        $id   = $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $response = $this->request(
            'POST',
            '/api/v1/auth/logout',
            ['refresh_token' => $data['refresh_token']],
            $this->bearer($data['access_token']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->activeSessionCount($id));

        $refresh = $this->request('POST', '/api/v1/auth/refresh', ['refresh_token' => $data['refresh_token']]);
        self::assertSame(401, $refresh->getStatusCode());
    }

    public function testLogoutWithoutATokenEndsEverySession(): void
    {
        $id = $this->createUser('ada@example.test');
        $this->login('ada@example.test');
        $second = $this->login('ada@example.test');

        self::assertSame(2, $this->activeSessionCount($id));

        $this->request('POST', '/api/v1/auth/logout', [], $this->bearer($second['access_token']));

        self::assertSame(0, $this->activeSessionCount($id));
    }

    public function testLogoutRequiresAuthentication(): void
    {
        $response = $this->request('POST', '/api/v1/auth/logout', []);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testOneUserCannotRevokeAnotherUsersSession(): void
    {
        $victimId = $this->createUser('victim@example.test');
        $victim   = $this->login('victim@example.test');

        $this->createUser('attacker@example.test');
        $attacker = $this->login('attacker@example.test');

        $this->request(
            'POST',
            '/api/v1/auth/logout',
            ['refresh_token' => $victim['refresh_token']],
            $this->bearer($attacker['access_token']),
        );

        self::assertSame(1, $this->activeSessionCount($victimId), 'The victim session must survive.');
    }

    // ----------------------------------------------------- forgot password

    public function testForgotPasswordIssuesAToken(): void
    {
        $this->createUser('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/forgot-password', ['email' => 'ada@example.test']);

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, true);

        self::assertArrayHasKey('reset_token', $payload['data']);
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());
    }

    public function testForgotPasswordStoresOnlyAHash(): void
    {
        $this->createUser('ada@example.test');

        $token  = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', [
            'email' => 'ada@example.test',
        ]))['data']['reset_token'];

        $stored = $this->pdo()->query('SELECT token_hash FROM password_resets')->fetchColumn();

        self::assertNotSame($token, $stored);
        self::assertSame(hash('sha256', $token), $stored);
    }

    public function testForgotPasswordDoesNotRevealWhetherAnAccountExists(): void
    {
        $this->createUser('ada@example.test');

        $known   = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', ['email' => 'ada@example.test']));
        $unknown = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', ['email' => 'ghost@example.test']));

        self::assertSame($known['message'], $unknown['message']);
        self::assertTrue($unknown['success']);
        self::assertArrayNotHasKey('reset_token', $unknown['data']);
    }

    public function testRequestingASecondLinkInvalidatesTheFirst(): void
    {
        $this->createUser('ada@example.test');

        $first = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', [
            'email' => 'ada@example.test',
        ]))['data']['reset_token'];

        $this->request('POST', '/api/v1/auth/forgot-password', ['email' => 'ada@example.test']);

        $response = $this->request('POST', '/api/v1/auth/reset-password', [
            'token'                 => $first,
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ]);

        self::assertSame(422, $response->getStatusCode());
    }

    // ------------------------------------------------------ reset password

    public function testResetPasswordChangesThePasswordAndRevokesSessions(): void
    {
        $id = $this->createUser('ada@example.test');
        $this->login('ada@example.test');

        self::assertSame(1, $this->activeSessionCount($id));

        $token = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', [
            'email' => 'ada@example.test',
        ]))['data']['reset_token'];

        $response = $this->request('POST', '/api/v1/auth/reset-password', [
            'token'                 => $token,
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ]);

        self::assertSame(200, $response->getStatusCode());
        $this->assertEnvelope($response, true);

        // Old sessions are gone, old password no longer works, new one does.
        self::assertSame(0, $this->activeSessionCount($id));

        $old = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'ada@example.test', 'password' => self::PASSWORD,
        ]);
        self::assertSame(401, $old->getStatusCode());

        $new = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'ada@example.test', 'password' => 'BrandNewPass1',
        ]);
        self::assertSame(200, $new->getStatusCode());
    }

    public function testAResetTokenIsSingleUse(): void
    {
        $this->createUser('ada@example.test');

        $token = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', [
            'email' => 'ada@example.test',
        ]))['data']['reset_token'];

        $body = [
            'token'                 => $token,
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ];

        self::assertSame(200, $this->request('POST', '/api/v1/auth/reset-password', $body)->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/v1/auth/reset-password', $body)->getStatusCode());
    }

    public function testResetPasswordRejectsAnUnknownToken(): void
    {
        $response = $this->request('POST', '/api/v1/auth/reset-password', [
            'token'                 => str_repeat('a', 64),
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ]);

        self::assertSame(422, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, false);
        self::assertContains('token', array_column($payload['errors'], 'field'));
    }

    public function testResetPasswordEnforcesThePasswordPolicy(): void
    {
        $this->createUser('ada@example.test');

        $token = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', [
            'email' => 'ada@example.test',
        ]))['data']['reset_token'];

        $response = $this->request('POST', '/api/v1/auth/reset-password', [
            'token'                 => $token,
            'password'              => 'weak',
            'password_confirmation' => 'weak',
        ]);

        self::assertSame(422, $response->getStatusCode());
        self::assertContains('password', array_column($this->decode($response)['errors'], 'field'));
    }

    public function testResetPasswordRequiresAMatchingConfirmation(): void
    {
        $this->createUser('ada@example.test');

        $token = $this->decode($this->request('POST', '/api/v1/auth/forgot-password', [
            'email' => 'ada@example.test',
        ]))['data']['reset_token'];

        $response = $this->request('POST', '/api/v1/auth/reset-password', [
            'token'                 => $token,
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'DifferentPass1',
        ]);

        self::assertSame(422, $response->getStatusCode());
    }

    // ----------------------------------------------------- change password

    public function testChangePasswordSwapsThePasswordAndReturnsFreshTokens(): void
    {
        $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/change-password', [
            'current_password'      => self::PASSWORD,
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ], $this->bearer($data['access_token']));

        self::assertSame(200, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, true);

        self::assertNotEmpty($payload['data']['access_token']);
        self::assertNotSame($data['refresh_token'], $payload['data']['refresh_token']);

        $login = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'ada@example.test', 'password' => 'BrandNewPass1',
        ]);
        self::assertSame(200, $login->getStatusCode());
    }

    public function testChangePasswordRevokesOtherSessions(): void
    {
        $id  = $this->createUser('ada@example.test');
        $old = $this->login('ada@example.test');
        $cur = $this->login('ada@example.test');

        self::assertSame(2, $this->activeSessionCount($id));

        $this->request('POST', '/api/v1/auth/change-password', [
            'current_password'      => self::PASSWORD,
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ], $this->bearer($cur['access_token']));

        // Both prior sessions revoked; only the freshly issued pair remains.
        self::assertSame(1, $this->activeSessionCount($id));

        $replay = $this->request('POST', '/api/v1/auth/refresh', ['refresh_token' => $old['refresh_token']]);
        self::assertSame(401, $replay->getStatusCode());
    }

    public function testChangePasswordRejectsAWrongCurrentPassword(): void
    {
        $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/change-password', [
            'current_password'      => 'NotMyPassword1',
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ], $this->bearer($data['access_token']));

        self::assertSame(422, $response->getStatusCode());
        $payload = $this->assertEnvelope($response, false);
        self::assertContains('current_password', array_column($payload['errors'], 'field'));
    }

    public function testChangePasswordRejectsReusingTheSamePassword(): void
    {
        $this->createUser('ada@example.test');
        $data = $this->login('ada@example.test');

        $response = $this->request('POST', '/api/v1/auth/change-password', [
            'current_password'      => self::PASSWORD,
            'password'              => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ], $this->bearer($data['access_token']));

        self::assertSame(422, $response->getStatusCode());
        self::assertContains('password', array_column($this->decode($response)['errors'], 'field'));
    }

    public function testChangePasswordRequiresAuthentication(): void
    {
        $response = $this->request('POST', '/api/v1/auth/change-password', [
            'current_password'      => self::PASSWORD,
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ]);

        self::assertSame(401, $response->getStatusCode());
    }
}
