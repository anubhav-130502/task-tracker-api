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

    // ------------------------------------------------- moving keeps columns consistent

    /** @return list<int> task ids of one column, in board order */
    private function columnOrder(int $statusId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT id FROM tasks WHERE board_status_id = :s AND deleted_at IS NULL ORDER BY position, id'
        );
        $statement->execute(['s' => $statusId]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return list<int> */
    private function positions(int $statusId): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT position FROM tasks WHERE board_status_id = :s AND deleted_at IS NULL ORDER BY position'
        );
        $statement->execute(['s' => $statusId]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testMovesKeepBothColumnsGapFreeAndStampCompletion(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project);

        $todo = (int) $this->column("SELECT id FROM board_statuses WHERE board_id = :b AND slug = 'todo'", ['b' => $board]);
        $done = (int) $this->column("SELECT id FROM board_statuses WHERE board_id = :b AND slug = 'done'", ['b' => $board]);

        $a = $this->createTask($headers, $board);
        $b = $this->createTask($headers, $board);
        $c = $this->createTask($headers, $board);
        self::assertSame([$a, $b, $c], $this->columnOrder($todo));

        // Reorder within the column: c to the top.
        $move = $this->request('PATCH', "/api/v1/tasks/{$c}/move", ['board_status_id' => $todo, 'position' => 0], $headers);
        self::assertSame(200, $move->getStatusCode(), (string) $move->getBody());
        self::assertSame([$c, $a, $b], $this->columnOrder($todo));
        self::assertSame([0, 1, 2], $this->positions($todo));

        // Across columns: a to Done.
        $move = $this->request('PATCH', "/api/v1/tasks/{$a}/move", ['board_status_id' => $done, 'position' => 0], $headers);
        self::assertSame(200, $move->getStatusCode(), (string) $move->getBody());
        self::assertSame([$c, $b], $this->columnOrder($todo));
        self::assertSame([0, 1], $this->positions($todo));
        self::assertSame([$a], $this->columnOrder($done));
        self::assertNotNull($this->column('SELECT completed_at FROM tasks WHERE id = :id', ['id' => $a]));

        // And back out of Done clears completion.
        $this->request('PATCH', "/api/v1/tasks/{$a}/move", ['board_status_id' => $todo, 'position' => 5], $headers);
        self::assertSame([$c, $b, $a], $this->columnOrder($todo));
        self::assertNull($this->column('SELECT completed_at FROM tasks WHERE id = :id', ['id' => $a]));
    }

    public function testAFailedCreateLeavesNothingBehind(): void
    {
        [$headers, $ownerId] = $this->actor('manager', 'owner@example.test');
        $project             = $this->createProject($ownerId);
        $board               = $this->createBoard($project);

        // Force the label sync - which now runs INSIDE the create transaction -
        // to fail at the database level, after the task row is inserted.
        $this->pdo()->exec('RENAME TABLE task_labels TO task_labels_off');

        try {
            $this->pdo()->prepare("INSERT INTO labels (project_id, name, slug, color) VALUES (:p, 'bug', 'bug', '#000000')")
                ->execute(['p' => $project]);
            $labelId = (int) $this->pdo()->lastInsertId();

            $response = $this->request('POST', "/api/v1/boards/{$board}/tasks", ['title' => 'Half made', 'label_ids' => [$labelId]], $headers);
            self::assertSame(500, $response->getStatusCode());
        } finally {
            $this->pdo()->exec('RENAME TABLE task_labels_off TO task_labels');
        }

        self::assertSame(0, (int) $this->column('SELECT COUNT(*) FROM tasks', []));
        self::assertSame(0, (int) $this->column('SELECT task_sequence FROM projects WHERE id = :id', ['id' => $project]));
        self::assertSame(0, (int) $this->column("SELECT COUNT(*) FROM activity_logs WHERE action = 'created'", []));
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
