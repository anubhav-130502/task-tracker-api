<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Helpers\ApiResponse;
use Psr\Log\LoggerInterface;

/**
 * Catches fatal errors (memory exhaustion, parse errors, E_ERROR) that bypass
 * the PSR-15 pipeline entirely, so even a hard crash answers with valid JSON
 * instead of an HTML notice or an empty body.
 */
final class ShutdownHandler
{
    private const FATAL_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_CORE_WARNING, E_COMPILE_ERROR, E_COMPILE_WARNING];

    public function __construct(
        private readonly bool $displayErrorDetails,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(): void
    {
        $error = error_get_last();

        if ($error === null || !in_array($error['type'], self::FATAL_TYPES, true)) {
            return;
        }

        $detail = sprintf('%s in %s:%d', $error['message'], $error['file'], $error['line']);
        $this->logger?->critical('Fatal error: ' . $detail);

        if (headers_sent()) {
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');

        echo ApiResponse::payload(
            false,
            'An internal server error occurred. Please try again later.',
            $this->displayErrorDetails ? ['debug' => ['fatal' => $detail]] : [],
        );
    }
}
