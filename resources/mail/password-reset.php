<?php
/**
 * @var string $recipient_name
 * @var string $reset_url
 */
?>
<p style="margin:0 0 16px;color:#14142b;font-size:15px;">Hi <?= e($recipient_name) ?>,</p>

<p style="margin:0 0 24px;color:#14142b;font-size:15px;line-height:1.6;">
  We received a request to reset your password. Click the button below to choose a new one.
  This link expires soon, and only works once.
</p>

<a href="<?= e($reset_url) ?>" style="display:inline-block;background:#1a70b8;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:999px;font-weight:600;font-size:14px;">
  Reset your password &rarr;
</a>

<p style="margin:24px 0 0;color:#8b90ab;font-size:13px;line-height:1.6;">
  If the button doesn't work, copy and paste this link into your browser:<br>
  <?= e($reset_url) ?>
</p>
