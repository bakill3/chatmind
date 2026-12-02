<?php
/** Attachment inside a chat bubble. Mirrors mediaHtml() in app.js. @var array $m */
$mime = (string) ($m['media_mime'] ?? '');
$src = '/media/' . (int) $m['id'];
?>
<?php if ($mime === 'image/webp' && str_contains((string) $m['body'], 'sticker')): ?>
  <img class="msg-sticker" src="<?= e($src) ?>" alt="" loading="lazy">
<?php elseif (str_starts_with($mime, 'image/')): ?>
  <a class="msg-media" href="<?= e($src) ?>" target="_blank" rel="noopener"><img src="<?= e($src) ?>" alt="" loading="lazy"></a>
<?php elseif (str_starts_with($mime, 'video/')): ?>
  <video class="msg-media" src="<?= e($src) ?>" controls preload="metadata" playsinline></video>
<?php elseif (str_starts_with($mime, 'audio/')): ?>
  <audio class="msg-audio" src="<?= e($src) ?>" controls preload="none"></audio>
<?php else: ?>
  <a class="msg-doc" href="<?= e($src) ?>?download=1"><?= icon('download') ?><span><b><?= e($m['media_name'] ?: 'Document') ?></b><small><?= e(human_bytes((int) ($m['media_size'] ?? 0))) ?></small></span></a>
<?php endif; ?>
