<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Task comments: posting, listing, editing and deleting, and who may do each.
 */
final class CommentTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    /** @var array<string, string> */
    private array $member;

    private int $project;

    private int $task;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerId  = $this->createUser('owner@example.test', 'manager');
        $memberId = $this->createUser('dev@example.test');

        $this->project = $this->createProject($ownerId);
        $board         = $this->createBoard($this->project);
        $this->addProjectMember($this->project, $memberId);

        $this->owner  = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->member = $this->bearer($this->login('dev@example.test')['access_token']);

        $created = $this->request('POST', "/api/v1/boards/{$board}/tasks", ['title' => 'Discuss me'], $this->owner);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->task = (int) $this->decode($created)['data']['task']['id'];
    }

    /**
     * @param array<string, string> $headers
     */
    private function post(array $headers, string $body): int
    {
        $response = $this->request('POST', "/api/v1/tasks/{$this->task}/comments", ['body' => $body], $headers);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['comment']['id'];
    }

    /**
     * @return list<string>
     */
    private function bodies(): array
    {
        $response = $this->request('GET', "/api/v1/tasks/{$this->task}/comments", null, $this->owner);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return array_column($this->decode($response)['data']['comments'], 'body');
    }

    public function testMembersCanPostAndEveryoneOnTheProjectSeesIt(): void
    {
        $this->post($this->member, 'First thoughts');
        $this->post($this->owner, 'Agreed');

        self::assertSame(['First thoughts', 'Agreed'], $this->bodies());
    }

    public function testAnEmptyCommentIsRejected(): void
    {
        $response = $this->request('POST', "/api/v1/tasks/{$this->task}/comments", ['body' => ''], $this->member);

        self::assertSame(422, $response->getStatusCode());
    }

    public function testTheAuthorCanEditTheirComment(): void
    {
        $id = $this->post($this->member, 'Typo hree');

        $response = $this->request('PUT', "/api/v1/comments/{$id}", ['body' => 'Typo here'], $this->member);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['Typo here'], $this->bodies());
    }

    public function testSomeoneElsesCommentCannotBeEditedOrDeletedByAnEmployee(): void
    {
        $id = $this->post($this->owner, 'Manager note');

        self::assertSame(403, $this->request('PUT', "/api/v1/comments/{$id}", ['body' => 'Hijacked'], $this->member)->getStatusCode());
        self::assertSame(403, $this->request('DELETE', "/api/v1/comments/{$id}", null, $this->member)->getStatusCode());
        self::assertSame(['Manager note'], $this->bodies());
    }

    public function testTheAuthorCanDeleteTheirComment(): void
    {
        $id = $this->post($this->member, 'Never mind');

        $response = $this->request('DELETE', "/api/v1/comments/{$id}", null, $this->member);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->bodies());
    }

    public function testOutsidersCanNeitherReadNorComment(): void
    {
        $this->post($this->member, 'Internal');

        $this->createUser('outsider@example.test');
        $outsider = $this->bearer($this->login('outsider@example.test')['access_token']);

        self::assertContains(
            $this->request('GET', "/api/v1/tasks/{$this->task}/comments", null, $outsider)->getStatusCode(),
            [403, 404],
        );
        self::assertContains(
            $this->request('POST', "/api/v1/tasks/{$this->task}/comments", ['body' => 'Hi'], $outsider)->getStatusCode(),
            [403, 404],
        );
    }

    public function testAnArchivedProjectIsReadOnlyForComments(): void
    {
        $this->pdo()->prepare("UPDATE projects SET status = 'archived' WHERE id = :id")->execute(['id' => $this->project]);

        $response = $this->request('POST', "/api/v1/tasks/{$this->task}/comments", ['body' => 'Too late'], $this->member);

        self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
    }
}
