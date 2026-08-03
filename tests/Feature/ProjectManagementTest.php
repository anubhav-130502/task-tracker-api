<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * End-to-end coverage of the project API against a real database.
 */
final class ProjectManagementTest extends DatabaseTestCase
{
    /**
     * @return array{0: array<string, string>, 1: int}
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
        self::assertSame(401, $this->request('GET', '/api/v1/projects')->getStatusCode());
    }

    public function testAdminSeesEveryProject(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $other     = $this->createUser('other@example.test', 'manager');

        $this->createProject($other, 'AAA', 'Someone Elses');
        $this->createProject($other, 'BBB', 'Another');

        $data = $this->decode($this->request('GET', '/api/v1/projects', null, $headers))['data'];

        self::assertCount(2, $data['items']);
        self::assertSame(2, $data['pagination']['total']);
    }

    public function testNonAdminOnlySeesProjectsTheyOwnOrBelongTo(): void
    {
        [$headers, $managerId] = $this->actor('manager', 'mgr@example.test');
        $stranger              = $this->createUser('stranger@example.test', 'manager');

        $this->createProject($managerId, 'MINE', 'My Project');
        $this->createProject($stranger, 'HIDDEN', 'Not Mine');
        $memberOf = $this->createProject($stranger, 'SHARED', 'Shared Project');
        $this->addProjectMember($memberOf, $managerId, 'employee');

        $data = $this->decode($this->request('GET', '/api/v1/projects', null, $headers))['data'];

        $codes = array_column($data['items'], 'code');
        sort($codes);

        self::assertSame(['MINE', 'SHARED'], $codes);
    }

    public function testEmployeeSeesProjectsTheyAreAMemberOf(): void
    {
        [$headers, $employeeId] = $this->actor('employee', 'emp@example.test');
        $owner                  = $this->createUser('owner@example.test', 'manager');

        $project = $this->createProject($owner, 'TEAM', 'Team Project');
        $this->addProjectMember($project, $employeeId, 'employee');

        $data = $this->decode($this->request('GET', '/api/v1/projects', null, $headers))['data'];

        self::assertCount(1, $data['items']);
        self::assertSame('TEAM', $data['items'][0]['code']);
    }

    public function testArchivedProjectsAreHiddenUnlessRequested(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');

        $this->createProject($ownerId, 'LIVE', 'Live One');
        $this->createProject($ownerId, 'OLD', 'Archived One', 'archived');

        $active = $this->decode($this->request('GET', '/api/v1/projects', null, $headers))['data'];
        self::assertCount(1, $active['items']);
        self::assertSame('LIVE', $active['items'][0]['code']);

        $archived = $this->decode($this->request('GET', '/api/v1/projects?archived=1', null, $headers))['data'];
        self::assertCount(1, $archived['items']);
        self::assertSame('OLD', $archived['items'][0]['code']);
    }

    public function testSearchMatchesNameCodeAndDescription(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');

        $this->createProject($ownerId, 'ALPHA', 'Apollo Programme');
        $this->createProject($ownerId, 'BETA', 'Gemini Programme');

        $byName = $this->decode($this->request('GET', '/api/v1/projects?search=Apollo', null, $headers))['data'];
        self::assertCount(1, $byName['items']);

        $byCode = $this->decode($this->request('GET', '/api/v1/projects?search=BETA', null, $headers))['data'];
        self::assertCount(1, $byCode['items']);
        self::assertSame('BETA', $byCode['items'][0]['code']);
    }

    public function testFiltersByStatusAndOwner(): void
    {
        [$headers, $adminId] = $this->actor('admin', 'admin@example.test');
        $other               = $this->createUser('other@example.test', 'manager');

        $this->createProject($adminId, 'MINE', 'Mine', 'planning');
        $this->createProject($other, 'THEIRS', 'Theirs', 'active');

        $planning = $this->decode($this->request('GET', '/api/v1/projects?status=planning', null, $headers))['data'];
        self::assertCount(1, $planning['items']);
        self::assertSame('MINE', $planning['items'][0]['code']);

        $byOwner = $this->decode(
            $this->request('GET', "/api/v1/projects?owner_id={$other}", null, $headers),
        )['data'];
        self::assertCount(1, $byOwner['items']);
        self::assertSame('THEIRS', $byOwner['items'][0]['code']);
    }

    public function testSortsAndPaginates(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');

        foreach (['CCC', 'AAA', 'BBB'] as $code) {
            $this->createProject($ownerId, $code, "Project {$code}");
        }

        $asc = $this->decode(
            $this->request('GET', '/api/v1/projects?sort=code&direction=asc', null, $headers),
        )['data'];
        self::assertSame(['AAA', 'BBB', 'CCC'], array_column($asc['items'], 'code'));

        $paged = $this->decode(
            $this->request('GET', '/api/v1/projects?sort=code&direction=asc&per_page=2&page=2', null, $headers),
        )['data'];
        self::assertCount(1, $paged['items']);
        self::assertSame('CCC', $paged['items'][0]['code']);
        self::assertSame(2, $paged['pagination']['last_page']);
    }

    public function testRejectsAnUnknownSortColumn(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        self::assertSame(
            422,
            $this->request('GET', '/api/v1/projects?sort=owner_id', null, $headers)->getStatusCode(),
        );
    }

    // -------------------------------------------------------------- create

    public function testManagerCreatesAProject(): void
    {
        [$headers, $managerId] = $this->actor('manager', 'mgr@example.test');

        $response = $this->request('POST', '/api/v1/projects', [
            'name'        => 'Apollo Programme',
            'code'        => 'apl',
            'description' => 'Land on the moon.',
        ], $headers);

        self::assertSame(201, $response->getStatusCode());
        $project = $this->assertEnvelope($response, true)['data']['project'];

        // Keys are normalised to upper case so APL and apl are never two projects.
        self::assertSame('APL', $project['code']);
        self::assertSame('Apollo Programme', $project['name']);
        self::assertSame($managerId, $project['owner']['id']);
        self::assertSame(1, $project['member_count'], 'The owner should be added as a member.');
    }

    public function testEmployeesCannotCreateProjects(): void
    {
        [$headers] = $this->actor('employee', 'emp@example.test');

        $response = $this->request('POST', '/api/v1/projects', [
            'name' => 'Nope', 'code' => 'NOPE',
        ], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testDuplicateKeysAreRejected(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');
        $this->createProject($ownerId, 'DUP', 'Existing');

        $response = $this->request('POST', '/api/v1/projects', [
            'name' => 'Another', 'code' => 'dup',
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
        self::assertContains('code', array_column($this->decode($response)['errors'], 'field'));
    }

    public function testKeyFormatIsValidated(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        foreach (['1BAD', 'has space', 'has-dash'] as $code) {
            $response = $this->request('POST', '/api/v1/projects', [
                'name' => 'Test', 'code' => $code,
            ], $headers);

            self::assertSame(422, $response->getStatusCode(), "Key [{$code}] should be rejected.");
        }
    }

    public function testAdminMayCreateAProjectOwnedBySomeoneElse(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $other     = $this->createUser('other@example.test', 'manager');

        $response = $this->request('POST', '/api/v1/projects', [
            'name' => 'Delegated', 'code' => 'DEL', 'owner_id' => $other,
        ], $headers);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame($other, $this->decode($response)['data']['project']['owner']['id']);
    }

    // ---------------------------------------------------------------- show

    public function testShowIncludesTheMemberList(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');
        $member              = $this->createUser('member@example.test', 'employee');

        $project = $this->createProject($ownerId, 'TT', 'With Members');
        $this->addProjectMember($project, $member, 'employee');

        $response = $this->request('GET', "/api/v1/projects/{$project}", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        $data = $this->decode($response)['data']['project'];

        self::assertCount(2, $data['members']);
        self::assertSame('TT', $data['code']);
    }

    public function testNonMembersCannotViewAProject(): void
    {
        [$headers] = $this->actor('manager', 'outsider@example.test');
        $owner     = $this->createUser('owner@example.test', 'manager');

        $project = $this->createProject($owner, 'PRIV', 'Private');

        self::assertSame(
            403,
            $this->request('GET', "/api/v1/projects/{$project}", null, $headers)->getStatusCode(),
        );
    }

    public function testUnknownProjectReturns404(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        self::assertSame(
            404,
            $this->request('GET', '/api/v1/projects/999999', null, $headers)->getStatusCode(),
        );
    }

    // -------------------------------------------------------------- update

    public function testOwnerUpdatesTheirProject(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'OLD', 'Old Name');

        $response = $this->request('PUT', "/api/v1/projects/{$project}", [
            'name'        => 'New Name',
            'code'        => 'NEW',
            'description' => 'Updated.',
            'status'      => 'on_hold',
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
        $data = $this->decode($response)['data']['project'];

        self::assertSame('New Name', $data['name']);
        self::assertSame('NEW', $data['code']);
        self::assertSame('on_hold', $data['status']);
    }

    public function testKeepingTheSameKeyIsNotADuplicate(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'SAME', 'Project');

        $response = $this->request('PUT', "/api/v1/projects/{$project}", [
            'name' => 'Renamed', 'code' => 'SAME',
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAProjectManagerMemberMayEditButNotDelete(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        [$headers, $editorId] = $this->actor('employee', 'editor@example.test');

        $project = $this->createProject($owner, 'TT', 'Shared');
        // A global Employee holding the Manager role inside this project.
        $this->addProjectMember($project, $editorId, 'manager');

        $update = $this->request('PUT', "/api/v1/projects/{$project}", [
            'name' => 'Edited By Member', 'code' => 'TT',
        ], $headers);
        self::assertSame(200, $update->getStatusCode());

        $delete = $this->request('DELETE', "/api/v1/projects/{$project}", null, $headers);
        self::assertSame(403, $delete->getStatusCode(), 'Only an admin or the owner may delete.');
    }

    public function testPlainMembersCannotEdit(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        [$headers, $memberId] = $this->actor('employee', 'member@example.test');

        $project = $this->createProject($owner, 'TT', 'Shared');
        $this->addProjectMember($project, $memberId, 'employee');

        $response = $this->request('PUT', "/api/v1/projects/{$project}", [
            'name' => 'Nope', 'code' => 'TT',
        ], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    // ------------------------------------------------------------- archive

    public function testArchiveAndUnarchive(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project');

        $archived = $this->request('PATCH', "/api/v1/projects/{$project}/archive", null, $headers);
        self::assertSame(200, $archived->getStatusCode());
        self::assertSame('archived', $this->projectStatus($project));
        self::assertTrue($this->decode($archived)['data']['project']['is_archived']);

        $restored = $this->request('PATCH', "/api/v1/projects/{$project}/unarchive", null, $headers);
        self::assertSame(200, $restored->getStatusCode());
        self::assertSame('active', $this->projectStatus($project));
    }

    public function testArchivingTwiceIsRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project', 'archived');

        self::assertSame(
            422,
            $this->request('PATCH', "/api/v1/projects/{$project}/archive", null, $headers)->getStatusCode(),
        );
    }

    // -------------------------------------------------------------- delete

    public function testOwnerDeletesTheirProject(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project');

        self::assertSame(
            200,
            $this->request('DELETE', "/api/v1/projects/{$project}", null, $headers)->getStatusCode(),
        );

        // Soft deleted: gone from listings and no longer fetchable.
        $data = $this->decode($this->request('GET', '/api/v1/projects', null, $headers))['data'];
        self::assertCount(0, $data['items']);

        self::assertSame(
            404,
            $this->request('GET', "/api/v1/projects/{$project}", null, $headers)->getStatusCode(),
        );
    }

    public function testDeletingFreesTheProjectKey(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');
        $project             = $this->createProject($ownerId, 'REUSE', 'First');

        $this->request('DELETE', "/api/v1/projects/{$project}", null, $headers);

        // uq_projects_code_active only constrains live rows.
        $response = $this->request('POST', '/api/v1/projects', [
            'name' => 'Second', 'code' => 'REUSE',
        ], $headers);

        self::assertSame(201, $response->getStatusCode());
    }

    // ------------------------------------------------------------- members

    public function testAddUpdateAndRemoveMembers(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project');
        $newMember           = $this->createUser('member@example.test', 'employee');

        $added = $this->request('POST', "/api/v1/projects/{$project}/members", [
            'user_id' => $newMember, 'role' => 'employee',
        ], $headers);

        self::assertSame(201, $added->getStatusCode());
        self::assertCount(2, $this->decode($added)['data']['members']);

        $promoted = $this->request('PUT', "/api/v1/projects/{$project}/members/{$newMember}", [
            'role' => 'manager',
        ], $headers);

        self::assertSame(200, $promoted->getStatusCode());
        $roles = array_column(array_column($this->decode($promoted)['data']['members'], 'role'), 'slug');
        self::assertSame(['manager', 'manager'], $roles);

        $removed = $this->request('DELETE', "/api/v1/projects/{$project}/members/{$newMember}", null, $headers);
        self::assertSame(200, $removed->getStatusCode());
        self::assertCount(1, $this->decode($removed)['data']['members']);
    }

    public function testAddingTheSameMemberTwiceIsRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project');
        $member              = $this->createUser('member@example.test', 'employee');

        $this->request('POST', "/api/v1/projects/{$project}/members", [
            'user_id' => $member, 'role' => 'employee',
        ], $headers);

        $again = $this->request('POST', "/api/v1/projects/{$project}/members", [
            'user_id' => $member, 'role' => 'employee',
        ], $headers);

        self::assertSame(422, $again->getStatusCode());
    }

    public function testAddingAnUnknownUserIsRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project');

        $response = $this->request('POST', "/api/v1/projects/{$project}/members", [
            'user_id' => 999999, 'role' => 'employee',
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testTheOwnerCannotBeRemovedOrDemoted(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project');

        $demote = $this->request('PUT', "/api/v1/projects/{$project}/members/{$ownerId}", [
            'role' => 'employee',
        ], $headers);
        self::assertSame(422, $demote->getStatusCode());

        $remove = $this->request('DELETE', "/api/v1/projects/{$project}/members/{$ownerId}", null, $headers);
        self::assertSame(422, $remove->getStatusCode());
    }

    public function testPlainMembersCannotManageMembers(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        [$headers, $memberId] = $this->actor('employee', 'member@example.test');

        $project = $this->createProject($owner, 'TT', 'Project');
        $this->addProjectMember($project, $memberId, 'employee');

        $response = $this->request('POST', "/api/v1/projects/{$project}/members", [
            'user_id' => $memberId, 'role' => 'manager',
        ], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testTransferringOwnershipAddsTheNewOwnerAsAManager(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');
        $project             = $this->createProject($ownerId, 'TT', 'Project');
        $newOwner            = $this->createUser('new@example.test', 'manager');

        $response = $this->request('PUT', "/api/v1/projects/{$project}", [
            'name' => 'Project', 'code' => 'TT', 'owner_id' => $newOwner,
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($newOwner, $this->decode($response)['data']['project']['owner']['id']);

        $members = $this->decode(
            $this->request('GET', "/api/v1/projects/{$project}/members", null, $headers),
        )['data']['members'];

        $newOwnerRow = array_values(array_filter(
            $members,
            static fn (array $m): bool => $m['user']['id'] === $newOwner,
        ));

        self::assertCount(1, $newOwnerRow);
        self::assertSame('manager', $newOwnerRow[0]['role']['slug']);
    }
}
