<?php /** @var string $name */ $size ??= 'md'; ?>
<span class="avatar avatar-<?= e($size) ?>" style="--h: <?= name_hue($name) ?>" aria-hidden="true"><?= e(initials($name)) ?></span>
