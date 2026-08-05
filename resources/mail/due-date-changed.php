<?php
/**
 * @var string $recipient_name
 * @var string $actor_name
 * @var string $previous_due_date
 * @var string $new_due_date
 * @var string $task_key
 * @var string $task_title
 * @var string $task_url
 */
?>
<p style="margin:0 0 16px;color:#14142b;font-size:15px;">Hi <?= e($recipient_name) ?>,</p>

<p style="margin:0 0 20px;color:#14142b;font-size:15px;line-height:1.6;">
  <strong><?= e($actor_name) ?></strong> changed the due date on
  <strong><?= e($task_key) ?></strong> &mdash; <?= e($task_title) ?>.
</p>

<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border:1px solid #e7e9f3;border-radius:12px;background:#f7f8fc;width:100%;">
  <tr>
    <td style="padding:16px;">
      <table role="presentation" cellpadding="0" cellspacing="0">
        <tr>
          <td style="padding:0 16px 0 0;color:#8b90ab;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;">Previous</td>
          <td style="color:#8b90ab;font-size:14px;text-decoration:line-through;"><?= e($previous_due_date) ?></td>
        </tr>
        <tr>
          <td style="padding:6px 16px 0 0;color:#8b90ab;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;">New</td>
          <td style="padding-top:6px;color:#14142b;font-size:14px;font-weight:700;"><?= e($new_due_date) ?></td>
        </tr>
      </table>
    </td>
  </tr>
</table>

<a href="<?= e($task_url) ?>" style="display:inline-block;background:#1a70b8;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:999px;font-weight:600;font-size:14px;">
  Open board &rarr;
</a>
