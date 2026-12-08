<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * GET /boards/{id}/tasks?version=... - how an open board finds out cheaply
 * whether anyone else changed it.
 */
final class BoardLiveUpdatesTest extends DatabaseTestCase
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

    /**
     * @param array<string, string> $as
     *
     * @return array<string, mixed>
     */
    private function boardTasks(array $as, ?string $version = null): array
    {
        $query    = $version === null ? '' : '?version=' . rawurlencode($version);
        $response = $this->request('GET', "/api/v1/boards/{$this->board}/tasks{$query}", null, $as);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['data'];
    }

    private function createTask(string $title): int
    {
        $response = $this->request('POST', "/api/v1/boards/{$this->board}/tasks", ['title' => $title], $this->owner);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['task']['id'];
    }

    public function testTheListCarriesAVersionAndAnUnchangedBoardSendsNoCards(): void
    {
        $this->createTask('First');

        $first = $this->boardTasks($this->member);
        self::assertCount(1, $first['tasks']);
        self::assertNotEmpty($first['version']);

        $again = $this->boardTasks($this->member, $first['version']);
        self::assertTrue($again['unchanged']);
        self::assertSame($first['version'], $again['version']);
        self::assertArrayNotHasKey('tasks', $again);
    }

    public function testAnotherUsersChangeProducesANewVersionWithTheCards(): void
    {
        $id      = $this->createTask('First');
        $version = $this->boardTasks($this->member)['version'];

        // The owner edits a card the member has on screen.
        $edit = $this->request('PATCH', "/api/v1/tasks/{$id}", ['title' => 'Renamed'], $this->owner);
        self::assertSame(200, $edit->getStatusCode(), (string) $edit->getBody());

        $changed = $this->boardTasks($this->member, $version);
        self::assertArrayNotHasKey('unchanged', $changed);
        self::assertNotSame($version, $changed['version']);
        self::assertSame('Renamed', $changed['tasks'][0]['title']);
    }

    public function testANewAndADeletedCardBothChangeTheVersion(): void
    {
        $version = $this->boardTasks($this->member)['version'];

        $id    = $this->createTask('New one');
        $added = $this->boardTasks($this->member, $version);
        self::assertCount(1, $added['tasks']);

        self::assertSame(200, $this->request('DELETE', "/api/v1/tasks/{$id}", null, $this->owner)->getStatusCode());

        $removed = $this->boardTasks($this->member, $added['version']);
        self::assertSame([], $removed['tasks']);
    }

    public function testAStaleOrMadeUpVersionJustReturnsTheCards(): void
    {
        $this->createTask('First');

        self::assertCount(1, $this->boardTasks($this->member, 'not-a-version')['tasks']);
    }
}
