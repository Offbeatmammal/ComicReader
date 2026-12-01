<?php use function ComicReader\h; $a = $account; ?>
<h1><?= h($a['username']) ?></h1>
<?php if ($error): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>
<p>
  <?= $a['is_admin'] ? 'Superuser: manages accounts and sees everything.' : '' ?>
  <?= $a['pass_hash'] === null ? 'No password set yet.' : ($a['must_change'] ? 'Will be asked to choose a password at next sign-in.' : '') ?>
</p>

<?php if (!$a['is_admin']): ?>
  <section>
    <h2>Access</h2>
    <form method="post" class="stack narrow">
      <?= ComicReader\View::csrfField() ?>
      <input type="hidden" name="action" value="access">
      <?php $all = (bool) $a['all_imprints']; require __DIR__ . '/_access.php' ?>
      <label class="check"><input type="checkbox" name="can_edit" value="1"<?= $a['can_edit'] ? ' checked' : '' ?>> Can edit the library (hide pages, move pages between stories)</label>
      <p><button type="submit">Save access</button></p>
    </form>
  </section>
<?php endif ?>

<section>
  <h2>Reset password</h2>
  <p class="hint">Signs them out everywhere. They choose their own password at their next sign-in.</p>
  <form method="post" class="stack narrow" data-password>
    <?= ComicReader\View::csrfField() ?>
    <input type="hidden" name="action" value="password">
    <?php $label = 'New password'; $button = 'Set password'; require __DIR__ . '/_password.php' ?>
  </form>
</section>

<?php if (!$a['is_admin']): ?>
  <section>
    <h2>Delete account</h2>
    <details>
      <summary>Delete <?= h($a['username']) ?>…</summary>
      <form method="post" class="stack narrow">
        <?= ComicReader\View::csrfField() ?>
        <input type="hidden" name="action" value="delete">
        <p>This can’t be undone. Their reading stays in your library; only the account goes.</p>
        <p><button type="submit" class="danger">Delete account</button></p>
      </form>
    </details>
  </section>
<?php endif ?>
<script src="/password.js?v=<?= filemtime(dirname(__DIR__) . '/public/password.js') ?>" defer></script>
