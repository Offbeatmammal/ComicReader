<?php use function ComicReader\h; ?>
<h1>Accounts</h1>

<table>
  <thead><tr><th>Username</th><th>Can see</th><th>Status</th></tr></thead>
  <tbody>
    <?php foreach ($accounts as $a): ?>
      <tr>
        <td><a href="/admin/users/<?= $a['id'] ?>"><?= h($a['username']) ?></a></td>
        <td><?= $a['is_admin'] ? 'Everything (superuser)' : ($a['all_imprints'] ? 'All titles' : h($a['imprints'] ?: 'Nothing yet')) ?><?= !$a['is_admin'] && $a['can_edit'] ? ' · can edit' : '' ?></td>
        <td><?= $a['pass_hash'] === null ? 'No password set' : ($a['must_change'] ? 'Must choose a password' : 'Active') ?></td>
      </tr>
    <?php endforeach ?>
  </tbody>
</table>

<section>
  <h2>Add an account</h2>
  <?php if ($error): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>
  <form method="post" action="/admin/users" class="stack narrow" data-password>
    <?= ComicReader\View::csrfField() ?>
    <label>Username
      <input name="username" value="<?= h($form['username'] ?? '') ?>" autocomplete="off" autocapitalize="none"
             spellcheck="false" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]{1,31}">
    </label>
    <?php $all = isset($form['all_imprints']); $own = array_map('intval', (array) ($form['imprints'] ?? [])); require __DIR__ . '/_access.php' ?>
    <p class="hint">Give them a starting password; they choose their own the first time they sign in.</p>
    <?php $label = 'Starting password'; $button = 'Add account'; require __DIR__ . '/_password.php' ?>
  </form>
</section>
<script src="/password.js?v=<?= filemtime(dirname(__DIR__) . '/public/password.js') ?>" defer></script>
