<?php use function ComicReader\h; ?>
<h1>Your account</h1>
<p>Signed in as <strong><?= h($account['username']) ?></strong>.</p>
<div class="actions">
  <?php if ($account['is_admin']): ?><a href="/admin/users">Accounts</a> <a href="/status">Status</a><?php endif ?>
  <?php if ($passwords): ?><form method="post" action="/logout"><?= ComicReader\View::csrfField() ?><button>Sign out</button></form><?php endif ?>
</div>
<?php if ($account['must_change']): ?>
  <p class="notice" role="status">Choose your own password to carry on.</p>
<?php endif ?>
<?php if ($account['reader_view'] || ComicReader\Accounts::canEdit($account)): ?>
<section>
  <h2>See the site as a reader</h2>
  <?php if ($account['reader_view']): ?>
    <p>You’re seeing what a reader sees: no editing, review queue or admin pages.</p>
    <form method="post" action="/account"><?= ComicReader\View::csrfField() ?>
      <button name="reader_view" value="0" class="primary">Turn editing back on</button></form>
  <?php else: ?>
    <p>Hide editing, the review queue and admin pages until you turn them back on here, on every device.</p>
    <form method="post" action="/account"><?= ComicReader\View::csrfField() ?>
      <button name="reader_view" value="1">See the site as a reader</button></form>
  <?php endif ?>
</section>
<?php endif ?>
<?php if ($error): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>

<?php if ($passwords): ?>
<section>
  <h2>Change password</h2>
  <form method="post" action="/account" class="stack narrow" data-password>
    <?= ComicReader\View::csrfField() ?>
    <label>Current password
      <input type="password" name="current" autocomplete="current-password" required>
    </label>
    <?php $label = 'New password'; $button = 'Change password'; require __DIR__ . '/_password.php' ?>
  </form>
  <p class="hint">Changing it signs you out on every other device.</p>
</section>
<script src="/password.js?v=<?= filemtime(dirname(__DIR__) . '/public/password.js') ?>" defer></script>
<?php endif ?>
