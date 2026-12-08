<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * A board's workflow: which moves are allowed, what a column requires of a
 * card entering it, and resolutions ("done" vs "won't do") on closed cards.
 */
final class WorkflowTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    /** @var array<string, string> */
    private array $member;

    private int $memberId;

    private int $project;

    private int $board;

    /** @var array<string, array<string, mixed>> Columns by slug. */
    private array $columns;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerId        = $this->createUser('owner@example.test', 'manager');
        $this->memberId = $this->createUser('dev@example.test');

        $this->project = $this->createProject($ownerId);
        $this->board   = $this->createBoard($this->project);
        $this->addProjectMember($this->project, $this->memberId);

        $this->owner  = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->member = $this->bearer($this->login('dev@example.test')['access_token']);

        $this->columns = [];

        foreach ($this->board()['statuses'] as $status) {
            $this->columns[$status['slug']] = $status;
        }
    }

    // ------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private function board(): array
    {
        return $this->decode($this->request('GET', "/api/v1/boards/{$this->board}", null, $this->owner))['data']['board'];
    }

    private function statusId(string $which): int
    {
        foreach ($this->columns as $column) {
            if ($which === 'default' && $column['is_default']) {
                return $column['id'];
            }

            if ($which === 'final' && $column['is_final']) {
                return $column['id'];
            }

            if ($which === 'middle' && !$column['is_default'] && !$column['is_final']) {
                return $column['id'];
            }
        }

        self::fail("No {$which} column");
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function createTask(string $title, array $extra = []): array
    {
        $response = $this->request('POST', "/api/v1/boards/{$this->board}/tasks", ['title' => $title] + $extra, $this->owner);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['data']['task'];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function move(int $taskId, int $statusId, array $extra = [], ?array $as = null): array
    {
        $response = $this->request('PATCH', "/api/v1/tasks/{$taskId}/move", ['board_status_id' => $statusId, 'position' => 0] + $extra, $as ?? $this->member);

        return [$response->getStatusCode(), $this->decode($response)];
    }

    /** @param list<array{from_status_id: int, to_status_ids: list<int>}> $rules */
    private function setWorkflow(array $rules, ?array $as = null): int
    {
        return $this->request('PUT', "/api/v1/boards/{$this->board}/transitions", ['transitions' => $rules], $as ?? $this->owner)->getStatusCode();
    }

    /** @param list<string> $fields */
    private function require(int $statusId, array $fields): void
    {
        $response = $this->request('PATCH', "/api/v1/boards/{$this->board}/statuses/{$statusId}", ['required_fields' => $fields], $this->owner);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    // ------------------------------------------------------------ workflow

    public function testABoardWithoutRulesAllowsEveryMove(): void
    {
        $task = $this->createTask('Card');

        [$status] = $this->move($task['id'], $this->statusId('final'));

        self::assertSame(200, $status);
    }

    public function testOnlyTheAllowedMovesWorkAndReorderingAlwaysDoes(): void
    {
        $todo   = $this->statusId('default');
        $middle = $this->statusId('middle');
        $done   = $this->statusId('final');

        self::assertSame(200, $this->setWorkflow([['from_status_id' => $todo, 'to_status_ids' => [$middle]]]));

        $card = $this->createTask('Card');
        $this->createTask('Other');

        [$status, $body] = $this->move($card['id'], $done);
        self::assertSame(422, $status);
        self::assertStringContainsString("can't move", $body['errors'][0]['message']);

        // Reordering inside the column is not a transition.
        [$status] = $this->move($card['id'], $todo, ['position' => 1]);
        self::assertSame(200, $status);

        [$status] = $this->move($card['id'], $middle);
        self::assertSame(200, $status);

        // The middle column has no rules: anything goes from there.
        [$status] = $this->move($card['id'], $done);
        self::assertSame(200, $status);

        $rules = $this->board()['transitions'];
        self::assertSame([['from_status_id' => $todo, 'to_status_ids' => [$middle]]], $rules);
    }

    public function testOnlyManagersEditTheWorkflowAndOnlyWithThisBoardsColumns(): void
    {
        $todo = $this->statusId('default');

        self::assertSame(403, $this->setWorkflow([['from_status_id' => $todo, 'to_status_ids' => [$this->statusId('final')]]], $this->member));
        self::assertSame(422, $this->setWorkflow([['from_status_id' => $todo, 'to_status_ids' => [999999]]]));

        // An empty list lifts every restriction.
        $this->setWorkflow([['from_status_id' => $todo, 'to_status_ids' => [$this->statusId('final')]]]);
        self::assertSame(200, $this->setWorkflow([]));
        self::assertSame([], $this->board()['transitions']);
    }

    public function testDeletingAColumnRedirectsTheRulesThatLedToIt(): void
    {
        $todo   = $this->statusId('default');
        $middle = $this->statusId('middle');
        $done   = $this->statusId('final');

        $this->setWorkflow([['from_status_id' => $todo, 'to_status_ids' => [$middle]]]);

        $response = $this->request('DELETE', "/api/v1/boards/{$this->board}/statuses/{$middle}?move_to={$done}", null, $this->owner);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        // From To Do you could go to the deleted column; now to where its cards went.
        self::assertSame([['from_status_id' => $todo, 'to_status_ids' => [$done]]], $this->board()['transitions']);
    }

    // ----------------------------------------------------- required fields

    public function testAColumnCanRequireAnAssigneeWhichTheMoveCanSupply(): void
    {
        $middle = $this->statusId('middle');
        $this->require($middle, ['assignee']);

        $card = $this->createTask('Card');

        [$status, $body] = $this->move($card['id'], $middle);
        self::assertSame(422, $status);
        self::assertSame('assignee_id', $body['errors'][0]['field']);

        [$status, $body] = $this->move($card['id'], $middle, ['assignee_id' => $this->memberId], $this->owner);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame($this->memberId, $body['data']['task']['assignee']['id']);

        // ...and the new assignee is told, as with any assignment.
        $count = $this->pdo()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :u AND type = 'task.assigned'");
        $count->execute(['u' => $this->memberId]);
        self::assertSame(1, (int) $count->fetchColumn());
    }

    public function testEverythingMissingIsReportedAtOnce(): void
    {
        $done = $this->statusId('final');
        $this->require($done, ['assignee', 'spent_time', 'resolution']);

        $card = $this->createTask('Card');

        [$status, $body] = $this->move($card['id'], $done);

        self::assertSame(422, $status);
        self::assertEqualsCanonicalizing(
            ['assignee_id', 'spent_minutes', 'resolution'],
            array_map(static fn (array $e): string => $e['field'], $body['errors']),
        );

        [$status, $body] = $this->move($card['id'], $done, [
            'assignee_id'   => $this->memberId,
            'spent_minutes' => 45,
            'resolution'    => 'wont_do',
        ]);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame(45, $body['data']['task']['spent_minutes']);
        self::assertSame('wont_do', $body['data']['task']['resolution']);
    }

    // ---------------------------------------------------------- resolution

    public function testEnteringADoneColumnResolvesAsDoneByDefaultAndLeavingReopens(): void
    {
        $card = $this->createTask('Card');

        [, $body] = $this->move($card['id'], $this->statusId('final'));
        self::assertSame('done', $body['data']['task']['resolution']);
        self::assertNotNull($body['data']['task']['completed_at']);

        [, $body] = $this->move($card['id'], $this->statusId('default'));
        self::assertNull($body['data']['task']['resolution']);
        self::assertNull($body['data']['task']['completed_at']);
    }

    public function testACardCreatedInADoneColumnIsResolved(): void
    {
        $card = $this->createTask('Born done', ['board_status_id' => $this->statusId('final')]);

        self::assertSame('done', $card['resolution']);
        self::assertNotNull($card['completed_at']);
    }

    public function testAClosedCardsResolutionCanBeChangedButAnOpenCardHasNone(): void
    {
        $open   = $this->createTask('Open');
        $closed = $this->createTask('Closed', ['board_status_id' => $this->statusId('final')]);

        $response = $this->request('PATCH', "/api/v1/tasks/{$closed['id']}", ['resolution' => 'duplicate'], $this->owner);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('duplicate', $this->decode($response)['data']['task']['resolution']);

        self::assertSame(422, $this->request('PATCH', "/api/v1/tasks/{$closed['id']}", ['resolution' => null], $this->owner)->getStatusCode());
        self::assertSame(422, $this->request('PATCH', "/api/v1/tasks/{$open['id']}", ['resolution' => 'done'], $this->owner)->getStatusCode());
    }

    public function testOnlyCardsResolvedAsDoneCountAsCompletedWork(): void
    {
        $done   = $this->statusId('final');
        $first  = $this->createTask('Delivered', ['assignee_id' => $this->memberId]);
        $second = $this->createTask('Dropped', ['assignee_id' => $this->memberId]);
        $this->createTask('Still open', ['assignee_id' => $this->memberId]);

        $this->move($first['id'], $done);
        $this->move($second['id'], $done, ['resolution' => 'wont_do']);

        $dashboard = $this->decode($this->request('GET', '/api/v1/dashboard', null, $this->member))['data'];
        $counts    = $dashboard['counts'] ?? $dashboard['summary'] ?? $dashboard;
        self::assertSame(1, $counts['completed'], json_encode($dashboard));
        self::assertSame(1, $counts['assigned'], json_encode($dashboard));

        $progress = $this->decode($this->request('GET', '/api/v1/reports/project-progress', null, $this->owner))['data'];
        $project  = $this->project;
        $row      = array_values(array_filter($progress['items'] ?? $progress['projects'] ?? $progress, static fn ($r): bool => is_array($r) && ($r['id'] ?? null) === $project))[0];

        self::assertSame(1, $row['completed_tasks']);
        self::assertSame(1, $row['closed_other_tasks']);
        // 1 delivered out of the 2 that weren't dropped.
        self::assertSame(50, $row['percent_complete']);
    }
}
