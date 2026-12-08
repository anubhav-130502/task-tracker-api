<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Story points, epics, sprints, the backlog, burndown and velocity.
 */
final class PlanningTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    /** @var array<string, string> */
    private array $member;

    private int $project;

    private int $board;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerId  = $this->createUser('owner@example.test', 'manager');
        $memberId = $this->createUser('dev@example.test');

        $this->project = $this->createProject($ownerId);
        $this->board   = $this->createBoard($this->project, 'Scrum', 'scrum');
        $this->addProjectMember($this->project, $memberId);

        $this->owner  = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->member = $this->bearer($this->login('dev@example.test')['access_token']);
    }

    // ------------------------------------------------------------- helpers

    /**
     * @param array<string, string>|null $as
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(string $method, string $path, ?array $body = null, ?array $as = null): array
    {
        $response = $this->request($method, "/api/v1{$path}", $body, $as ?? $this->owner);

        return [$response->getStatusCode(), $this->decode($response)];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function issue(string $title, array $extra = [], ?int $board = null): array
    {
        [$status, $body] = $this->call('POST', '/boards/' . ($board ?? $this->board) . '/tasks', ['title' => $title] + $extra);
        self::assertSame(201, $status, json_encode($body));

        return $body['data']['task'];
    }

    /** @return array<string, mixed> */
    private function sprint(array $data = []): array
    {
        [$status, $body] = $this->call('POST', "/boards/{$this->board}/sprints", $data);
        self::assertSame(201, $status, json_encode($body));

        return $body['data']['sprint'];
    }

    private function finalStatus(): int
    {
        foreach ($this->call('GET', "/boards/{$this->board}")[1]['data']['board']['statuses'] as $status) {
            if ($status['is_final']) {
                return $status['id'];
            }
        }

        self::fail('No done column');
    }

    /** @return array<string, mixed> */
    private function start(int $sprintId, string $from = '-3 days', string $to = '+10 days'): array
    {
        [$status, $body] = $this->call('POST', "/sprints/{$sprintId}/start", [
            'start_date' => gmdate('Y-m-d', strtotime($from)),
            'end_date'   => gmdate('Y-m-d', strtotime($to)),
        ]);
        self::assertSame(200, $status, json_encode($body));

        return $body['data']['sprint'];
    }

    // ------------------------------------------------------- points & epics

    public function testStoryPointsAndEpicsAreValidated(): void
    {
        $epic  = $this->issue('Checkout', ['type' => 'epic']);
        $story = $this->issue('Pay by card', ['story_points' => 3.4, 'epic_id' => $epic['id']]);

        self::assertSame(3.5, $story['story_points']);
        self::assertSame($epic['task_key'], $story['epic']['task_key']);

        // Not an epic, an epic inside an epic, a subtask in an epic: all refused.
        self::assertSame(422, $this->call('POST', "/boards/{$this->board}/tasks", ['title' => 'X1', 'epic_id' => $story['id']])[0]);
        self::assertSame(422, $this->call('POST', "/boards/{$this->board}/tasks", ['title' => 'X2', 'type' => 'epic', 'epic_id' => $epic['id']])[0]);
        self::assertSame(422, $this->call('POST', "/boards/{$this->board}/tasks", ['title' => 'X3', 'parent_task_id' => $story['id'], 'epic_id' => $epic['id']])[0]);

        // The epic lists its issues; the project lists its epics with progress.
        [, $shown] = $this->call('GET', "/tasks/{$epic['id']}");
        self::assertSame([$story['id']], array_column($shown['data']['task']['epic_issues'], 'id'));

        [, $epics] = $this->call('GET', "/projects/{$this->project}/epics", null, $this->member);
        self::assertSame(1, $epics['data']['epics'][0]['issue_count']);
        self::assertSame(3.5, $epics['data']['epics'][0]['points']);
    }

    public function testAnEpicThatStopsBeingOneReleasesItsIssues(): void
    {
        $epic  = $this->issue('Checkout', ['type' => 'epic']);
        $story = $this->issue('Pay by card', ['epic_id' => $epic['id']]);

        $this->call('PATCH', "/tasks/{$epic['id']}", ['type' => 'story']);

        self::assertNull($this->call('GET', "/tasks/{$story['id']}")[1]['data']['task']['epic_id']);
    }

    // ------------------------------------------------------------- sprints

    public function testSprintsAreForScrumBoardsAndManagers(): void
    {
        $kanban = $this->createBoard($this->project, 'Flow', 'kanban', false);

        self::assertSame(422, $this->call('POST', "/boards/{$kanban}/sprints", [])[0]);
        self::assertSame(403, $this->call('POST', "/boards/{$this->board}/sprints", [], $this->member)[0]);

        $sprint = $this->sprint();
        self::assertSame('TT Sprint 1', $sprint['name']);
        self::assertSame('planned', $sprint['state']);

        [, $list] = $this->call('GET', "/boards/{$this->board}/sprints", null, $this->member);
        self::assertSame([$sprint['id']], array_column($list['data']['sprints'], 'id'));
    }

    public function testPlanningIssuesIntoASprintAndTheBacklog(): void
    {
        $sprint = $this->sprint();
        $epic   = $this->issue('Checkout', ['type' => 'epic']);
        $a      = $this->issue('Alpha', ['story_points' => 3]);
        $b      = $this->issue('Beta', ['story_points' => 5]);
        $sub    = $this->issue('Alpha part', ['parent_task_id' => $a['id']]);

        // Planning is an issue edit, open to members.
        self::assertSame(200, $this->call('PATCH', "/tasks/{$a['id']}", ['sprint_id' => $sprint['id']], $this->member)[0]);
        // Epics and other boards' sprints are refused.
        self::assertSame(422, $this->call('PATCH', "/tasks/{$epic['id']}", ['sprint_id' => $sprint['id']])[0]);

        // The subtask went along with its parent.
        self::assertSame($sprint['id'], $this->call('GET', "/tasks/{$sub['id']}")[1]['data']['task']['sprint_id']);

        [, $body] = $this->call('GET', "/boards/{$this->board}/backlog", null, $this->member);
        $planned  = $body['data']['sprints'][0];

        self::assertSame([$a['id']], array_column($planned['issues'], 'id'));
        self::assertEquals(3.0, $planned['points']);
        // The backlog holds open, top-level, non-epic issues only.
        self::assertSame([$b['id']], array_column($body['data']['backlog'], 'id'));
        self::assertCount(1, $body['data']['epics']);
    }

    public function testAScrumBoardShowsOnlyTheActiveSprint(): void
    {
        $sprint = $this->sprint();
        $a      = $this->issue('Alpha');
        $this->issue('Beta');

        self::assertSame([], $this->call('GET', "/boards/{$this->board}/tasks")[1]['data']['tasks']);

        // A sprint can't start empty.
        self::assertSame(422, $this->call('POST', "/sprints/{$sprint['id']}/start", ['start_date' => '2026-01-01', 'end_date' => '2026-01-14'])[0]);

        $this->call('PATCH', "/tasks/{$a['id']}", ['sprint_id' => $sprint['id']]);
        $this->start($sprint['id']);

        self::assertSame([$a['id']], array_column($this->call('GET', "/boards/{$this->board}/tasks")[1]['data']['tasks'], 'id'));
        self::assertSame($sprint['id'], $this->call('GET', "/boards/{$this->board}")[1]['data']['board']['active_sprint']['id']);

        // Only one at a time.
        $next = $this->sprint();
        $this->call('PATCH', '/tasks/' . $this->issue('Gamma')['id'], ['sprint_id' => $next['id']]);
        self::assertSame(422, $this->call('POST', "/sprints/{$next['id']}/start", ['start_date' => '2026-01-01', 'end_date' => '2026-01-14'])[0]);
    }

    public function testCompletingMovesUnfinishedWorkAndRecordsVelocity(): void
    {
        $sprint = $this->sprint();
        $next   = $this->sprint();
        $done   = $this->issue('Shipped', ['story_points' => 5]);
        $open   = $this->issue('Unfinished', ['story_points' => 3]);

        foreach ([$done, $open] as $issue) {
            $this->call('PATCH', "/tasks/{$issue['id']}", ['sprint_id' => $sprint['id']]);
        }

        self::assertEquals(8.0, $this->start($sprint['id'])['committed_points']);

        $this->call('PATCH', "/tasks/{$done['id']}/move", ['board_status_id' => $this->finalStatus(), 'position' => 0]);

        // Only a planned sprint of this board can take the leftovers.
        self::assertSame(422, $this->call('POST', "/sprints/{$sprint['id']}/complete", ['move_to' => $sprint['id']])[0]);

        [$status, $body] = $this->call('POST', "/sprints/{$sprint['id']}/complete", ['move_to' => $next['id']]);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame('closed', $body['data']['sprint']['state']);
        self::assertEquals(5.0, $body['data']['sprint']['completed_points']);
        self::assertSame(1, $body['data']['sprint']['moved_issues']);

        self::assertSame($next['id'], $this->call('GET', "/tasks/{$open['id']}")[1]['data']['task']['sprint_id']);
        // A finished sprint can't be planned into.
        self::assertSame(422, $this->call('PATCH', "/tasks/{$open['id']}", ['sprint_id' => $sprint['id']])[0]);

        [, $velocity] = $this->call('GET', "/boards/{$this->board}/velocity", null, $this->member);
        self::assertEquals([['committed' => 8, 'completed' => 5]], array_map(
            static fn (array $s): array => ['committed' => $s['committed'], 'completed' => $s['completed']],
            $velocity['data']['sprints'],
        ));
        self::assertEquals(5.0, $velocity['data']['average']);
    }

    public function testBurndownCountsDownAsIssuesAreDone(): void
    {
        $sprint = $this->sprint();
        $a      = $this->issue('Alpha', ['story_points' => 5]);
        $b      = $this->issue('Beta', ['story_points' => 3]);

        foreach ([$a, $b] as $issue) {
            $this->call('PATCH', "/tasks/{$issue['id']}", ['sprint_id' => $sprint['id']]);
        }

        $this->start($sprint['id'], '-2 days', '+2 days');
        $this->call('PATCH', "/tasks/{$a['id']}/move", ['board_status_id' => $this->finalStatus(), 'position' => 0]);

        [$status, $body] = $this->call('GET', "/sprints/{$sprint['id']}/report", null, $this->member);
        self::assertSame(200, $status, json_encode($body));

        $days = $body['data']['days'];
        self::assertCount(5, $days);
        self::assertEquals(8.0, $days[0]['remaining']);   // before anything was done
        self::assertEquals(3.0, $days[2]['remaining']);   // today, after Alpha
        self::assertNull($days[4]['remaining']);        // still to come
        self::assertEquals(8.0, $days[0]['ideal']);
        self::assertEquals(0.0, $days[4]['ideal']);
    }

    public function testOnlyAPlannedSprintCanBeDeletedAndItsIssuesReturnToTheBacklog(): void
    {
        $sprint = $this->sprint();
        $a      = $this->issue('Alpha');
        $this->call('PATCH', "/tasks/{$a['id']}", ['sprint_id' => $sprint['id']]);

        self::assertSame(200, $this->call('DELETE', "/sprints/{$sprint['id']}")[0]);
        self::assertNull($this->call('GET', "/tasks/{$a['id']}")[1]['data']['task']['sprint_id']);

        $running = $this->sprint();
        $this->call('PATCH', "/tasks/{$a['id']}", ['sprint_id' => $running['id']]);
        $this->start($running['id']);
        self::assertSame(422, $this->call('DELETE', "/sprints/{$running['id']}")[0]);
    }

    public function testBulkPlanningIntoASprint(): void
    {
        $sprint = $this->sprint();
        $a      = $this->issue('Alpha');
        $b      = $this->issue('Beta');

        [, $body] = $this->call('POST', "/projects/{$this->project}/tasks/bulk", [
            'action'   => 'update',
            'task_ids' => [$a['id'], $b['id']],
            'changes'  => ['sprint_id' => $sprint['id'], 'story_points' => 2],
        ]);

        self::assertSame([$a['id'], $b['id']], $body['data']['succeeded'], json_encode($body));
        self::assertEquals(4.0, $this->call('GET', "/boards/{$this->board}/backlog")[1]['data']['sprints'][0]['points']);
    }
}
