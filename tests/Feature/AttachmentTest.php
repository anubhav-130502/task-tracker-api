<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Repositories\AttachmentRepository;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Tests\DatabaseTestCase;

/**
 * Attachment upload, download, removal and the clean-up of files whose task
 * was deleted.
 */
final class AttachmentTest extends DatabaseTestCase
{
    /** @var array<string, string> */
    private array $owner;

    private int $project;

    private int $task;

    /** @var list<string> Stored files this test created, removed again in tearDown. */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $ownerId       = $this->createUser('owner@example.test', 'manager');
        $this->project = $this->createProject($ownerId);
        $board         = $this->createBoard($this->project);
        $this->owner   = $this->bearer($this->login('owner@example.test')['access_token']);

        $created = $this->request('POST', "/api/v1/boards/{$board}/tasks", ['title' => 'With files'], $this->owner);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->task = (int) $this->decode($created)['data']['task']['id'];
    }

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    /**
     * Uploads must really be an allowed type (images, PDF, Office): the server
     * sniffs the bytes, so each test file is a tiny PDF with $marker inside.
     */
    private static function pdf(string $marker): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$marker}\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }

    /**
     * @param array<string, string> $headers
     */
    private function upload(array $headers, string $name, string $contents, ?int $taskId = null): ResponseInterface
    {
        $tmp = tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($tmp, $contents);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/api/v1/tasks/' . ($taskId ?? $this->task) . '/attachments')
            ->withUploadedFiles(['file' => new UploadedFile($tmp, $name, 'application/pdf', strlen($contents), UPLOAD_ERR_OK)]);

        foreach ($headers as $header => $value) {
            $request = $request->withHeader($header, $value);
        }

        $response = $this->app()->handle($request);

        if ($response->getStatusCode() === 201) {
            $this->createdFiles[] = $this->storedPath((int) $this->decode($response)['data']['attachment']['id']);
        }

        @unlink($tmp);

        return $response;
    }

    private function storedPath(int $attachmentId): string
    {
        $statement = $this->pdo()->prepare('SELECT storage_path FROM attachments WHERE id = :id');
        $statement->execute(['id' => $attachmentId]);

        return base_path((string) $statement->fetchColumn());
    }

    private function uploaded(string $name = 'notes.pdf', ?string $contents = null, ?int $taskId = null): int
    {
        $response = $this->upload($this->owner, $name, $contents ?? self::pdf($name), $taskId);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['data']['attachment']['id'];
    }

    private function newTask(string $title): int
    {
        $board   = (int) $this->pdo()->query('SELECT board_id FROM tasks WHERE id = ' . $this->task)->fetchColumn();
        $created = $this->request('POST', "/api/v1/boards/{$board}/tasks", ['title' => $title], $this->owner);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());

        return (int) $this->decode($created)['data']['task']['id'];
    }

    public function testUploadThenDownloadReturnsTheSameBytes(): void
    {
        $bytes = self::pdf('round trip');
        $id    = $this->uploaded('spec.pdf', $bytes);

        $download = $this->request('GET', "/api/v1/attachments/{$id}/download", null, $this->owner);

        self::assertSame(200, $download->getStatusCode());
        self::assertSame($bytes, (string) $download->getBody());
        self::assertSame((string) strlen($bytes), $download->getHeaderLine('Content-Length'));
        self::assertStringContainsString('spec.pdf', $download->getHeaderLine('Content-Disposition'));
    }

    public function testAnEmptyFileIsRejected(): void
    {
        self::assertSame(422, $this->upload($this->owner, 'empty.pdf', '')->getStatusCode());
    }

    public function testADisallowedFileTypeIsRejected(): void
    {
        self::assertSame(422, $this->upload($this->owner, 'script.pdf', "<?php echo 'hi';\n")->getStatusCode());
    }

    public function testAMissingFileOnDiskIsANotFoundNotAnEmptyDownload(): void
    {
        $id = $this->uploaded();
        unlink($this->storedPath($id));

        $download = $this->request('GET', "/api/v1/attachments/{$id}/download", null, $this->owner);

        self::assertSame(404, $download->getStatusCode(), (string) $download->getBody());
    }

    public function testOutsidersCannotUploadOrDownload(): void
    {
        $id = $this->uploaded();

        $this->createUser('outsider@example.test');
        $outsider = $this->bearer($this->login('outsider@example.test')['access_token']);

        self::assertContains($this->request('GET', "/api/v1/attachments/{$id}/download", null, $outsider)->getStatusCode(), [403, 404]);
        self::assertContains($this->upload($outsider, 'x.pdf', self::pdf('x'))->getStatusCode(), [403, 404]);
    }

    public function testRemovingAnAttachmentDeletesTheFile(): void
    {
        $id   = $this->uploaded();
        $path = $this->storedPath($id);

        $response = $this->request('DELETE', "/api/v1/attachments/{$id}", null, $this->owner);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFileDoesNotExist($path);
        self::assertSame(404, $this->request('GET', "/api/v1/attachments/{$id}/download", null, $this->owner)->getStatusCode());
    }

    public function testCleanUpFindsOnlyFilesOfTasksDeletedPastTheGracePeriod(): void
    {
        $this->uploaded('kept.pdf'); // on a live task

        $oldTask = $this->newTask('Old');
        $oldId   = $this->uploaded('old.pdf', null, $oldTask);

        $recentTask = $this->newTask('Recent');
        $this->uploaded('recent.pdf', null, $recentTask);

        $this->pdo()->prepare('UPDATE tasks SET deleted_at = NOW() - INTERVAL 40 DAY WHERE id = :id')->execute(['id' => $oldTask]);
        $this->pdo()->prepare('UPDATE tasks SET deleted_at = NOW() - INTERVAL 1 DAY WHERE id = :id')->execute(['id' => $recentTask]);

        $found = $this->app()->getContainer()->get(AttachmentRepository::class)->filesOfTasksDeletedBefore(30);

        self::assertSame([$oldId], array_column($found, 'id'));
    }
}
