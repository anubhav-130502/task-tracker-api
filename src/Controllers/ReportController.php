<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Paginator;
use App\Middleware\AuthMiddleware;
use App\Services\ExportService;
use App\Services\ReportService;
use App\Validators\ExportReportRequestValidator;
use App\Validators\ReportRequestValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The Reports page: Project Progress, Employee Workload, and the three
 * task-list reports (Completed/Pending/Overdue), each viewable on-screen
 * (JSON, paginated where it makes sense) or downloaded as CSV/XLSX/PDF.
 */
final class ReportController extends AbstractController
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ExportService $export,
        private readonly ReportRequestValidator $listValidator,
        private readonly ExportReportRequestValidator $exportValidator,
    ) {
    }

    /** GET /api/v1/reports/project-progress */
    public function projectProgress(Request $request, Response $response): Response
    {
        $rows = $this->reports->projectProgress(AuthMiddleware::user($request));

        return $this->ok($response, ['items' => $rows], 'Project progress retrieved.');
    }

    /** GET /api/v1/reports/employee-workload */
    public function employeeWorkload(Request $request, Response $response): Response
    {
        $rows = $this->reports->employeeWorkload(AuthMiddleware::user($request));

        return $this->ok($response, ['items' => $rows], 'Employee workload retrieved.');
    }

    /** GET /api/v1/reports/{type:completed-tasks|pending-tasks|overdue-tasks} */
    public function taskReport(Request $request, Response $response, array $args): Response
    {
        $query   = $this->listValidator->validate($this->query($request));
        $actor   = AuthMiddleware::user($request);
        $page    = Paginator::page($query['page'] ?? 1);
        $perPage = Paginator::perPage($query['per_page'] ?? Paginator::DEFAULT_PER_PAGE);

        $result = $this->reports->taskReport(
            $actor,
            (string) $args['type'],
            isset($query['project_id']) ? (int) $query['project_id'] : null,
            $page,
            $perPage,
            isset($query['sort']) ? (string) $query['sort'] : null,
            (string) ($query['direction'] ?? 'asc'),
        );

        return $this->ok($response, $result, 'Report retrieved.');
    }

    /** GET /api/v1/reports/{type}/export */
    public function export(Request $request, Response $response, array $args): Response
    {
        $query     = $this->exportValidator->validate($this->query($request));
        $actor     = AuthMiddleware::user($request);
        $type      = (string) $args['type'];
        $projectId = isset($query['project_id']) ? (int) $query['project_id'] : null;
        $format    = (string) ($query['format'] ?? 'csv');

        $table    = $this->reports->table($actor, $type, $projectId);
        $filename = 'task-tracker-' . $type . '-' . date('Y-m-d');

        return match ($format) {
            'xlsx'  => $this->export->xlsx($response, $filename, $table['title'], $table['headers'], $table['rows']),
            'pdf'   => $this->export->pdf($response, $filename, $table['title'], $table['headers'], $table['rows']),
            default => $this->export->csv($response, $filename, $table['headers'], $table['rows']),
        };
    }
}
