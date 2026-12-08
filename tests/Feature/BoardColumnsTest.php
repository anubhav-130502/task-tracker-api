<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Editing a board's own columns (/boards/{id}/statuses), plus subtasks and
 * time spent on tasks.
 */
final class BoardColumnsTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    /** @var array<string, string> */
    private array $member;

    private int $board;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerId  = $this->createUser('owner@example.test', 'manager');
        $memberId = $this->createUser('dev@example.test');

        $project     = $this->createProject($ownerId);
        $this->board = $this->createBoard($project);
        $this->addProjectMember($project, $memberId);

        $this->owner  = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->member = $this->bearer($this->login('dev@example.test')['access_token']);
    }

    // ------------------------------------------------------------- helpers

    /**
     * @return list<array<string, mixed>>
     */
    private function columns(): array
    {
        return $this->decode($this->request('GET', "/api/v1/boards/{$this->board}", null, $this->owner))['data']['board']['statuses'];
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function call(string $method, string $path, ?array $body = null, ?array $as = null): array
    {
        $response = $this->request($method, "/api/v1/boards/{$this->board}/statuses{$path}", $body, $as ?? $this->owner);

        return [$response->getStatusCode(), $this->decode($response)];
    }

    /** @return array<string, mixed> */
    private function column(string $name): array
    {
        foreach ($this->columns() as $column) {
            if ($column['name'] === $name) {
                return $column;
            }
        }

        self::fail("No column named {$name}");
    }

    /** @return array<string, mixed> */
    private function finalColumn(): array
    {
        foreach ($this->columns() as $column) {
            if ($column['is_final']) {
                return $column;
            }
        }

        self::fail('No final column');
    }

    /** @return array<string, mixed> */
    private function defaultColumn(): array
    {
        foreach ($this->columns() as $column) {
            if ($column['is_default']) {
                return $column;
            }
        }

        self::fail('No default column');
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

    private function completedAt(int $taskId): ?string
    {
        $statement = $this->pdo()->prepare('SELECT completed_at FROM tasks WHERE id = :id');
        $statement->execute(['id' => $taskId]);

        $value = $statement->fetchColumn();

        return $value === false ? null : $value;
    }

    // ------------------------------------------------------------- columns

    public function testAManagerAddsAColumnAtTheEndWithAWipLimit(): void
    {
        $before = count($this->columns());

        [$status, $body] = $this->call('POST', '', ['name' => 'Blocked', 'category' => 'in_progress', 'color' => '#EF4444', 'wip_limit' => 3]);

        self::assertSame(201, $status, json_encode($body));
        self::assertCount($before + 1, $body['data']['statuses']);

        $blocked = end($body['data']['statuses']);
        self::assertSame('Blocked', $blocked['name']);
        self::assertSame(3, $blocked['wip_limit']);
        self::assertSame(max(array_map(static fn (array $c): int => $c['position'], $body['data']['statuses'])), $blocked['position']);
    }

    public function testAnEmployeeCannotEditColumns(): void
    {
        [$status] = $this->call('POST', '', ['name' => 'Blocked'], $this->member);

        self::assertSame(403, $status);
    }

    public function testColumnNamesAreUniquePerBoard(): void
    {
        $existing = $this->columns()[0]['name'];

        [$status, $body] = $this->call('POST', '', ['name' => strtoupper($existing)]);

        self::assertSame(422, $status);
        self::assertSame('name', $body['errors'][0]['field']);
    }

    public function testRenameAndClearTheWipLimit(): void
    {
        $column = $this->columns()[0];
        $this->call('PATCH', "/{$column['id']}", ['wip_limit' => 2]);

        [$status, $body] = $this->call('PATCH', "/{$column['id']}", ['name' => 'Backlog', 'wip_limit' => null]);

        self::assertSame(200, $status, json_encode($body));
        $renamed = $this->column('Backlog');
        self::assertNull($renamed['wip_limit']);
        self::assertSame('backlog', $renamed['slug']);
    }

    public function testReorderNeedsExactlyTheBoardsColumns(): void
    {
        $ids = array_map(static fn (array $c): int => $c['id'], $this->columns());

        [$status, $body] = $this->call('PUT', '/order', ['status_ids' => array_reverse($ids)]);
        self::assertSame(200, $status, json_encode($body));
        self::assertSame(array_reverse($ids), array_map(static fn (array $c): int => $c['id'], $this->columns()));

        [$status] = $this->call('PUT', '/order', ['status_ids' => array_slice($ids, 1)]);
        self::assertSame(422, $status);
    }

    public function testThereIsAlwaysExactlyOneDefaultColumn(): void
    {
        $default = $this->defaultColumn();
        $other   = $this->finalColumn();

        [$status] = $this->call('PATCH', "/{$default['id']}", ['is_default' => false]);
        self::assertSame(422, $status);

        $this->call('PATCH', "/{$other['id']}", ['is_default' => true]);

        $defaults = array_filter($this->columns(), static fn (array $c): bool => $c['is_default']);
        self::assertSame([$other['id']], array_values(array_map(static fn (array $c): int => $c['id'], $defaults)));
    }

    public function testDeletingAColumnWithCardsNeedsATargetAndMovesThemToItsEnd(): void
    {
        $default = $this->defaultColumn();
        $final   = $this->finalColumn();

        $first  = $this->createTask('First');
        $second = $this->createTask('Second');
        $done   = $this->createTask('Already done', ['board_status_id' => $final['id']]);

        [$status, $body] = $this->call('DELETE', "/{$default['id']}");
        self::assertSame(422, $status);
        self::assertSame('move_to', $body['errors'][0]['field']);
        self::assertStringContainsString('2 cards', $body['errors'][0]['message']);

        // Moving into a final column completes the moved cards.
        [$status, $body] = $this->call('DELETE', "/{$default['id']}?move_to={$final['id']}");
        self::assertSame(200, $status, json_encode($body));

        $ids = array_map(static fn (array $c): int => $c['id'], $body['data']['statuses']);
        self::assertNotContains($default['id'], $ids);
        self::assertSame(range(0, count($ids) - 1), array_map(static fn (array $c): int => $c['position'], $body['data']['statuses']));

        // The deleted default passed its role on to where the cards went.
        self::assertSame($final['id'], $this->defaultColumn()['id']);

        $cards = $this->decode($this->request('GET', "/api/v1/boards/{$this->board}/tasks", null, $this->owner))['data']['tasks'];
        $order = array_map(static fn (array $t): int => $t['id'], array_values(array_filter($cards, static fn (array $t): bool => $t['board_status_id'] === $final['id'])));
        self::assertSame([$done['id'], $first['id'], $second['id']], $order);
        self::assertNotNull($this->completedAt($first['id']));
    }

    public function testTheLastColumnCannotBeDeleted(): void
    {
        $columns = $this->columns();
        $keep    = array_pop($columns);
        $this->call('PATCH', "/{$keep['id']}", ['is_default' => true]);

        foreach ($columns as $column) {
            [$status] = $this->call('DELETE', "/{$column['id']}");
            self::assertSame(200, $status);
        }

        [$status, $body] = $this->call('DELETE', "/{$keep['id']}");
        self::assertSame(422, $status);
        self::assertStringContainsString('at least one column', $body['errors'][0]['message']);
    }

    public function testMakingAColumnDoneCompletesItsCardsAndUndoingReopensThem(): void
    {
        $default = $this->defaultColumn();
        $task    = $this->createTask('Card');

        $this->call('PATCH', "/{$default['id']}", ['is_final' => true]);
        self::assertNotNull($this->completedAt($task['id']));

        $this->call('PATCH', "/{$default['id']}", ['is_final' => false]);
        self::assertNull($this->completedAt($task['id']));
    }

    public function testAColumnChangeChangesTheBoardVersion(): void
    {
        $version = $this->decode($this->request('GET', "/api/v1/boards/{$this->board}/tasks", null, $this->member))['data']['version'];

        $this->call('POST', '', ['name' => 'Blocked']);

        $after = $this->decode($this->request('GET', "/api/v1/boards/{$this->board}/tasks?version={$version}", null, $this->member))['data'];
        self::assertArrayNotHasKey('unchanged', $after);
    }

    // ------------------------------------------------------------ subtasks

    public function testSubtasksShowOnTheParentAndCountOnItsCard(): void
    {
        $parent = $this->createTask('Parent');
        $sub    = $this->createTask('Child one', ['parent_task_id' => $parent['id']]);
        $this->createTask('Child two', ['parent_task_id' => $parent['id'], 'board_status_id' => $this->finalColumn()['id']]);

        $shown = $this->decode($this->request('GET', "/api/v1/tasks/{$parent['id']}", null, $this->member))['data']['task'];
        self::assertSame(['Child one', 'Child two'], array_map(static fn (array $t): string => $t['title'], $shown['subtasks']));

        $child = $this->decode($this->request('GET', "/api/v1/tasks/{$sub['id']}", null, $this->member))['data']['task'];
        self::assertSame($parent['task_key'], $child['parent']['task_key']);

        $cards = $this->decode($this->request('GET', "/api/v1/boards/{$this->board}/tasks", null, $this->member))['data']['tasks'];
        $card  = array_values(array_filter($cards, static fn (array $t): bool => $t['id'] === $parent['id']))[0];
        self::assertSame(2, $card['subtask_count']);
        self::assertSame(1, $card['subtasks_done']);
    }

    public function testSubtasksAreOneLevelDeep(): void
    {
        $parent = $this->createTask('Parent');
        $child  = $this->createTask('Child', ['parent_task_id' => $parent['id']]);

        $grandchild = $this->request('POST', "/api/v1/boards/{$this->board}/tasks", ['title' => 'Grandchild', 'parent_task_id' => $child['id']], $this->owner);
        self::assertSame(422, $grandchild->getStatusCode());

        // ...and a card with subtasks cannot itself become one.
        $other = $this->createTask('Other');
        $nest  = $this->request('PATCH', "/api/v1/tasks/{$parent['id']}", ['parent_task_id' => $other['id']], $this->owner);
        self::assertSame(422, $nest->getStatusCode());

        $self = $this->request('PATCH', "/api/v1/tasks/{$other['id']}", ['parent_task_id' => $other['id']], $this->owner);
        self::assertSame(422, $self->getStatusCode());
    }

    public function testASubtaskCanBeDetached(): void
    {
        $parent = $this->createTask('Parent');
        $child  = $this->createTask('Child', ['parent_task_id' => $parent['id']]);

        $response = $this->request('PATCH', "/api/v1/tasks/{$child['id']}", ['parent_task_id' => null], $this->owner);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNull($this->decode($response)['data']['task']['parent_task_id']);
    }

    public function testTheParentMustBeOnTheSameBoard(): void
    {
        $otherBoard = $this->createBoard($this->decode($this->request('GET', "/api/v1/boards/{$this->board}", null, $this->owner))['data']['board']['project_id'], 'Other board', 'kanban', false);
        $response   = $this->request('POST', "/api/v1/boards/{$otherBoard}/tasks", ['title' => 'Elsewhere'], $this->owner);
        $elsewhere  = $this->decode($response)['data']['task'];

        $attempt = $this->request('POST', "/api/v1/boards/{$this->board}/tasks", ['title' => 'Child', 'parent_task_id' => $elsewhere['id']], $this->owner);

        self::assertSame(422, $attempt->getStatusCode());
    }

    public function testDeletingAParentDeletesItsSubtasks(): void
    {
        $parent = $this->createTask('Parent');
        $child  = $this->createTask('Child', ['parent_task_id' => $parent['id']]);

        self::assertSame(200, $this->request('DELETE', "/api/v1/tasks/{$parent['id']}", null, $this->owner)->getStatusCode());

        self::assertSame(404, $this->request('GET', "/api/v1/tasks/{$child['id']}", null, $this->owner)->getStatusCode());
    }

    // --------------------------------------------------------- time spent

    public function testTimeSpentIsSavedAndKeptByOtherEdits(): void
    {
        $task = $this->createTask('Timed', ['estimate_minutes' => 120, 'spent_minutes' => 30]);
        self::assertSame(30, $task['spent_minutes']);

        $this->request('PATCH', "/api/v1/tasks/{$task['id']}", ['spent_minutes' => 90], $this->owner);
        $after = $this->decode($this->request('PATCH', "/api/v1/tasks/{$task['id']}", ['title' => 'Timed, renamed'], $this->owner))['data']['task'];

        self::assertSame(90, $after['spent_minutes']);

        $negative = $this->request('PATCH', "/api/v1/tasks/{$task['id']}", ['spent_minutes' => -5], $this->owner);
        self::assertSame(422, $negative->getStatusCode());
    }
}
