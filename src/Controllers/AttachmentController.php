<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\RequestContext;
use App\Middleware\AuthMiddleware;
use App\Services\TaskService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;

/**
 * Downloading and deleting a single attachment, addressed directly by its
 * own id (uploading nests under its task - see TaskController::uploadAttachment
 * - matching how creation nests under a parent everywhere else in this API).
 */
final class AttachmentController extends AbstractController
{
    public function __construct(private readonly TaskService $tasks)
    {
    }

    /** GET /api/v1/attachments/{id}/download */
    public function download(Request $request, Response $response, array $args): Response
    {
        $file = $this->tasks->attachmentForDownload(AuthMiddleware::user($request), (int) $args['id']);

        // Streamed straight from disk rather than read into a string first:
        // a 20MB attachment used to cost 20MB+ of PHP memory per download.
        $handle = fopen($file['path'], 'rb');

        if ($handle === false) {
            throw new \RuntimeException("Could not open attachment file: {$file['path']}");
        }

        return $response
            ->withBody(new Stream($handle))
            ->withHeader('Content-Type', $file['mime'])
            ->withHeader('Content-Disposition', self::contentDisposition($file['name']))
            ->withHeader('Content-Length', (string) $file['size'])
            // The mime type served here is fileinfo-detected server-side
            // (see TaskService::detectAttachmentMimeType), not client-
            // supplied, but nosniff still stops a browser from second-
            // guessing it and rendering the body as something else.
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /** DELETE /api/v1/attachments/{id} */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->tasks->removeAttachment(
            AuthMiddleware::user($request),
            (int) $args['id'],
            RequestContext::clientIp($request),
            RequestContext::userAgent($request),
        );

        return $this->ok($response, [], 'Attachment deleted.');
    }

    /**
     * A safe Content-Disposition header for an arbitrary, user-supplied
     * filename. Strips CR/LF and other control characters (HTTP header
     * injection - a filename is otherwise attacker-controlled free text),
     * then supplies both a quoted ASCII fallback and an RFC 5987
     * `filename*` for browsers to prefer, so non-ASCII names survive.
     */
    private static function contentDisposition(string $originalName): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', $originalName) ?? '';
        $clean = trim($clean) !== '' ? trim($clean) : 'download';

        $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $clean) ?? 'download';
        $asciiFallback = str_replace('"', "'", $asciiFallback);

        return sprintf(
            'attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $asciiFallback,
            rawurlencode($clean),
        );
    }
}
