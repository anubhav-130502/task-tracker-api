<?php
/**
 * Shared HTML shell for every notification email (see MailService::render).
 * Table-based and inline-styled throughout - the only layout approach that
 * renders consistently across email clients (Outlook in particular ignores
 * most modern CSS, including flexbox/grid and external stylesheets).
 *
 * @var string $content  Pre-rendered HTML from the event-specific template -
 *                       already its own template's responsibility to escape
 *                       whatever user data it interpolated, so this is
 *                       printed as-is, not through e().
 * @var string $subject
 * @var string $app_name
 * @var string $footer_note Optional. Defaults to the task-activity footer
 *                           below when the sending template doesn't set one
 *                           (e.g. password-reset.php, which isn't about a task).
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($subject ?? $app_name ?? 'Task Tracker') ?></title>
</head>
<body style="margin:0;padding:0;background-color:#f7f8fc;font-family:'Segoe UI',Helvetica,Arial,sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f7f8fc;padding:32px 16px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 1px 3px rgba(20,20,43,0.08);">
          <tr>
            <td style="background:#1a70b8;background:linear-gradient(135deg,#1a70b8,#2e90d9);padding:22px 32px;">
              <span style="color:#ffffff;font-size:17px;font-weight:700;letter-spacing:-0.02em;">
                <?= e($app_name ?? 'Task Tracker') ?>
              </span>
            </td>
          </tr>
          <tr>
            <td style="padding:32px;">
              <?= $content ?>
            </td>
          </tr>
          <tr>
            <td style="padding:18px 32px;border-top:1px solid #e7e9f3;">
              <p style="margin:0;color:#8b90ab;font-size:12px;line-height:1.6;">
                <?php if (isset($footer_note)): ?>
                  <?= e($footer_note) ?>
                <?php else: ?>
                  You're receiving this because of activity on a task you're involved with in
                  <?= e($app_name ?? 'Task Tracker') ?>.
                <?php endif; ?>
              </p>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
