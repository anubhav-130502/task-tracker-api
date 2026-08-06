<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * End-to-end coverage of the board API against a real database.
 */
final class BoardManagementTest extends DatabaseTestCase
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
        $ownerId = $this->createUser('owner@example.test', 'manager');
        $project = $this->createProject($ownerId);

        self::assertSame(401, $this->request('GET', "/api/v1/projects/{$project}/boards")->getStatusCode());
    }

    public function testProjectMembersSeeTheProjectsBoards(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $this->createBoard($project, 'Delivery Board');

        $response = $this->request('GET', "/api/v1/projects/{$project}/boards", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        $boards = $this->assertEnvelope($response, true)['data']['boards'];

        self::assertCount(1, $boards);
        self::assertSame('Delivery Board', $boards[0]['name']);
        self::assertTrue($boards[0]['is_default']);
    }

    public function testNonMembersCannotListBoards(): void
    {
        [$headers] = $this->actor('manager', 'outsider@example.test');
        $owner     = $this->createUser('owner@example.test', 'manager');
        $project   = $this->createProject($owner);

        $response = $this->request('GET', "/api/v1/projects/{$project}/boards", null, $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testAdminSeesBoardsOfAnyProject(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');
        $owner     = $this->createUser('owner@example.test', 'manager');
        $project   = $this->createProject($owner);
        $this->createBoard($project);

        $response = $this->request('GET', "/api/v1/projects/{$project}/boards", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->decode($response)['data']['boards']);
    }

    public function testBoardsAreOrderedByPosition(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);

        // Created via the API so position is assigned exactly as production would.
        $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'First'], $headers);
        $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'Second'], $headers);
        $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'Third'], $headers);

        $boards = $this->decode(
            $this->request('GET', "/api/v1/projects/{$project}/boards", null, $headers),
        )['data']['boards'];

        self::assertSame(['First', 'Second', 'Third'], array_column($boards, 'name'));
    }

    // -------------------------------------------------------------- create

    public function testCreatingTheFirstBoardMakesItDefaultAndSeedsColumns(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);

        $response = $this->request('POST', "/api/v1/projects/{$project}/boards", [
            'name' => 'Delivery Board',
        ], $headers);

        self::assertSame(201, $response->getStatusCode());
        $board = $this->assertEnvelope($response, true)['data']['board'];

        self::assertTrue($board['is_default'], 'The first board of a project must be its default.');
        self::assertSame('kanban', $this->boardType($board['id']));
        self::assertSame(6, $board['status_count'], 'The six default columns should be seeded.');
        self::assertSame(1, $board['member_count'], 'A new board is seeded with the project\'s existing members (just the owner here).');
    }

    public function testASecondBoardIsNotDefaultUnlessRequested(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);

        $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'First'], $headers);
        $second = $this->decode(
            $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'Second'], $headers),
        )['data']['board'];

        self::assertFalse($second['is_default']);
    }

    public function testRequestingDefaultOnCreateDemotesThePreviousDefault(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);

        $first = $this->decode(
            $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'First'], $headers),
        )['data']['board'];

        $second = $this->decode($this->request('POST', "/api/v1/projects/{$project}/boards", [
            'name' => 'Second', 'is_default' => true,
        ], $headers))['data']['board'];

        self::assertTrue($second['is_default']);
        self::assertFalse($this->boardIsDefault($first['id']));
    }

    public function testEmployeesCannotCreateBoards(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        $project = $this->createProject($owner);
        [$headers, $employeeId] = $this->actor('employee', 'emp@example.test');
        $this->addProjectMember($project, $employeeId, 'employee');

        $response = $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'Nope'], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testAProjectManagerMemberMayCreateBoards(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        $project = $this->createProject($owner);
        [$headers, $editorId] = $this->actor('employee', 'editor@example.test');
        // A global Employee holding the Manager role inside this project.
        $this->addProjectMember($project, $editorId, 'manager');

        $response = $this->request('POST', "/api/v1/projects/{$project}/boards", ['name' => 'Sprint Board'], $headers);

        self::assertSame(201, $response->getStatusCode());
    }

    public function testDuplicateBoardNamesInTheSameProjectAreRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $this->createBoard($project, 'Delivery Board');

        $response = $this->request('POST', "/api/v1/projects/{$project}/boards", [
            'name' => 'Delivery Board',
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
        self::assertContains('name', array_column($this->decode($response)['errors'], 'field'));
    }

    public function testTheSameBoardNameIsAllowedInADifferentProject(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $projectA = $this->createProject($ownerId, 'AAA', 'Project A');
        $projectB = $this->createProject($ownerId, 'BBB', 'Project B');
        $this->createBoard($projectA, 'Delivery Board');

        $response = $this->request('POST', "/api/v1/projects/{$projectB}/boards", [
            'name' => 'Delivery Board',
        ], $headers);

        self::assertSame(201, $response->getStatusCode());
    }

    public function testInvalidBoardTypeIsRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);

        $response = $this->request('POST', "/api/v1/projects/{$project}/boards", [
            'name' => 'Odd', 'type' => 'not-a-real-type',
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
    }

    // ---------------------------------------------------------------- show

    public function testShowIncludesMembersAndColumns(): void
    {
        [$headers, $ownerId] = $this->actor('admin', 'admin@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);
        $member  = $this->createUser('member@example.test', 'employee');
        $this->addProjectMember($project, $member, 'employee');
        $this->addBoardMember($board, $member);

        $response = $this->request('GET', "/api/v1/boards/{$board}", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        $data = $this->decode($response)['data']['board'];

        self::assertCount(1, $data['members']);
        self::assertCount(6, $data['statuses']);
        self::assertSame(['Backlog', 'Todo', 'In Progress', 'Review', 'Testing', 'Done'], array_column($data['statuses'], 'name'));
    }

    public function testUnknownBoardReturns404(): void
    {
        [$headers] = $this->actor('admin', 'admin@example.test');

        self::assertSame(404, $this->request('GET', '/api/v1/boards/999999', null, $headers)->getStatusCode());
    }

    // -------------------------------------------------------------- update

    public function testOwnerUpdatesTheBoard(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project, 'Old Name');

        $response = $this->request('PUT', "/api/v1/boards/{$board}", [
            'name' => 'New Name', 'description' => 'Updated.',
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
        $data = $this->decode($response)['data']['board'];

        self::assertSame('New Name', $data['name']);
        self::assertSame('Updated.', $data['description']);
    }

    public function testKeepingTheSameNameIsNotADuplicate(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project, 'Same Name');

        $response = $this->request('PUT', "/api/v1/boards/{$board}", ['name' => 'Same Name'], $headers);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testPlainMembersCannotUpdateABoard(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        $project = $this->createProject($owner);
        $board = $this->createBoard($project);
        [$headers, $memberId] = $this->actor('employee', 'member@example.test');
        $this->addProjectMember($project, $memberId, 'employee');

        $response = $this->request('PUT', "/api/v1/boards/{$board}", ['name' => 'Nope'], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testCannotUnsetTheOnlyDefaultBoard(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);

        $response = $this->request('PUT', "/api/v1/boards/{$board}", [
            'name' => 'Delivery Board', 'is_default' => false,
        ], $headers);

        self::assertSame(422, $response->getStatusCode());
        self::assertTrue($this->boardIsDefault($board));
    }

    public function testMakingABoardDefaultThroughUpdateDemotesTheOldOne(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $first   = $this->createBoard($project, 'First');
        $second  = $this->createBoard($project, 'Second', 'kanban', false);

        $response = $this->request('PUT', "/api/v1/boards/{$second}", [
            'name' => 'Second', 'is_default' => true,
        ], $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->boardIsDefault($second));
        self::assertFalse($this->boardIsDefault($first));
    }

    // ------------------------------------------------------------ default

    public function testSetDefaultEndpointPromotesTheBoard(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $first   = $this->createBoard($project, 'First');
        $second  = $this->createBoard($project, 'Second', 'kanban', false);

        $response = $this->request('PATCH', "/api/v1/boards/{$second}/set-default", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->boardIsDefault($second));
        self::assertFalse($this->boardIsDefault($first));
    }

    public function testSetDefaultOnAnAlreadyDefaultBoardIsRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);

        $response = $this->request('PATCH', "/api/v1/boards/{$board}/set-default", null, $headers);

        self::assertSame(422, $response->getStatusCode());
    }

    // -------------------------------------------------------------- delete

    public function testOwnerDeletesABoard(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);

        $response = $this->request('DELETE', "/api/v1/boards/{$board}", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/v1/boards/{$board}", null, $headers)->getStatusCode());
    }

    public function testDeletingTheDefaultBoardPromotesTheEarliestSurvivor(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $first   = $this->createBoard($project, 'First');
        $second  = $this->createBoard($project, 'Second', 'kanban', false);

        self::assertTrue($this->boardIsDefault($first));

        $response = $this->request('DELETE', "/api/v1/boards/{$first}", null, $headers);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->boardIsDefault($second), 'The remaining board should be promoted to default.');
    }

    public function testDeletingTheOnlyBoardLeavesTheProjectWithNone(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);

        $response = $this->request('DELETE', "/api/v1/boards/{$board}", null, $headers);

        self::assertSame(200, $response->getStatusCode());

        $boards = $this->decode(
            $this->request('GET', "/api/v1/projects/{$project}/boards", null, $headers),
        )['data']['boards'];

        self::assertCount(0, $boards);
    }

    public function testAProjectManagerMemberMayDeleteABoardButAPlainMemberMayNot(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        $project = $this->createProject($owner);

        [$managerHeaders, $managerId] = $this->actor('employee', 'pm@example.test');
        $this->addProjectMember($project, $managerId, 'manager');

        [$memberHeaders, $memberId] = $this->actor('employee', 'member@example.test');
        $this->addProjectMember($project, $memberId, 'employee');

        $boardForMember  = $this->createBoard($project, 'Board A');
        $boardForManager = $this->createBoard($project, 'Board B', 'kanban', false);

        self::assertSame(
            403,
            $this->request('DELETE', "/api/v1/boards/{$boardForMember}", null, $memberHeaders)->getStatusCode(),
        );

        self::assertSame(
            200,
            $this->request('DELETE', "/api/v1/boards/{$boardForManager}", null, $managerHeaders)->getStatusCode(),
        );
    }

    // ------------------------------------------------------------- members

    public function testAddViewAndRemoveBoardMembers(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);
        $newMember = $this->createUser('member@example.test', 'employee');
        $this->addProjectMember($project, $newMember, 'employee');

        $added = $this->request('POST', "/api/v1/boards/{$board}/members", ['user_id' => $newMember], $headers);

        self::assertSame(201, $added->getStatusCode());
        $members = $this->decode($added)['data']['members'];
        self::assertCount(1, $members);
        self::assertSame('employee', $members[0]['project_role']['slug']);

        $listed = $this->request('GET', "/api/v1/boards/{$board}/members", null, $headers);
        self::assertCount(1, $this->decode($listed)['data']['members']);

        $removed = $this->request('DELETE', "/api/v1/boards/{$board}/members/{$newMember}", null, $headers);
        self::assertSame(200, $removed->getStatusCode());
        self::assertCount(0, $this->decode($removed)['data']['members']);
    }

    public function testCannotAddSomeoneWhoIsNotAProjectMember(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);
        $outsider = $this->createUser('outsider@example.test', 'employee');

        $response = $this->request('POST', "/api/v1/boards/{$board}/members", ['user_id' => $outsider], $headers);

        self::assertSame(422, $response->getStatusCode());
        self::assertContains('user_id', array_column($this->decode($response)['errors'], 'field'));
    }

    public function testAddingTheSameBoardMemberTwiceIsRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);
        $member  = $this->createUser('member@example.test', 'employee');
        $this->addProjectMember($project, $member, 'employee');

        $this->request('POST', "/api/v1/boards/{$board}/members", ['user_id' => $member], $headers);
        $again = $this->request('POST', "/api/v1/boards/{$board}/members", ['user_id' => $member], $headers);

        self::assertSame(422, $again->getStatusCode());
    }

    public function testRemovingANonMemberReturns404(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $board   = $this->createBoard($project);
        $someone = $this->createUser('someone@example.test', 'employee');

        $response = $this->request('DELETE', "/api/v1/boards/{$board}/members/{$someone}", null, $headers);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testPlainMembersCannotManageBoardMembers(): void
    {
        $owner = $this->createUser('owner@example.test', 'manager');
        $project = $this->createProject($owner);
        $board = $this->createBoard($project);
        [$headers, $memberId] = $this->actor('employee', 'member@example.test');
        $this->addProjectMember($project, $memberId, 'employee');

        $response = $this->request('POST', "/api/v1/boards/{$board}/members", ['user_id' => $memberId], $headers);

        self::assertSame(403, $response->getStatusCode());
    }

    public function testRemovingAProjectMemberAlsoRemovesThemFromItsBoards(): void
    {
        // board_members has no foreign key back to project_members (one cannot
        // be expressed across the join through boards), so ProjectService has
        // to sweep this by hand - this proves it actually does.
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $project = $this->createProject($ownerId);
        $boardA  = $this->createBoard($project, 'Board A');
        $boardB  = $this->createBoard($project, 'Board B', 'kanban', false);

        $member = $this->createUser('member@example.test', 'employee');
        $this->addProjectMember($project, $member, 'employee');
        $this->addBoardMember($boardA, $member);
        $this->addBoardMember($boardB, $member);

        $response = $this->request('DELETE', "/api/v1/projects/{$project}/members/{$member}", null, $headers);

        self::assertSame(200, $response->getStatusCode());

        $membersOfA = $this->decode(
            $this->request('GET', "/api/v1/boards/{$boardA}/members", null, $headers),
        )['data']['members'];
        $membersOfB = $this->decode(
            $this->request('GET', "/api/v1/boards/{$boardB}/members", null, $headers),
        )['data']['members'];

        self::assertCount(0, $membersOfA);
        self::assertCount(0, $membersOfB);
    }

    public function testRemovingAProjectMemberDoesNotAffectOtherProjectsBoards(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'mgr@example.test');
        $projectA = $this->createProject($ownerId, 'AAA', 'Project A');
        $projectB = $this->createProject($ownerId, 'BBB', 'Project B');
        $boardA   = $this->createBoard($projectA, 'Board A');
        $boardB   = $this->createBoard($projectB, 'Board B');

        $member = $this->createUser('member@example.test', 'employee');
        $this->addProjectMember($projectA, $member, 'employee');
        $this->addProjectMember($projectB, $member, 'employee');
        $this->addBoardMember($boardA, $member);
        $this->addBoardMember($boardB, $member);

        $this->request('DELETE', "/api/v1/projects/{$projectA}/members/{$member}", null, $headers);

        $membersOfB = $this->decode(
            $this->request('GET', "/api/v1/boards/{$boardB}/members", null, $headers),
        )['data']['members'];

        self::assertCount(1, $membersOfB, 'Removing from project A must not touch project B\'s board membership.');
    }

    // ------------------------------------------------------------- helpers

    private function boardType(int $boardId): string
    {
        $statement = $this->pdo()->prepare('SELECT type FROM boards WHERE id = :id');
        $statement->execute(['id' => $boardId]);

        return (string) $statement->fetchColumn();
    }

    private function userIdFor(string $email): int
    {
        $statement = $this->pdo()->prepare('SELECT id FROM users WHERE email = :email');
        $statement->execute(['email' => $email]);

        return (int) $statement->fetchColumn();
    }
}
