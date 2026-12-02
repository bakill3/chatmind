<?php /** @var string $name @var ?string $url */ $size ??= 'md'; $url ??= null; ?>
<?php if ($url): ?>
<span class="avatar avatar-<?= e($size) ?> has-photo" aria-hidden="true"><img src="<?= e($url) ?>" alt="" loading="lazy"></span>
<?php else: ?>
<span class="avatar avatar-<?= e($size) ?>" style="--h: <?= name_hue($name) ?>" aria-hidden="true"><?= e(initials($name)) ?></span>
<?php endif; ?>
