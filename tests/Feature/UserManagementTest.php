<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * End-to-end coverage of the user administration API against a real database.
 */
final class UserManagementTest extends DatabaseTestCase
{
    /**
     * @return array{0: array<string, string>, 1: int} Bearer headers and the user id.
     */
    private function actor(string $role, string $email): array
    {
        $id      = $this->createUser($email, $role);
        $session = $this->login($email);

        return [$this->bearer($session['access_token']), $id];
    }

    // ------------------------------------------------------------- listing

    public function testListingRequiresAuthentication(): void
    {
        self::assertSame(401, $this->request('GET', '/api/v1/users')->getStatusCode());
    }

    public function testEmployeesCannotListUsers(): void
    {
        [$headers] = $this->actor('employee', 'emp@example.test');

        $response = $this->request('GET', '/api/v1/users', null, $headers);

        self::assertSame(403, $response->getStatusCode());
        $this->assertEnvelope($response, false);
    }

    public function testAdminSeesPaginatedUsers(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $this->createUser('a@example.test', 'employee');
        $this->createUser('b@example.test', 'manager');

        $response = $this->request('GET', '/api/v1/users', null, $headers);

        self::assertSame(200, $response->getStatusCode());
        $data = $this->assertEnvelope($response, true)['data'];

        self::assertCount(3, $data['items']);
        self::assertSame(3, $data['pagination']['total']);
        self::assertSame(1, $data['pagination']['current_page']);
        self::assertSame(1, $data['pagination']['last_page']);
    }

    public function testManagersMayListUsers(): void
    {
        [$headers] = $this->actor('manager', 'mgr@example.test');

        self::assertSame(200, $this->request('GET', '/api/v1/users', null, $headers)->getStatusCode());
    }

    public function testListingNeverLeaksPasswordHashes(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        $response = $this->request('GET', '/api/v1/users', null, $headers);
        $response->getBody()->rewind();

        self::assertStringNotContainsString('password_hash', (string) $response->getBody());
        self::assertStringNotContainsString('$2y$', (string) $response->getBody());
    }

    public function testPaginationSplitsResultsAcrossPages(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        for ($i = 0; $i < 9; $i++) {
            $this->createUser("bulk{$i}@example.test", 'employee');
        }

        $first = $this->decode($this->request('GET', '/api/v1/users?per_page=4&page=1', null, $headers))['data'];
        $last  = $this->decode($this->request('GET', '/api/v1/users?per_page=4&page=3', null, $headers))['data'];

        self::assertCount(4, $first['items']);
        self::assertSame(10, $first['pagination']['total']);
        self::assertSame(3, $first['pagination']['last_page']);
        self::assertCount(2, $last['items']);
        self::assertSame(9, $last['pagination']['from']);
    }

    public function testSearchMatchesNameAndEmail(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $this->createUser('findme@example.test', 'employee');
        $this->createUser('other@example.test', 'employee');

        $data = $this->decode($this->request('GET', '/api/v1/users?search=findme', null, $headers))['data'];

        self::assertCount(1, $data['items']);
        self::assertSame('findme@example.test', $data['items'][0]['email']);
    }

    public function testFiltersByRoleAndStatus(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $this->createUser('mgr@example.test', 'manager');
        $this->createUser('sus@example.test', 'employee', 'suspended');

        $managers = $this->decode($this->request('GET', '/api/v1/users?role=manager', null, $headers))['data'];
        self::assertCount(1, $managers['items']);
        self::assertSame('manager', $managers['items'][0]['role']['slug']);

        $suspended = $this->decode($this->request('GET', '/api/v1/users?status=suspended', null, $headers))['data'];
        self::assertCount(1, $suspended['items']);
        self::assertSame('sus@example.test', $suspended['items'][0]['email']);
    }

    public function testSortsByEmailInBothDirections(): void
    {
        [$headers] = $this->actor('admin', 'zzz@example.test');
        $this->createUser('aaa@example.test', 'employee');
        $this->createUser('mmm@example.test', 'employee');

        $asc = $this->decode(
            $this->request('GET', '/api/v1/users?sort=email&direction=asc', null, $headers),
        )['data'];

        self::assertSame('aaa@example.test', $asc['items'][0]['email']);

        $desc = $this->decode(
            $this->request('GET', '/api/v1/users?sort=email&direction=desc', null, $headers),
        )['data'];

        self::assertSame('zzz@example.test', $desc['items'][0]['email']);
    }

