<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\SettingsService;
use App\Validators\UpdateApplicationSettingsRequestValidator;
use App\Validators\UpdateSmtpSettingsRequestValidator;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * SMTP and general application settings. Every route here is admin-only
 * (enforced in SettingsService, not the router, matching Priority/Role/
 * StatusTemplate) since this is shared config, not a per-user preference.
 */
final class SettingsController extends AbstractController
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly UpdateSmtpSettingsRequestValidator $smtpValidator,
        private readonly UpdateApplicationSettingsRequestValidator $appValidator,
    ) {
    }

    /** GET /api/v1/settings/smtp */
    public function showSmtp(Request $request, Response $response): Response
    {
        return $this->ok($response, $this->settings->getSmtp(AuthMiddleware::user($request)), 'SMTP settings retrieved.');
    }

    /** PUT /api/v1/settings/smtp */
    public function updateSmtp(Request $request, Response $response): Response
    {
        $data = $this->smtpValidator->validate($this->body($request));
        $smtp = $this->settings->updateSmtp(AuthMiddleware::user($request), $data);

        return $this->ok($response, $smtp, 'SMTP settings saved.');
    }

    /** POST /api/v1/settings/smtp/test */
    public function testSmtp(Request $request, Response $response): Response
    {
        try {
            $this->settings->sendTestEmail(AuthMiddleware::user($request));
        } catch (PHPMailerException $e) {
            return $this->failure($response, 'Could not send the test email: ' . $e->getMessage(), [], 422);
        }

        return $this->ok($response, [], 'Test email sent - check your inbox (or storage/logs/mail if the driver is "log").');
    }

    /** GET /api/v1/settings/application */
    public function showApplication(Request $request, Response $response): Response
    {
        return $this->ok($response, $this->settings->getApplication(AuthMiddleware::user($request)), 'Application settings retrieved.');
    }

    /** PUT /api/v1/settings/application */
    public function updateApplication(Request $request, Response $response): Response
    {
        $data = $this->appValidator->validate($this->body($request));
        $app  = $this->settings->updateApplication(AuthMiddleware::user($request), $data);

        return $this->ok($response, $app, 'Application settings saved.');
    }
}
