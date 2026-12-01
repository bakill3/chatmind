<h1><?= e(t('auth.register_title')) ?></h1>
<p class="muted"><?= e(t('auth.register_lead')) ?></p>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?= icon('alert') ?> <?= e($error) ?></div><?php endif; ?>
<form method="post" action="/register" class="form-stack">
  <?= csrf_field() ?>
  <label class="field">
    <span><?= e(t('auth.name')) ?></span>
    <input type="text" name="name" value="<?= e($old['name'] ?? '') ?>" maxlength="120" required autofocus autocomplete="name">
    <small><?= e(t('auth.name_hint')) ?></small>
  </label>
  <label class="field">
    <span><?= e(t('auth.email')) ?></span>
    <input type="email" name="email" value="<?= e($old['email'] ?? '') ?>" required autocomplete="email">
  </label>
  <label class="field">
    <span><?= e(t('auth.password')) ?></span>
    <input type="password" name="password" minlength="8" required autocomplete="new-password">
    <small><?= e(t('auth.password_hint')) ?></small>
  </label>
  <button class="btn btn-primary btn-block btn-lg" type="submit"><?= e(t('auth.create_account')) ?> <?= icon('arrow-right') ?></button>
</form>
<p class="auth-switch"><?= e(t('auth.have_account')) ?> <a href="/login"><?= e(t('auth.sign_in')) ?></a></p>
