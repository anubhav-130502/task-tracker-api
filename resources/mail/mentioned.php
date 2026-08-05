<?php
/**
 * @var string $recipient_name
 * @var string $actor_name
 * @var string $comment_excerpt
 * @var string $task_key
 * @var string $task_title
 * @var string $task_url
 */
?>
<p style="margin:0 0 16px;color:#14142b;font-size:15px;">Hi <?= e($recipient_name) ?>,</p>

<p style="margin:0 0 16px;color:#14142b;font-size:15px;line-height:1.6;">
  <strong><?= e($actor_name) ?></strong> mentioned you in a comment on
  <strong><?= e($task_key) ?></strong> &mdash; <?= e($task_title) ?>:
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border-left:3px solid #8b5cf6;background:#f7f8fc;border-radius:0 8px 8px 0;">
  <tr>
    <td style="padding:12px 16px;color:#5b5f7b;font-size:14px;line-height:1.6;">
      <?= nl2br(e($comment_excerpt)) ?>
    </td>
  </tr>
</table>

<a href="<?= e($task_url) ?>" style="display:inline-block;background:#1a70b8;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:999px;font-weight:600;font-size:14px;">
  View comment &rarr;
</a>
