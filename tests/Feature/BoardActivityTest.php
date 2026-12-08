<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Who hears about a card moving, and which cards the board returns.
 */
final class BoardActivityTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    /** @var array<string, string> */
    private array $mover;

    private int $ownerId;

    private int $assigneeId;

    private int $adminId;

    private int $board;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ownerId    = $this->createUser('owner@example.test', 'manager');
        $moverId          = $this->createUser('mover@example.test');
        $this->assigneeId = $this->createUser('assignee@example.test');
        $this->adminId    = $this->createUser('admin@example.test', 'admin');

        $project     = $this->createProject($this->ownerId);
        $this->board = $this->createBoard($project);
        $this->addProjectMember($project, $moverId);
        $this->addProjectMember($project, $this->assigneeId);

        $this->owner = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->mover = $this->bearer($this->login('mover@example.test')['access_token']);
    }

    private function statusId(bool $final, bool $default): int
    {
        $statement = $this->pdo()->prepare(
            'SELECT id FROM board_statuses WHERE board_id = :b AND is_final = :f AND is_default = :d ORDER BY position LIMIT 1'
        );
        $statement->execute(['b' => $this->board, 'f' => (int) $final, 'd' => (int) $default]);

        return (int) $statement->fetchColumn();
    }

    private function newTask(string $title = 'Card'): int
    {
        $response = $this->request(
            'POST',
            "/api/v1/boards/{$this->board}/tasks",
            ['title' => $title, 'assignee_id' => $this->assigneeId],
            $this->owner,
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['task']['id'];
    }

    private function move(int $task, int $status): void
    {
        $response = $this->request('PATCH', "/api/v1/tasks/{$task}/move", ['board_status_id' => $status, 'position' => 0], $this->mover);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @return list<int> recipients of $type notifications
     */
    private function recipients(string $type): array
    {
        $statement = $this->pdo()->prepare('SELECT user_id FROM notifications WHERE type = :t ORDER BY user_id');
        $statement->execute(['t' => $type]);

        return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testAMoveNotifiesThePeopleOnTheTaskAndProjectNotEveryAdmin(): void
    {
        $task = $this->newTask();

        $this->move($task, $this->statusId(final: false, default: false));

        $expected = [$this->ownerId, $this->assigneeId]; // reporter + manager (same person), assignee
        sort($expected);

        self::assertSame($expected, $this->recipients('task.status_changed'));
        self::assertNotContains($this->adminId, $this->recipients('task.status_changed'));
    }

    public function testCompletingATaskSendsOneNotificationPerPersonNotTwo(): void
    {
        $task = $this->newTask();

        $this->move($task, $this->statusId(final: true, default: false));

        $completed = $this->recipients('task.completed');
        $moved     = $this->recipients('task.status_changed');

        self::assertContains($this->assigneeId, $completed);
        self::assertNotContains($this->assigneeId, $moved, 'The assignee already got "task completed".');
    }

    public function testTheBoardHidesCardsCompletedLongAgo(): void
    {
        $open   = $this->newTask('Open');
        $recent = $this->newTask('Done recently');
        $old    = $this->newTask('Done long ago');

        $done = $this->statusId(final: true, default: false);
        $this->move($recent, $done);
        $this->move($old, $done);
        $this->pdo()->prepare('UPDATE tasks SET completed_at = NOW() - INTERVAL 60 DAY WHERE id = :id')->execute(['id' => $old]);

        $board = $this->request('GET', "/api/v1/boards/{$this->board}/tasks", null, $this->owner);
        $ids   = array_column($this->decode($board)['data']['tasks'], 'id');
        sort($ids);
        self::assertSame([$open, $recent], $ids);

        $everything = $this->request('GET', "/api/v1/boards/{$this->board}/tasks?include_old_done=1", null, $this->owner);
        self::assertCount(3, $this->decode($everything)['data']['tasks']);
    }

    public function testDropIndexesCountOnlyTheCardsTheBoardShows(): void
    {
        $old    = $this->newTask('Done long ago');
        $done   = $this->statusId(final: true, default: false);
        $this->move($old, $done);
        $this->pdo()->prepare('UPDATE tasks SET completed_at = NOW() - INTERVAL 60 DAY WHERE id = :id')->execute(['id' => $old]);

        $visible = $this->newTask('Done recently');
        $this->move($visible, $done);
        $third = $this->newTask('Dropped second');

        // The client sees one card in Done ("Done recently") and drops
        // below it, at index 1. The hidden card must not take that slot.
        $response = $this->request('PATCH', "/api/v1/tasks/{$third}/move", ['board_status_id' => $done, 'position' => 1], $this->mover);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $board  = $this->request('GET', "/api/v1/boards/{$this->board}/tasks", null, $this->owner);
        $inDone = array_values(array_filter(
            $this->decode($board)['data']['tasks'],
            static fn (array $t): bool => (int) $t['board_status_id'] === $done,
        ));

        self::assertSame(['Done recently', 'Dropped second'], array_column($inDone, 'title'));
    }
}
