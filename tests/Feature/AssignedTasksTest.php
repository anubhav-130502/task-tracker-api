<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * GET /tasks and /tasks/assignees: one person's work across projects, limited
 * to the projects the caller can see.
 */
final class AssignedTasksTest extends DatabaseTestCase
{
    private int $manager;
    private int $employee;

    /** @var array<string, string> */
    private array $managerHeaders;

    /** @var array<string, string> */
    private array $employeeHeaders;

    private int $projectA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager  = $this->createUser('manager@example.test', 'manager');
        $this->employee = $this->createUser('employee@example.test');
        $admin          = $this->createUser('admin@example.test', 'admin');

        $this->managerHeaders  = $this->bearer($this->login('manager@example.test')['access_token']);
        $this->employeeHeaders = $this->bearer($this->login('employee@example.test')['access_token']);

        $this->projectA = $this->createProject($this->manager, 'AA', 'A');
        $projectB       = $this->createProject($this->manager, 'BB', 'B');
        // Not visible to the manager.
        $projectC       = $this->createProject($admin, 'CC', 'C');

        foreach ([$this->projectA, $projectB, $projectC] as $project) {
            $this->addProjectMember($project, $this->employee);
        }

        $boardA = $this->createBoard($this->projectA);

        $this->task($boardA, 'No date', $this->employee);
        $this->task($boardA, 'Later', $this->employee, '2030-02-01');
        $this->task($this->createBoard($projectB), 'Sooner', $this->employee, '2030-01-01');
        $this->task($this->createBoard($projectC), 'Hidden', $this->employee, '2030-03-01');
        $this->task($boardA, 'Managers own', $this->manager);
        $closed = $this->task($boardA, 'Closed', $this->employee);
        $this->pdo()->exec("UPDATE tasks SET resolution = 'done', completed_at = NOW() WHERE id = {$closed}");
    }

    private function task(int $board, string $title, int $assignee, ?string $due = null): int
    {
        // Every test project has the employee; the employee may create anywhere.
        $response = $this->request(
            'POST',
            "/api/v1/boards/{$board}/tasks",
            ['title' => $title, 'assignee_id' => $assignee, 'due_date' => $due],
            $this->employeeHeaders,
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['task']['id'];
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<string>
     */
    private function titles(array $headers, string $query = ''): array
    {
        $response = $this->request('GET', '/api/v1/tasks' . $query, null, $headers);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return array_column($this->decode($response)['data']['items'], 'title');
    }

    public function testDefaultsToTheCallersOpenTasksAcrossProjectsSoonestFirst(): void
    {
        self::assertSame(['Sooner', 'Later', 'Hidden', 'No date'], $this->titles($this->employeeHeaders));
    }

    public function testShowsAnotherPersonsTasksOnlyInVisibleProjects(): void
    {
        self::assertSame(
            ['Sooner', 'Later', 'No date'],
            $this->titles($this->managerHeaders, '?assignee_id=' . $this->employee),
        );
    }

    public function testStateSearchAndPaging(): void
    {
        self::assertSame(['Closed'], $this->titles($this->employeeHeaders, '?state=closed'));
        self::assertCount(5, $this->titles($this->employeeHeaders, '?state=all'));
        self::assertSame(['Sooner'], $this->titles($this->employeeHeaders, '?search=BB-1'));
        self::assertSame(['Later'], $this->titles($this->employeeHeaders, '?per_page=1&page=2'));
        self::assertSame(422, $this->request('GET', '/api/v1/tasks?state=nope', null, $this->employeeHeaders)->getStatusCode());
    }

    public function testLeavesOutArchivedProjects(): void
    {
        $this->pdo()->exec("UPDATE projects SET status = 'archived' WHERE id = {$this->projectA}");

        self::assertSame(['Sooner', 'Hidden'], $this->titles($this->employeeHeaders));
    }

    public function testAssigneesCountOnlyVisibleOpenTasks(): void
    {
        $response = $this->request('GET', '/api/v1/tasks/assignees', null, $this->managerHeaders);
        $counts   = array_column($this->decode($response)['data']['assignees'], 'open_tasks', 'id');
        ksort($counts);

        self::assertSame([$this->manager => 1, $this->employee => 3], $counts);
    }

    public function testRequiresSignIn(): void
    {
        self::assertSame(401, $this->request('GET', '/api/v1/tasks')->getStatusCode());
    }
}
