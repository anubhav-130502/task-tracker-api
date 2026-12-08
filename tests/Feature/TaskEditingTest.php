<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Partial task updates, the project task-list search, @-mentions by id, and
 * the audit trail / notifications around deleting things.
 */
final class TaskEditingTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    /** @var array<string, string> */
    private array $member;

    private int $ownerId;

    private int $memberId;

    private int $project;

    private int $board;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ownerId  = $this->createUser('owner@example.test', 'manager');
        $this->memberId = $this->createUser('dev@example.test');

        $this->project = $this->createProject($this->ownerId);
        $this->board   = $this->createBoard($this->project);
        $this->addProjectMember($this->project, $this->memberId);

        $this->owner  = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->member = $this->bearer($this->login('dev@example.test')['access_token']);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function task(string $title, array $extra = []): int
    {
        $response = $this->request('POST', "/api/v1/boards/{$this->board}/tasks", ['title' => $title] + $extra, $this->owner);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['task']['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function show(int $task): array
    {
        return $this->decode($this->request('GET', "/api/v1/tasks/{$task}", null, $this->owner))['data']['task'];
    }

    private function column(string $sql, array $bindings): mixed
    {
        $statement = $this->pdo()->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetchColumn();
    }

    // ------------------------------------------------------- partial update (35)

    public function testFieldsLeftOutOfAnUpdateKeepTheirValue(): void
    {
        $task = $this->task('Original', ['description' => 'Keep me']);

        $response = $this->request('PATCH', "/api/v1/tasks/{$task}", ['due_date' => '2030-01-15'], $this->owner);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $after = $this->show($task);
        self::assertSame('Original', $after['title']);
        self::assertSame('Keep me', $after['description'], 'A missing description used to clear it.');
        self::assertSame('2030-01-15', substr((string) $after['due_date'], 0, 10));
    }

    public function testAnExplicitNullStillClearsAField(): void
    {
        $task = $this->task('Original', ['description' => 'Remove me']);

        $this->request('PUT', "/api/v1/tasks/{$task}", ['description' => null], $this->owner);

        self::assertNull($this->show($task)['description']);
    }

    public function testAnEmptyTitleIsStillRejected(): void
    {
        $task = $this->task('Original');

        self::assertSame(422, $this->request('PATCH', "/api/v1/tasks/{$task}", ['title' => ''], $this->owner)->getStatusCode());
        self::assertSame('Original', $this->show($task)['title']);
    }

    // --------------------------------------------------- task list search (22)

    /**
     * @return list<string>
     */
    private function listTitles(string $search): array
    {
        $response = $this->request('GET', "/api/v1/projects/{$this->project}/tasks?search=" . rawurlencode($search), null, $this->owner);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $titles = array_column($this->decode($response)['data']['items'], 'title');
        sort($titles);

        return $titles;
    }

    public function testTheTaskListSearchMatchesWordsShortWordsAndKeys(): void
    {
        $this->task('Payment gateway timeout');
        $this->task('QA sign-off', ['description' => 'Before the release']);
        $this->task('Unrelated');

        self::assertSame(['Payment gateway timeout'], $this->listTitles('gateway'));
        self::assertSame(['Payment gateway timeout'], $this->listTitles('paym'));
        self::assertSame(['QA sign-off'], $this->listTitles('QA'));
        self::assertSame(['QA sign-off'], $this->listTitles('release'));
        self::assertSame(['Unrelated'], $this->listTitles('TT-3'));
    }

    // ------------------------------------------------------------ mentions (16)

    private function mentions(int $userId): int
    {
        return (int) $this->column(
            "SELECT COUNT(*) FROM notifications WHERE user_id = :u AND type = 'comment.mention'",
            ['u' => $userId],
        );
    }

    public function testAMentionByIdReachesThatPersonEvenWithANamesake(): void
    {
        // A second "Test User" on the project - createUser gives everyone that name.
        $twinId = $this->createUser('twin@example.test');
        $this->addProjectMember($this->project, $twinId);

        $task = $this->task('Discuss');
        $body = "Can you look, @[Test User|{$this->memberId}]?";

        $posted = $this->request('POST', "/api/v1/tasks/{$task}/comments", ['body' => $body], $this->owner);
        self::assertSame(201, $posted->getStatusCode(), (string) $posted->getBody());

        self::assertSame(1, $this->mentions($this->memberId));
        self::assertSame(0, $this->mentions($twinId));
    }

    public function testAnAmbiguousNameOnlyMentionNotifiesNobody(): void
    {
        $twinId = $this->createUser('twin@example.test');
        $this->addProjectMember($this->project, $twinId);

        $task = $this->task('Discuss');
        $this->request('POST', "/api/v1/tasks/{$task}/comments", ['body' => 'Hey @[Test User]'], $this->owner);

        self::assertSame(0, $this->mentions($this->memberId));
        self::assertSame(0, $this->mentions($twinId));
    }

    public function testMentionNotificationsShowReadableText(): void
    {
        $task = $this->task('Discuss');
        $this->request('POST', "/api/v1/tasks/{$task}/comments", ['body' => "Thanks @[Test User|{$this->memberId}]!"], $this->owner);

        $body = (string) $this->column(
            "SELECT body FROM notifications WHERE user_id = :u AND type = 'comment.mention'",
            ['u' => $this->memberId],
        );

        self::assertSame('Thanks @Test User!', $body);
    }

    // ---------------------------------------------- deletion audit trail (32)

    public function testDeletingATaskIsRecordedInTheActivityLog(): void
    {
        $task = $this->task('Short-lived');

        self::assertSame(200, $this->request('DELETE', "/api/v1/tasks/{$task}", null, $this->owner)->getStatusCode());

        self::assertSame(1, (int) $this->column(
            "SELECT COUNT(*) FROM activity_logs WHERE subject_type = 'task' AND subject_id = :t AND action = 'deleted' AND user_id = :u",
            ['t' => $task, 'u' => $this->ownerId],
        ));
    }

    public function testNotificationsAboutADeletedTaskSaySoInsteadOfLinkingToIt(): void
    {
        $task = $this->task('Assigned then deleted', ['assignee_id' => $this->memberId]);

        $before = $this->decode($this->request('GET', '/api/v1/notifications', null, $this->member))['data']['items'];
        self::assertNotEmpty($before);
        self::assertFalse($before[0]['target_deleted']);
        self::assertSame($this->board, $before[0]['board_id']);

        $this->request('DELETE', "/api/v1/tasks/{$task}", null, $this->owner);

        $after = $this->decode($this->request('GET', '/api/v1/notifications', null, $this->member))['data']['items'];
        self::assertTrue($after[0]['target_deleted']);
        self::assertNull($after[0]['board_id']);
    }
}
