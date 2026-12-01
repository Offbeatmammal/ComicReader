<?php use function ComicReader\h; ?>
<section class="gate-card">
  <h1>Comic Reader</h1>
  <?php if ($error): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>
  <form method="post" action="/login?<?= h(http_build_query(['next' => $next])) ?>" class="stack">
    <?= ComicReader\View::csrfField() ?>
    <label>Username
      <input name="username" value="<?= h($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
    </label>
    <label>Password
      <input type="password" name="password" autocomplete="current-password" required>
    </label>
    <label class="check"><input type="checkbox" name="remember"> Stay signed in on this device</label>
    <p class="hint">Leave this off on a shared or public computer.</p>
    <button type="submit">Sign in</button>
  </form>
</section>
