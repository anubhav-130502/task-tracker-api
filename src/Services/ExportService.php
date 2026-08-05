<?php

declare(strict_types=1);

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options as DompdfOptions;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Turns a report's (headers, rows) shape into a downloadable file. One
 * generic implementation for all five reports rather than five bespoke
 * exporters — every report already reduces to the same "table with a
 * title" shape (see ReportService::table()), so the export format a caller
 * picks (CSV/XLSX/PDF) is orthogonal to which report it is.
 */
final class ExportService
{
    /**
     * @param list<string>               $headers
     * @param list<list<string|int|null>> $rows
     */
    public function csv(Response $response, string $filename, array $headers, array $rows): Response
    {
        $stream = fopen('php://temp', 'w+');

        if ($stream === false) {
            throw new \RuntimeException('Could not open a temporary stream for CSV export.');
        }

        // A UTF-8 BOM so Excel (which guesses ANSI otherwise) renders accented
        // names and non-ASCII task titles correctly instead of as garbage.
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);

        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        $response->getBody()->write((string) $contents);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', self::contentDisposition($filename . '.csv'));
    }

    /**
     * @param list<string>               $headers
     * @param list<list<string|int|null>> $rows
     */
    public function xlsx(Response $response, string $filename, string $title, array $headers, array $rows): Response
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr($title, 0, 31) ?: 'Report');

        foreach ($headers as $col => $header) {
            $sheet->setCellValue([$col + 1, 1], $header);
        }

        $lastColumnLetter = Coordinate::stringFromColumnIndex(max(1, count($headers)));
        $sheet->getStyle("A1:{$lastColumnLetter}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastColumnLetter}1")->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('DCEAF7');

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $col => $value) {
                $sheet->setCellValue([$col + 1, $rowIndex + 2], $value);
            }
        }

        foreach (range(1, max(1, count($headers))) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        // The app's own storage dir, not the shared system temp dir: on a
        // multi-tenant host sys_get_temp_dir() may be world-readable, briefly
        // exposing another report's data between save() and unlink().
        $tempDir = base_path('storage/cache');

        if (!is_dir($tempDir) && !mkdir($tempDir, 0775, true) && !is_dir($tempDir)) {
            throw new \RuntimeException('Could not create the export cache directory.');
        }

        $tempPath = tempnam($tempDir, 'report');

        if ($tempPath === false) {
            throw new \RuntimeException('Could not create a temporary file for XLSX export.');
        }

        (new Xlsx($spreadsheet))->save($tempPath);
        $contents = (string) file_get_contents($tempPath);
        unlink($tempPath);

        $response->getBody()->write($contents);

        return $response
            ->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->withHeader('Content-Disposition', self::contentDisposition($filename . '.xlsx'));
    }

    /**
     * @param list<string>               $headers
     * @param list<list<string|int|null>> $rows
     */
    public function pdf(Response $response, string $filename, string $title, array $headers, array $rows): Response
    {
        $options = new DompdfOptions();
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->renderHtml($title, $headers, $rows));
        $dompdf->setPaper('a4', count($headers) > 5 ? 'landscape' : 'portrait');
        $dompdf->render();

        $response->getBody()->write($dompdf->output());

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', self::contentDisposition($filename . '.pdf'));
    }

    /**
     * @param list<string>               $headers
     * @param list<list<string|int|null>> $rows
     */
    private function renderHtml(string $title, array $headers, array $rows): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');

        $headHtml = implode('', array_map(static fn (string $h) => '<th>' . $escape($h) . '</th>', $headers));

        $bodyHtml = implode('', array_map(
            static fn (array $row): string => '<tr>' . implode('', array_map(
                static fn ($cell) => '<td>' . $escape($cell) . '</td>',
                $row,
            )) . '</tr>',
            $rows,
        ));

        $generatedAt = $escape(date('M j, Y g:i A'));
        $safeTitle   = $escape($title);
        $count       = count($rows);

        return <<<HTML
            <!DOCTYPE html>
            <html>
            <head>
              <meta charset="utf-8">
              <style>
                body { font-family: sans-serif; color: #14142b; font-size: 11px; }
                h1 { font-size: 16px; margin: 0 0 2px; }
                .meta { color: #6b7280; font-size: 10px; margin-bottom: 14px; }
                table { width: 100%; border-collapse: collapse; }
                th { background: #1a70b8; color: #fff; text-align: left; padding: 6px 8px; font-size: 10px; }
                td { padding: 5px 8px; border-bottom: 1px solid #e5e7eb; font-size: 10px; }
                tr:nth-child(even) td { background: #f9fafb; }
              </style>
            </head>
            <body>
              <h1>{$safeTitle}</h1>
              <p class="meta">Generated {$generatedAt} - {$count} row(s)</p>
              <table>
                <thead><tr>{$headHtml}</tr></thead>
                <tbody>{$bodyHtml}</tbody>
              </table>
            </body>
            </html>
            HTML;
    }

    /**
     * Same safe Content-Disposition construction as
     * AttachmentController::contentDisposition — the filename here is
     * server-generated (a report name, not user input), but there is no
     * reason to duplicate a weaker version of an already-hardened helper.
     */
    private static function contentDisposition(string $filename): string
    {
        $clean         = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $filename) ?? '') ?: 'report';
        $asciiFallback = str_replace('"', "'", preg_replace('/[^\x20-\x7E]/', '_', $clean) ?? 'report');

        return sprintf(
            'attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $asciiFallback,
            rawurlencode($clean),
        );
    }
}
