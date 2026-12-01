<?php use function ComicReader\{h, thumb}; ?>
<h1>Library</h1>

<?php if ($reading): ?>
  <section aria-labelledby="continue-h">
    <h2 id="continue-h">Continue reading</h2>
    <ul class="reading">
      <?php foreach ($reading as $r): ?>
        <li>
          <?php $done = $r['page'] >= $r['total']; ?>
          <a href="<?= h($r['next'] ? "/read/arc/{$r['next']['id']}/1" : $r['base'] . ($done ? '1?restart=1' : $r['page'])) ?>">
            <?= $r['thumb'] ? thumb($r['thumb'], '') : '' ?>
            <?= $r['pinned'] ? '<span class="pin" title="Bookmark">★</span> ' : '' ?><strong><?= h($r['title']) ?></strong>
            <?php if ($r['upNext']): ?>
              <span class="where">Up next</span>
            <?php elseif ($done): ?>
              <span class="where">Finished<?= $r['next'] ? ' · next: ' . h($r['next']['title']) : ' · read again' ?></span>
            <?php else: ?>
              <?php $kind = ['series' => 'Whole series · ', 'issue' => 'Whole issue · '][ComicReader\Bookmarks::parse($r['base'])[0] ?? ''] ?? ''; ?>
              <span class="where"><?= $kind ?><?= $r['label'] ? h($r['label']) . ' · ' : '' ?>page <?= $r['page'] ?> of <?= $r['total'] ?></span>
            <?php endif ?>
            <progress value="<?= $r['upNext'] ? 0 : $r['page'] ?>" max="<?= $r['total'] ?>" aria-hidden="true"></progress>
          </a>
          <form method="post" action="/bookmark/remove">
            <?= ComicReader\View::csrfField() ?>
            <input type="hidden" name="base" value="<?= h($r['base']) ?>"><input type="hidden" name="return" value="/">
            <button type="submit" class="link" aria-label="Remove <?= h($r['title']) ?> from this list">Remove from list</button>
          </form>
        </li>
      <?php endforeach ?>
    </ul>
  </section>
<?php endif ?>

<?php if (!$imprints): ?>
  <p>Nothing imported yet. Run <code>php bin/import.php</code> on the server.</p>
<?php endif ?>
<?php if ($reading && $imprints): ?><h2>Titles</h2><?php endif ?>
<ul class="cards titles">
  <?php foreach ($imprints as $m): ?>
    <li>
      <a href="/i/<?= h($m['code']) ?>"><strong><?= h($m['name']) ?></strong></a>
      <span><?= $m['issues'] ? h($m['series']) . ' series · ' . h($m['issues']) . ' issues' : 'Nothing here yet' ?></span>
    </li>
  <?php endforeach ?>
</ul>