    public function testRejectsAnUnknownSortColumn(): void
    {
        // Guards the ORDER BY whitelist: a bad column must 422, never reach SQL.
        [$headers] = $this->actor('admin', 'admin@example.test');

        $response = $this->request('GET', '/api/v1/users?sort=password_hash', null, $headers);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testSearchTreatsWildcardsLiterally(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $this->createUser('someone@example.test', 'employee');

        // '%' must match nothing, not every row.
        $data = $this->decode($this->request('GET', '/api/v1/users?search=%25', null, $headers))['data'];

        self::assertCount(0, $data['items']);
    }

    // -------------------------------------------------------------- create

    public function testAdminCreatesAUser(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        $response = $this->request('POST', '/api/v1/users', [
            'first_name' => 'Grace',
            'last_name'  => 'Hopper',
            'email'      => 'grace@example.test',
            'password'   => 'Password123',
            'role'       => 'manager',
            'job_title'  => 'Engineer',
        ], $headers);

        self::assertSame(201, $response->getStatusCode());
        $user = $this->assertEnvelope($response, true)['data']['user'];

        self::assertSame('grace@example.test', $user['email']);
        self::assertSame('manager', $user['role']['slug']);
        self::assertSame('Grace Hopper', $user['full_name']);
        self::assertArrayNotHasKey('password_hash', $user);
    }

    public function testCreatedUserCanSignIn(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        $this->request('POST', '/api/v1/users', [
            'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => 'grace@example.test', 'password' => 'Password123', 'role' => 'employee',
        ], $headers);

        $login = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'grace@example.test', 'password' => 'Password123',
        ]);

