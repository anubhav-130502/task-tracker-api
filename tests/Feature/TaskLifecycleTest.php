<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Regression coverage for how tasks behave when the things around them
 * change: their assignee leaving the project, their board or project being
 * deleted, and their project being archived.
 */
final class TaskLifecycleTest extends DatabaseTestCase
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

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $extra
     */
    private function createTask(array $headers, int $boardId, array $extra = []): int
    {
        $response = $this->request('POST', "/api/v1/boards/{$boardId}/tasks", ['title' => 'A task'] + $extra, $headers);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['task']['id'];
    }

    private function column(string $sql, array $bindings): mixed
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchColumn();
    }

    // ------------------------------------------------- assignee leaves the project

    public function testRemovingAMemberUnassignsTheirOpenTasks(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $employeeId          = $this->createUser('dev@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project);
        $this->addProjectMember($project, $employeeId);

        $task = $this->createTask($headers, $board, ['assignee_id' => $employeeId]);

        $removed = $this->request('DELETE', "/api/v1/projects/{$project}/members/{$employeeId}", null, $headers);
        self::assertSame(200, $removed->getStatusCode(), (string) $removed->getBody());

        self::assertNull($this->column('SELECT assignee_id FROM tasks WHERE id = :id', ['id' => $task]));
    }

    public function testATaskWhoseAssigneeLeftTheProjectIsStillEditable(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $employeeId          = $this->createUser('dev@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project);
        $this->addProjectMember($project, $employeeId);

        $task = $this->createTask($headers, $board, ['assignee_id' => $employeeId]);

        // Simulate data from before removal started unassigning: the
        // membership is gone but the task still points at the person.
        $this->pdo()->prepare('DELETE FROM project_members WHERE project_id = :p AND user_id = :u')
            ->execute(['p' => $project, 'u' => $employeeId]);

        $update = $this->request('PUT', "/api/v1/tasks/{$task}", ['title' => 'Renamed task'], $headers);

        self::assertSame(200, $update->getStatusCode(), (string) $update->getBody());
        self::assertSame('Renamed task', $this->decode($update)['data']['task']['title']);
    }

    public function testAssigningANonMemberIsStillRejected(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $outsiderId          = $this->createUser('outsider@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project);

        $task = $this->createTask($headers, $board);

        $update = $this->request('PUT', "/api/v1/tasks/{$task}", ['title' => 'A task', 'assignee_id' => $outsiderId], $headers);

        self::assertSame(422, $update->getStatusCode());
    }

    // ------------------------------------------------- deleting a board / project

    public function testDeletingABoardDeletesItsTasks(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project, 'Doomed', 'kanban', false);
        $this->createBoard($project, 'Survivor');

        $task = $this->createTask($headers, $board);

        self::assertSame(200, $this->request('DELETE', "/api/v1/boards/{$board}", null, $headers)->getStatusCode());

        self::assertSame(404, $this->request('GET', "/api/v1/tasks/{$task}", null, $headers)->getStatusCode());

        $list = $this->decode($this->request('GET', "/api/v1/projects/{$project}/tasks", null, $headers))['data'];
        self::assertSame(0, $list['pagination']['total']);

        // Board and task share one deleted_at, so the two can be matched up later.
        self::assertSame(
            $this->column('SELECT deleted_at FROM boards WHERE id = :id', ['id' => $board]),
            $this->column('SELECT deleted_at FROM tasks WHERE id = :id', ['id' => $task]),
        );
    }

    public function testDeletingAProjectDeletesItsBoardsAndTasks(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project);

        $task = $this->createTask($headers, $board);

        self::assertSame(200, $this->request('DELETE', "/api/v1/projects/{$project}", null, $headers)->getStatusCode());

        self::assertNotNull($this->column('SELECT deleted_at FROM boards WHERE id = :id', ['id' => $board]));
        self::assertNotNull($this->column('SELECT deleted_at FROM tasks WHERE id = :id', ['id' => $task]));

        $dashboard = $this->decode($this->request('GET', '/api/v1/dashboard', null, $headers));
        self::assertTrue($dashboard['success']);
    }

    // ------------------------------------------------- archived projects are read-only

    public function testArchivedProjectsAreReadOnly(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project);

        $task = $this->createTask($headers, $board);

        self::assertSame(200, $this->request('PATCH', "/api/v1/projects/{$project}/archive", null, $headers)->getStatusCode());

        // Reading still works.
        self::assertSame(200, $this->request('GET', "/api/v1/tasks/{$task}", null, $headers)->getStatusCode());
        self::assertSame(200, $this->request('GET', "/api/v1/boards/{$board}/tasks", null, $headers)->getStatusCode());

        // Every kind of write is refused.
        $doneStatus = (int) $this->column(
            "SELECT id FROM board_statuses WHERE board_id = :b AND slug = 'done'",
            ['b' => $board],
        );

        $writes = [
            ['POST', "/api/v1/boards/{$board}/tasks", ['title' => 'New task']],
            ['PUT', "/api/v1/tasks/{$task}", ['title' => 'Renamed']],
            ['PATCH', "/api/v1/tasks/{$task}/move", ['board_status_id' => $doneStatus, 'position' => 0]],
            ['DELETE', "/api/v1/tasks/{$task}", null],
            ['POST', "/api/v1/tasks/{$task}/comments", ['body' => 'Hello']],
            ['POST', "/api/v1/projects/{$project}/boards", ['name' => 'Another board']],
            ['PUT', "/api/v1/boards/{$board}", ['name' => 'Renamed board']],
            ['POST', "/api/v1/projects/{$project}/labels", ['name' => 'urgent']],
        ];

        foreach ($writes as [$method, $path, $body]) {
            $response = $this->request($method, $path, $body, $headers);

            self::assertSame(403, $response->getStatusCode(), "{$method} {$path}: " . $response->getBody());
        }

        // Unarchiving restores write access.
        self::assertSame(200, $this->request('PATCH', "/api/v1/projects/{$project}/unarchive", null, $headers)->getStatusCode());
        self::assertSame(200, $this->request('PUT', "/api/v1/tasks/{$task}", ['title' => 'Renamed'], $headers)->getStatusCode());
    }
}
