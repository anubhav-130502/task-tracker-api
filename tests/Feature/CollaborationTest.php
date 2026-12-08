<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Issue links, watchers, bulk changes and finding an issue by key.
 */
final class CollaborationTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    /** @var array<string, string> */
    private array $member;

    /** @var array<string, string> */
    private array $outsider;

    private int $ownerId;

    private int $memberId;

    private int $project;

    private int $board;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ownerId  = $this->createUser('owner@example.test', 'manager');
        $this->memberId = $this->createUser('dev@example.test');
        $this->createUser('outsider@example.test');

        $this->project = $this->createProject($this->ownerId);
        $this->board   = $this->createBoard($this->project);
        $this->addProjectMember($this->project, $this->memberId);

        $this->owner    = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->member   = $this->bearer($this->login('dev@example.test')['access_token']);
        $this->outsider = $this->bearer($this->login('outsider@example.test')['access_token']);
    }

    // ------------------------------------------------------------- helpers

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function createTask(string $title, array $extra = [], ?int $board = null): array
    {
        $board ??= $this->board;
        $response = $this->request('POST', "/api/v1/boards/{$board}/tasks", ['title' => $title] + $extra, $this->owner);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['data']['task'];
    }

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

    private function notificationsFor(int $userId, string $type): int
    {
        $statement = $this->pdo()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND type = :t');
        $statement->execute(['u' => $userId, 't' => $type]);

        return (int) $statement->fetchColumn();
    }

    private function statusId(bool $final): int
    {
        [, $body] = $this->call('GET', "/boards/{$this->board}");

        foreach ($body['data']['board']['statuses'] as $status) {
            if ($status['is_final'] === $final && ($final || !$status['is_default'])) {
                return $status['id'];
            }
        }

        self::fail('No such column');
    }

    // ------------------------------------------------------------- by key

    public function testAnIssueOpensByItsKeyInAnyCase(): void
    {
        $task = $this->createTask('Find me');

        [$status, $body] = $this->call('GET', '/tasks/key/' . strtolower($task['task_key']), null, $this->member);
        self::assertSame(200, $status);
        self::assertSame($task['id'], $body['data']['task']['id']);
        self::assertArrayHasKey('links', $body['data']['task']);
        self::assertArrayHasKey('watchers', $body['data']['task']);

        self::assertSame(404, $this->call('GET', '/tasks/key/NOPE-999')[0]);
        self::assertSame(403, $this->call('GET', '/tasks/key/' . $task['task_key'], null, $this->outsider)[0]);
    }

    // -------------------------------------------------------------- links

    public function testALinkReadsCorrectlyFromBothEnds(): void
    {
        $api = $this->createTask('API');
        $ui  = $this->createTask('UI');

        [$status, $body] = $this->call('POST', "/tasks/{$api['id']}/links", ['relation' => 'blocks', 'target_key' => $ui['task_key']], $this->member);
        self::assertSame(201, $status, json_encode($body));
        self::assertSame('blocks', $body['data']['links'][0]['label']);
        self::assertSame($ui['task_key'], $body['data']['links'][0]['task']['task_key']);

        [, $body] = $this->call('GET', "/tasks/{$ui['id']}/links", null, $this->member);
        self::assertSame('is blocked by', $body['data']['links'][0]['label']);
        self::assertSame('is_blocked_by', $body['data']['links'][0]['relation']);
        self::assertSame($api['task_key'], $body['data']['links'][0]['task']['task_key']);

        // "UI is blocked by API" is the same link: not added twice.
        [$status] = $this->call('POST', "/tasks/{$ui['id']}/links", ['relation' => 'is_blocked_by', 'target_task_id' => $api['id']]);
        self::assertSame(422, $status);
    }

    public function testRelatesIsOneLinkWhicheverSideAddsItAndSelfLinksAreRefused(): void
    {
        $a = $this->createTask('Alpha');
        $b = $this->createTask('Beta');

        self::assertSame(201, $this->call('POST', "/tasks/{$a['id']}/links", ['relation' => 'relates', 'target_key' => $b['task_key']])[0]);
        self::assertSame(422, $this->call('POST', "/tasks/{$b['id']}/links", ['relation' => 'relates', 'target_key' => $a['task_key']])[0]);
        self::assertSame(422, $this->call('POST', "/tasks/{$a['id']}/links", ['relation' => 'duplicates', 'target_key' => $a['task_key']])[0]);
        self::assertSame(422, $this->call('POST', "/tasks/{$a['id']}/links", ['relation' => 'relates', 'target_key' => 'ZZ-1'])[0]);
    }

    public function testALinkToAProjectYouCannotSeeIsHiddenFromYou(): void
    {
        $secretProject = $this->createProject($this->ownerId, 'SEC', 'Secret');
        $secretBoard   = $this->createBoard($secretProject, 'Secret board');
        $secret        = $this->createTask('Secret work', [], $secretBoard);
        $visible       = $this->createTask('Visible');

        // The owner sees both projects and links them.
        self::assertSame(201, $this->call('POST', "/tasks/{$visible['id']}/links", ['relation' => 'relates', 'target_key' => $secret['task_key']])[0]);
        self::assertCount(1, $this->call('GET', "/tasks/{$visible['id']}/links")[1]['data']['links']);

        // The member is only on the first project: the link isn't shown to them,
        self::assertSame([], $this->call('GET', "/tasks/{$visible['id']}/links", null, $this->member)[1]['data']['links']);
        // and they can't link to it themselves either.
        self::assertSame(422, $this->call('POST', "/tasks/{$visible['id']}/links", ['relation' => 'blocks', 'target_key' => $secret['task_key']], $this->member)[0]);
    }

    public function testRemovingALinkAndWhoMayChangeLinks(): void
    {
        $a = $this->createTask('Alpha');
        $b = $this->createTask('Beta');

        self::assertSame(403, $this->call('POST', "/tasks/{$a['id']}/links", ['relation' => 'relates', 'target_key' => $b['task_key']], $this->outsider)[0]);

        [, $body] = $this->call('POST', "/tasks/{$a['id']}/links", ['relation' => 'relates', 'target_key' => $b['task_key']]);
        $linkId   = $body['data']['links'][0]['id'];

        self::assertSame(403, $this->call('DELETE', "/task-links/{$linkId}", null, $this->outsider)[0]);
        self::assertSame(200, $this->call('DELETE', "/task-links/{$linkId}", null, $this->member)[0]);
        self::assertSame([], $this->call('GET', "/tasks/{$b['id']}/links")[1]['data']['links']);
    }

    // ----------------------------------------------------------- watchers

    public function testAWatcherHearsAboutMovesAndCanStop(): void
    {
        $task = $this->createTask('Watched');

        [, $body] = $this->call('POST', "/tasks/{$task['id']}/watch", null, $this->member);
        self::assertTrue($body['data']['is_watching']);
        self::assertSame([$this->memberId], array_column($body['data']['watchers'], 'id'));

        $this->call('PATCH', "/tasks/{$task['id']}/move", ['board_status_id' => $this->statusId(false), 'position' => 0]);
        self::assertSame(1, $this->notificationsFor($this->memberId, 'task.status_changed'));

        [, $body] = $this->call('DELETE', "/tasks/{$task['id']}/watch", null, $this->member);
        self::assertFalse($body['data']['is_watching']);

        $this->call('PATCH', "/tasks/{$task['id']}/move", ['board_status_id' => $this->statusId(true), 'position' => 0]);
        self::assertSame(1, $this->notificationsFor($this->memberId, 'task.status_changed'));
        self::assertSame(0, $this->notificationsFor($this->memberId, 'task.completed'));

        self::assertSame(403, $this->call('POST', "/tasks/{$task['id']}/watch", null, $this->outsider)[0]);
    }

    public function testCommentingStartsWatchingAndWatchersHearAboutComments(): void
    {
        $task = $this->createTask('Discussed');

        $this->call('POST', "/tasks/{$task['id']}/comments", ['body' => 'I will look at this.'], $this->member);
        self::assertTrue($this->call('GET', "/tasks/{$task['id']}/watchers", null, $this->member)[1]['data']['is_watching']);

        // The owner (reporter) replies: the member hears about it as a watcher.
        $this->call('POST', "/tasks/{$task['id']}/comments", ['body' => 'Thanks!']);
        self::assertSame(1, $this->notificationsFor($this->memberId, 'comment.added'));
    }

    public function testAWatcherWhoLeftTheProjectHearsNothing(): void
    {
        $task = $this->createTask('Watched');
        $this->call('POST', "/tasks/{$task['id']}/watch", null, $this->member);

        $this->pdo()->prepare('DELETE FROM project_members WHERE user_id = :u')->execute(['u' => $this->memberId]);

        $this->call('PATCH', "/tasks/{$task['id']}/move", ['board_status_id' => $this->statusId(false), 'position' => 0]);
        self::assertSame(0, $this->notificationsFor($this->memberId, 'task.status_changed'));
    }

    // --------------------------------------------------------------- bulk

    public function testBulkEditReportsEachIssueAndOnlyTouchesThisProject(): void
    {
        $a = $this->createTask('Alpha');
        $b = $this->createTask('Beta');

        $otherProject = $this->createProject($this->ownerId, 'OTH', 'Other');
        $foreign      = $this->createTask('Foreign', [], $this->createBoard($otherProject, 'Other board'));

        [$status, $body] = $this->call('POST', "/projects/{$this->project}/tasks/bulk", [
            'action'   => 'update',
            'task_ids' => [$a['id'], $b['id'], $foreign['id']],
            'changes'  => ['assignee_id' => $this->memberId, 'due_date' => '2030-01-31', 'title' => 'ignored'],
        ]);

        self::assertSame(200, $status, json_encode($body));
        self::assertSame([$a['id'], $b['id']], $body['data']['succeeded']);
        self::assertSame($foreign['id'], $body['data']['failed'][0]['id']);

        [, $shown] = $this->call('GET', "/tasks/{$a['id']}");
        self::assertSame($this->memberId, $shown['data']['task']['assignee']['id']);
        self::assertSame('2030-01-31', $shown['data']['task']['due_date']);
        self::assertSame('Alpha', $shown['data']['task']['title']);

        [, $foreignAfter] = $this->call('GET', "/tasks/{$foreign['id']}");
        self::assertNull($foreignAfter['data']['task']['assignee']);
    }

    public function testBulkValuesAreChecked(): void
    {
        $a = $this->createTask('Alpha');

        self::assertSame(422, $this->call('POST', "/projects/{$this->project}/tasks/bulk", ['action' => 'update', 'task_ids' => [$a['id']], 'changes' => ['due_date' => '31/01/2030']])[0]);
        self::assertSame(422, $this->call('POST', "/projects/{$this->project}/tasks/bulk", ['action' => 'update', 'task_ids' => [$a['id']], 'changes' => []])[0]);
        self::assertSame(422, $this->call('POST', "/projects/{$this->project}/tasks/bulk", ['action' => 'explode', 'task_ids' => [$a['id']]])[0]);
    }

    public function testBulkMoveFollowsTheWorkflowAndRecordsTheResolution(): void
    {
        $a    = $this->createTask('Alpha');
        $b    = $this->createTask('Beta');
        $done = $this->statusId(true);

        [, $body] = $this->call('POST', "/projects/{$this->project}/tasks/bulk", [
            'action'   => 'move',
            'task_ids' => [$a['id'], $b['id']],
            'changes'  => ['board_status_id' => $done, 'resolution' => 'wont_do'],
        ], $this->member);

        self::assertSame([$a['id'], $b['id']], $body['data']['succeeded'], json_encode($body));
        self::assertSame('wont_do', $this->call('GET', "/tasks/{$b['id']}")[1]['data']['task']['resolution']);
    }

    public function testBulkDeleteNeedsThePermissionPerIssueAndTakesSubtasksAlong(): void
    {
        $parent = $this->createTask('Parent');
        $child  = $this->createTask('Child', ['parent_task_id' => $parent['id']]);

        // An employee may not delete issues: every one is reported, none deleted.
        [, $body] = $this->call('POST', "/projects/{$this->project}/tasks/bulk", ['action' => 'delete', 'task_ids' => [$parent['id']]], $this->member);
        self::assertSame([], $body['data']['succeeded']);
        self::assertCount(1, $body['data']['failed']);

        [, $body] = $this->call('POST', "/projects/{$this->project}/tasks/bulk", ['action' => 'delete', 'task_ids' => [$parent['id'], $child['id']]]);
        self::assertSame([$parent['id'], $child['id']], $body['data']['succeeded'], json_encode($body));
        self::assertSame(404, $this->call('GET', "/tasks/{$child['id']}")[0]);
    }
}