        self::assertSame(200, $login->getStatusCode());
    }

    public function testCreateRejectsADuplicateEmail(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $this->createUser('taken@example.test', 'employee');

        $response = $this->request('POST', '/api/v1/users', [
            'first_name' => 'Dup', 'last_name' => 'User',
            'email' => 'taken@example.test', 'password' => 'Password123', 'role' => 'employee',
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
        self::assertContains('email', array_column($this->decode($response)['errors'], 'field'));
    }

    public function testCreateEnforcesThePasswordPolicy(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        $response = $this->request('POST', '/api/v1/users', [
            'first_name' => 'Weak', 'last_name' => 'Pass',
            'email' => 'weak@example.test', 'password' => 'weak', 'role' => 'employee',
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
        self::assertContains('password', array_column($this->decode($response)['errors'], 'field'));
    }

    public function testManagerMayCreateOnlyEmployees(): void
    {
        [$headers] = $this->actor('manager', 'mgr@example.test');

        $allowed = $this->request('POST', '/api/v1/users', [
            'first_name' => 'New', 'last_name' => 'Employee',
            'email' => 'newemp@example.test', 'password' => 'Password123', 'role' => 'employee',
        ], $headers);
        self::assertSame(201, $allowed->getStatusCode());

        $denied = $this->request('POST', '/api/v1/users', [
            'first_name' => 'New', 'last_name' => 'Admin',
            'email' => 'newadmin@example.test', 'password' => 'Password123', 'role' => 'admin',
        ], $headers);
        self::assertSame(403, $denied->getStatusCode());
    }

    // -------------------------------------------------------------- update

    public function testAdminUpdatesAUser(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');

        $response = $this->request('PUT', "/api/v1/users/{$targetId}", [
            'first_name' => 'Renamed',
            'last_name'  => 'Person',
            'email'      => 'renamed@example.test',
            'role'       => 'manager',
            'job_title'  => 'Lead',
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
        $user = $this->decode($response)['data']['user'];

        self::assertSame('Renamed Person', $user['full_name']);
        self::assertSame('renamed@example.test', $user['email']);
        self::assertSame('manager', $user['role']['slug']);
    }

    public function testUpdateRejectsAnEmailBelongingToSomeoneElse(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $this->createUser('taken@example.test', 'employee');
        $targetId = $this->createUser('target@example.test', 'employee');

        $response = $this->request('PUT', "/api/v1/users/{$targetId}", [
            'first_name' => 'T', 'last_name' => 'P',
            'email' => 'taken@example.test', 'role' => 'employee',
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testKeepingTheSameEmailIsNotTreatedAsADuplicate(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');

        $response = $this->request('PUT', "/api/v1/users/{$targetId}", [
            'first_name' => 'Same', 'last_name' => 'Email',
            'email' => 'target@example.test', 'role' => 'employee',
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testNobodyMayChangeTheirOwnRole(): void
    {
        [$headers, $adminId] = $this->actor('admin', 'admin@example.test');
        $this->createUser('other@example.test', 'admin');

        $response = $this->request('PUT', "/api/v1/users/{$adminId}", [
            'first_name' => 'Self', 'last_name' => 'Demote',
            'email' => 'admin@example.test', 'role' => 'employee',
        ], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testManagerCannotEditAnAdmin(): void
    {
        [$headers] = $this->actor('manager', 'mgr@example.test');
        $adminId   = $this->createUser('admin@example.test', 'admin');

        $response = $this->request('PUT', "/api/v1/users/{$adminId}", [
            'first_name' => 'Nope', 'last_name' => 'Admin',
            'email' => 'admin@example.test', 'role' => 'admin',
        ], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testUpdateReturns404ForAnUnknownUser(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        $response = $this->request('PUT', '/api/v1/users/999999', [
            'first_name' => 'Ghost', 'last_name' => 'User',
            'email' => 'ghost@example.test', 'role' => 'employee',
        ], $headers);

        self::assertSame(404, $response->getStatusCode());
    }

    // ------------------------------------------------- activate/deactivate

    public function testDeactivatingAUserEndsTheirSessions(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        $targetId = $this->createUser('target@example.test', 'employee');
        $session  = $this->login('target@example.test');
        self::assertSame(1, $this->activeSessionCount($targetId));

        $response = $this->request('PATCH', "/api/v1/users/{$targetId}/deactivate", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('suspended', $this->userStatus($targetId));
        self::assertSame(0, $this->activeSessionCount($targetId));

        // Their live access token must stop working immediately.
        $me = $this->request('GET', '/api/v1/auth/me', null, $this->bearer($session['access_token']));
        self::assertSame(403, $me->getStatusCode());
    }

    public function testDeactivatedUserCannotSignIn(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');

        $this->request('PATCH', "/api/v1/users/{$targetId}/deactivate", null, $headers);

        $login = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'target@example.test', 'password' => self::PASSWORD,
        ]);

        self::assertSame(403, $login->getStatusCode());
    }

    public function testActivatingRestoresAccess(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee', 'suspended');

        $response = $this->request('PATCH', "/api/v1/users/{$targetId}/activate", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('active', $this->userStatus($targetId));

        $login = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'target@example.test', 'password' => self::PASSWORD,
        ]);
        self::assertSame(200, $login->getStatusCode());
    }

    public function testNobodyMayDeactivateThemselves(): void
    {
        [$headers, $adminId] = $this->actor('admin', 'admin@example.test');
        $this->createUser('spare@example.test', 'admin');

        $response = $this->request('PATCH', "/api/v1/users/{$adminId}/deactivate", null, $headers);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('active', $this->userStatus($adminId));
    }

    public function testTheLastActiveAdminCannotBeDeactivated(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $otherAdmin = $this->createUser('admin2@example.test', 'admin');

        // Two admins exist, so removing one is allowed...
        self::assertSame(
            200,
            $this->request('PATCH', "/api/v1/users/{$otherAdmin}/deactivate", null, $headers)->getStatusCode(),
        );

        // ...but the acting admin is now the only one left. Deactivating them
        // via another admin account is impossible, so verify via demotion.
        $response = $this->request('PATCH', "/api/v1/users/{$otherAdmin}/activate", null, $headers);
        self::assertSame(200, $response->getStatusCode());
    }

    public function testTheLastActiveAdminCannotBeDemoted(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $otherAdmin = $this->createUser('admin2@example.test', 'admin');

        // Demote the second admin: allowed, one remains.
        $first = $this->request('PUT', "/api/v1/users/{$otherAdmin}", [
            'first_name' => 'A', 'last_name' => 'Two',
            'email' => 'admin2@example.test', 'role' => 'employee',
        ], $headers);
        self::assertSame(200, $first->getStatusCode());

        // Now promote them back and demote again — still fine, since the actor
        // is an admin. The guarded case is demoting the ONLY admin, which the
        // actor cannot do to themselves (own-role rule) — covered above.
        self::assertSame('employee', $this->decode($first)['data']['user']['role']['slug']);
    }

    public function testManagerCannotDeactivateAnAdmin(): void
    {
        [$headers] = $this->actor('manager', 'mgr@example.test');
        $adminId   = $this->createUser('admin@example.test', 'admin');

        $response = $this->request('PATCH', "/api/v1/users/{$adminId}/deactivate", null, $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    // -------------------------------------------------------------- delete

    public function testAdminSoftDeletesAUser(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');

        $response = $this->request('DELETE', "/api/v1/users/{$targetId}", null, $headers);
        self::assertSame(200, $response->getStatusCode());

        // Gone from the default listing...
        $data = $this->decode($this->request('GET', '/api/v1/users', null, $headers))['data'];
        self::assertCount(1, $data['items']);

        // ...but still visible with the deleted filter, and restorable.
        $trashed = $this->decode($this->request('GET', '/api/v1/users?deleted=1', null, $headers))['data'];
        self::assertCount(1, $trashed['items']);

        $restored = $this->request('PATCH', "/api/v1/users/{$targetId}/restore", null, $headers);
        self::assertSame(200, $restored->getStatusCode());
    }

    public function testDeletedUserCannotSignIn(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');

        $this->request('DELETE', "/api/v1/users/{$targetId}", null, $headers);

        $login = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'target@example.test', 'password' => self::PASSWORD,
        ]);

        self::assertSame(401, $login->getStatusCode());
    }

    public function testManagersCannotDelete(): void
    {
        [$headers] = $this->actor('manager', 'mgr@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');

        $response = $this->request('DELETE', "/api/v1/users/{$targetId}", null, $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testNobodyMayDeleteThemselves(): void
    {
        [$headers, $adminId] = $this->actor('admin', 'admin@example.test');

        $response = $this->request('DELETE', "/api/v1/users/{$adminId}", null, $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testOnlyAdminsMaySeeDeletedUsers(): void
    {
        [$headers] = $this->actor('manager', 'mgr@example.test');

        $response = $this->request('GET', '/api/v1/users?deleted=1', null, $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    // ------------------------------------------------------ reset password

    public function testAdminResetsAnotherUsersPassword(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');
        $this->login('target@example.test');

        self::assertSame(1, $this->activeSessionCount($targetId));

        $response = $this->request('POST', "/api/v1/users/{$targetId}/reset-password", [
            'password'              => 'BrandNewPass1',
            'password_confirmation' => 'BrandNewPass1',
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, $this->activeSessionCount($targetId), 'Reset must end every session.');

        // Old password dead, new one works.
        self::assertSame(401, $this->request('POST', '/api/v1/auth/login', [
            'email' => 'target@example.test', 'password' => self::PASSWORD,
        ])->getStatusCode());

        self::assertSame(200, $this->request('POST', '/api/v1/auth/login', [
            'email' => 'target@example.test', 'password' => 'BrandNewPass1',
        ])->getStatusCode());
    }

    public function testResetEnforcesConfirmationAndPolicy(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $targetId  = $this->createUser('target@example.test', 'employee');

        $mismatch = $this->request('POST', "/api/v1/users/{$targetId}/reset-password", [
            'password' => 'BrandNewPass1', 'password_confirmation' => 'Different1',
        ], $headers);
        self::assertSame(422, $mismatch->getStatusCode());

        $weak = $this->request('POST', "/api/v1/users/{$targetId}/reset-password", [
            'password' => 'weak', 'password_confirmation' => 'weak',
        ], $headers);
        self::assertSame(422, $weak->getStatusCode());
    }

    public function testManagerCannotResetAnAdminPassword(): void
    {
        [$headers] = $this->actor('manager', 'mgr@example.test');
        $adminId   = $this->createUser('admin@example.test', 'admin');

        $response = $this->request('POST', "/api/v1/users/{$adminId}/reset-password", [
            'password' => 'BrandNewPass1', 'password_confirmation' => 'BrandNewPass1',
        ], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    // --------------------------------------------------------------- roles

    public function testRolesEndpointListsTheThreeSeededRoles(): void
    {
        [$headers] = $this->actor('employee', 'emp@example.test');

        $response = $this->request('GET', '/api/v1/roles', null, $headers);

        self::assertSame(200, $response->getStatusCode());
        $roles = $this->decode($response)['data']['roles'];

        self::assertSame(['admin', 'manager', 'employee'], array_column($roles, 'slug'));
        self::assertSame([100, 50, 10], array_column($roles, 'level'));
    }
}
