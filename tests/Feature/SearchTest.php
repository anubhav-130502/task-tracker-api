<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\DatabaseTestCase;

/**
 * Global search: task and comment text matching (including the short words
 * and stopwords FULLTEXT never indexes) and project visibility.
 */
final class SearchTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $headers;

    private int $board;

    protected function setUp(): void
    {
        parent::setUp();

        $ownerId       = $this->createUser('owner@example.test', 'manager');
        $this->headers = $this->bearer($this->login('owner@example.test')['access_token']);
        $this->board   = $this->createBoard($this->createProject($ownerId));
    }

    private function task(string $title, ?string $description = null): int
    {
        $response = $this->request(
            'POST',
            "/api/v1/boards/{$this->board}/tasks",
            ['title' => $title] + ($description === null ? [] : ['description' => $description]),
            $this->headers,
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['task']['id'];
    }

    /**
     * @param array<string, string>|null $headers
     *
     * @return list<string> titles of the matching tasks
     */
    private function taskTitles(string $q, ?array $headers = null): array
    {
        $response = $this->request('GET', '/api/v1/search?category=tasks&q=' . rawurlencode($q), null, $headers ?? $this->headers);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $titles = array_column($this->decode($response)['data']['items'], 'title');
        sort($titles);

        return $titles;
    }

    public function testFindsWholeWordsAndPrefixes(): void
    {
        $this->task('Completed onboarding flow');
        $this->task('Billing export');

        self::assertSame(['Completed onboarding flow'], $this->taskTitles('onboarding'));
        self::assertSame(['Completed onboarding flow'], $this->taskTitles('complet'));
    }

    public function testEveryWordIsRequired(): void
    {
        $this->task('Login page crashes');
        $this->task('Login page copy');

        self::assertSame(['Login page crashes'], $this->taskTitles('login crashes'));
    }

    public function testFindsWordsTooShortForTheFulltextIndex(): void
    {
        // "QA" and "UI" are under FULLTEXT's 3-character minimum: they used
        // to be required MATCH terms that could never match, so no results.
        $this->task('QA checklist for release');
        $this->task('Release notes');
        $this->task('Polish the settings screen', 'Small UI fixes');

        self::assertSame(['QA checklist for release'], $this->taskTitles('QA'));
        self::assertSame(['QA checklist for release'], $this->taskTitles('QA release'));
        self::assertSame(['Polish the settings screen'], $this->taskTitles('UI'));
    }

    public function testFindsStopwords(): void
    {
        $this->task('Things to do today');
        $this->task('Things done yesterday');

        self::assertSame(['Things to do today'], $this->taskTitles('to do'));
    }

    public function testFindsATaskByItsKey(): void
    {
        $this->task('First');
        $this->task('Second');

        self::assertSame(['Second'], $this->taskTitles('TT-2'));
    }

    public function testOperatorOnlyQueryReturnsNothingInsteadOfFailing(): void
    {
        $this->task('Anything');

        self::assertSame([], $this->taskTitles('--'));
    }

    public function testCommentsAreSearchableIncludingShortWords(): void
    {
        $task = $this->task('Checkout');

        $posted = $this->request('POST', "/api/v1/tasks/{$task}/comments", ['body' => 'Ping QA before merging'], $this->headers);
        self::assertSame(201, $posted->getStatusCode(), (string) $posted->getBody());

        $response = $this->request('GET', '/api/v1/search?category=comments&q=QA', null, $this->headers);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $items = $this->decode($response)['data']['items'];
        self::assertCount(1, $items);
        self::assertSame('TT-1', $items[0]['task_key']);
    }

    public function testDoesNotReturnTasksFromProjectsTheCallerIsNotIn(): void
    {
        $this->task('Secret roadmap');

        $this->createUser('outsider@example.test');
        $outsider = $this->bearer($this->login('outsider@example.test')['access_token']);

        self::assertSame([], $this->taskTitles('roadmap', $outsider));
    }
}
