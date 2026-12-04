<?php use function ComicReader\{h, issueList, issueName, numbers, thumb}; $label = $arc['number_label']; ?>
<h1><?= h(ComicReader\Library::title($arc['title'])) ?></h1>
<p>
  <?= h($arc['series_name']) ?>
  <?php if ($arc['number_from'] !== null): ?>· <?= h(numbers($label, $arc['number_from'], $arc['number_to'])) ?><?php endif ?>
  · <?= $arc['held_count'] ?><?= $arc['expected_count'] ? '/' . $arc['expected_count'] : '' ?> episodes
</p>
<?php if ($canEdit && $arc['unassigned']): ?>
  <p class="missing">In the library but not assigned: <?= h($label) ?> <?= h(issueList($label, $arc['unassigned'])) ?></p>
<?php endif ?>
<?php if ($arc['not_in_library']): ?>
  <p class="missing">Not in the library: <?= h($label) ?> <?= h(issueList($label, $arc['not_in_library'])) ?></p>
<?php endif ?>
<?php $finished = $read || ($mark && $mark['page'] >= $mark['total']); ?>
<?php if ($episodes): ?>
  <p class="actions">
    <?php if ($finished && $next): ?><a class="button primary" href="/read/arc/<?= $next['id'] ?>/1">Next story: <?= h($next['title']) ?></a>
    <?php elseif ($mark && $mark['page'] < $mark['total']): ?><a class="button primary" href="/read/arc/<?= $arc['id'] ?>/<?= $mark['page'] ?>">Continue (page <?= $mark['page'] ?> of <?= $mark['total'] ?>)</a><?php endif ?>
    <a class="button<?= $mark ? '' : ' primary' ?>" href="/read/arc/<?= $arc['id'] ?>/1<?= $mark ? '?restart=1' : '' ?>"><?= $finished ? 'Read again' : 'Read from the start' ?></a>
    <?php $markKind = 'arc'; $markId = $arc['id']; $markRead = $read; require __DIR__ . '/_mark_read.php' ?>
  </p>
  <?php if ($read): ?><p class="muted">You’ve read this story.</p><?php endif ?>
<?php endif ?>

<?php if ($canEdit): ?>
  <details class="rename-story">
    <summary>Rename or merge</summary>
    <form method="post" action="/edit/story" class="story-form" data-page="<?= h((string) ($firstPage ?? '')) ?>">
      <?= ComicReader\View::csrfField() ?>
      <input type="hidden" name="arc_id" value="<?= $arc['id'] ?>">
      <label>Series <input name="new_series" value="<?= h($arc['series_name']) ?>" autocomplete="off" required></label>
      <label>Story title <input name="new_title" value="<?= h($arc['title'] === ComicReader\Importer::UNTITLED ? '' : $arc['title']) ?>" autocomplete="off"></label>
      <p class="hint">Give it another story’s name to merge the two: its pages, and anything later listed under this name, go there.</p>
      <button type="submit" data-arm="Rename this story, or merge it into the story with that name (you can undo)">Rename or merge</button>
    </form>
  </details>
  <script src="/edit.js?v=<?= filemtime(dirname(__DIR__) . '/public/edit.js') ?>" defer></script>
<?php endif ?>

<?php foreach ($episodes as $e): ?>
  <section class="episode">
    <?php $first = $e['pages'][0]; ?>
    <h2>
      <a href="/read/arc/<?= $arc['id'] ?>/<?= $first['n'] ?>"><?= h(issueName($label, $e['number'])) ?><?= $e['ep_no'] !== null ? ' · Ep ' . $e['ep_no'] : '' ?></a>
    </h2>
    <p class="episode-links">
      <a href="/read/issue/<?= $e['issue_id'] ?>/?at=<?= $first['id'] ?>">Read the whole <?= h(issueName($label, $e['number'])) ?></a>
      <?php if ($canEdit): ?>
        · <a href="/issue/<?= $e['issue_id'] ?>?check=1">Check pages</a>
        <?php if (!in_array($e['status'], ['auto', 'verified'], true)): ?><span class="badge"><?= h(ComicReader\Review::statusLabel($e['status'])) ?></span><?php endif ?>
      <?php endif ?>
    </p>
    <div class="strip"><?php foreach ($e['pages'] as $p): ?><a href="/read/arc/<?= $arc['id'] ?>/<?= $p['n'] ?>"><?= thumb($p, "Page {$p['n']}") ?></a><?php endforeach ?></div>
  </section>
<?php endforeach ?>

<?php if ($episodes): ?>
  <p class="actions story-end">
    <?php if ($next): ?><a class="button primary" href="/read/arc/<?= $next['id'] ?>/1">Next story: <?= h($next['title']) ?></a><?php endif ?>
    <a href="/series/<?= $arc['series_id'] ?>">Back to <?= h($arc['series_name']) ?></a>
  </p>
<?php endif ?>
