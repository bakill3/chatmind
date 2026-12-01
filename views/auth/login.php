<h1><?= e(t('auth.login_title')) ?></h1>
<p class="muted"><?= e(t('auth.login_lead')) ?></p>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?= icon('alert') ?> <?= e($error) ?></div><?php endif; ?>
<form method="post" action="/login" class="form-stack">
  <?= csrf_field() ?>
  <label class="field">
    <span><?= e(t('auth.email')) ?></span>
    <input type="email" name="email" value="<?= e($email) ?>" required autofocus autocomplete="email">
  </label>
  <label class="field">
    <span><?= e(t('auth.password')) ?></span>
    <input type="password" name="password" required autocomplete="current-password">
  </label>
  <button class="btn btn-primary btn-block btn-lg" type="submit"><?= e(t('auth.sign_in')) ?> <?= icon('arrow-right') ?></button>
</form>
<p class="auth-switch"><?= e(t('auth.no_account')) ?> <a href="/register"><?= e(t('auth.create_account')) ?></a></p>
