<?php
/**
 * @var string $recipient_name
 * @var string $actor_name
 * @var string $task_key
 * @var string $task_title
 * @var string $task_url
 */
?>
<p style="margin:0 0 16px;color:#14142b;font-size:15px;">Hi <?= e($recipient_name) ?>,</p>

<p style="margin:0 0 20px;color:#14142b;font-size:15px;line-height:1.6;">
  <strong><?= e($actor_name) ?></strong> marked this task as complete. 🎉
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border:1px solid #a7f3d0;border-radius:12px;background:#ecfdf5;">
  <tr>
    <td style="padding:16px;">
      <div style="color:#0f9d63;font-family:ui-monospace,Consolas,monospace;font-size:12px;font-weight:700;letter-spacing:0.02em;">
        <?= e($task_key) ?> &middot; DONE
      </div>
      <div style="margin-top:4px;color:#14142b;font-size:15px;font-weight:600;">
        <?= e($task_title) ?>
      </div>
    </td>
  </tr>
</table>

<a href="<?= e($task_url) ?>" style="display:inline-block;background:#1a70b8;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:999px;font-weight:600;font-size:14px;">
  Open board &rarr;
</a>
