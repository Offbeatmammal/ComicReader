<?php use function ComicReader\h; use function ComicReader\minutes; $li = $status['last_import']; ?>
<h1>Status</h1>
<?php $when = fn(int $t): string => '<time datetime="' . date('c', $t) . '">' . h(date('j M H:i', $t)) . '</time>'; ?>

<section id="scanner" data-refresh="30">
  <h2>Scanner</h2>
  <?php if ($nightly): ?>
    <p>Scheduled job: <?php if ($nightly['finished']): ?>last run finished <?= $when($nightly['finished']) ?><?= $nightly['status'] ? ', with errors (see the job’s log)' : '' ?>.
      <?php else:
        $live = array_filter($scans, fn(array $p) => $p['stage'] !== 'finished');
        uasort($live, fn(array $a, array $b) => $b['updated'] <=> $a['updated']);
        $last = max([(int) $nightly['updated'], ...array_map(fn(array $p) => (int) $p['updated'], $scans)]); ?>
        <strong><?= h($nightly['step']) ?></strong>, started <?= $when($nightly['started']) ?>.</p>
        <p><?php if ($live): $name = array_key_first($live); $p = $live[$name]; ?>
          Now: <?= h($name) ?>, <?= h($p['stage']) ?><?= $p['total'] ? ' ' . min($p['done'] + 1, $p['total']) . ' of ' . $p['total'] : '' ?>.
        <?php endif ?>
        Last activity <?= $when($last) ?> (<?= ($m = intdiv(time() - $last, 60)) ? minutes($m) . ' ago' : 'just now' ?>).
      <?php endif ?></p>
  <?php else: ?>
    <p>The scheduled job has not run yet.</p>
  <?php endif ?>
  <?php if ($running): ?>
    <p><button type="button" disabled>Scan now</button></p>
  <?php elseif ($scan_requested): ?>
    <p>Scan requested <?= $when($scan_requested) ?>: starting.</p>
  <?php else: ?>
    <form method="post" action="/status/scan">
      <?= ComicReader\View::csrfField() ?>
      <button type="submit" data-arm="Scan the library now for new and changed issues, then import. It runs in the background">Scan now</button>
    </form>
  <?php endif ?>
  <?php foreach ($scans as $name => $p):
      // an update comes as each issue finishes; a long issue at the scheduled job's half-CPU cap can take 20+ minutes
      $stale = $p['stage'] !== 'finished' && time() - $p['updated'] > 2700; ?>
    <h3><?= h($name) ?></h3>
    <?php if ($p['stage'] === 'finished'): ?>
      <p>Last scan finished <?= $when($p['updated']) ?><?php if (isset($codes[$name])): $q = $queued[$codes[$name]] ?? 0; $flagged = $q . ($q === 1 ? ' issue' : ' issues') . ' flagged for review'; ?>, <?= $canEdit && isset($codes[$name])
        ? '<a href="/review?' . h(http_build_query(['i' => $codes[$name]])) . '">' . $flagged . '</a>' : $flagged ?><?php endif ?>.</p>
    <?php else: ?>
      <p><?= h(ucfirst($p['stage'])) ?><?= $p['total'] ? ": {$p['done']} of {$p['total']}" : '…' ?>
        <?php if ($p['total']): ?><progress max="<?= $p['total'] ?>" value="<?= $p['done'] ?>"></progress><?php endif ?>
        <?= $p['minutes_left'] ? 'about ' . minutes((int) $p['minutes_left']) . ' left.' : '' ?>
        <?= !empty($p['errors']) ? $p['errors'] . ' unreadable.' : '' ?></p>
      <p>Started <?= $when($p['started']) ?>, last update <?= $when($p['updated']) ?>.
        <?php if ($stale): ?><strong>No issue finished for <?= intdiv(time() - $p['updated'], 60) ?> minutes: the scan may have stopped.</strong><?php endif ?></p>
    <?php endif ?>
  <?php endforeach ?>
</section>

<section>
  <h2>Counts</h2>
  <table>
    <tbody>
      <?php $names = ['imprint' => 'titles', 'issue' => 'issues', 'page' => 'pages', 'series' => 'series', 'arc' => 'stories', 'episode' => 'episodes'];
        foreach ($status['counts'] as $table => $n): ?><tr><th scope="row"><?= h($names[$table] ?? $table) ?></th><td><?= number_format($n) ?></td></tr><?php endforeach ?>
      <tr><th scope="row">unassigned story pages</th><td><?= $status['unassigned'] ?></td></tr>
    </tbody>
  </table>
</section>

<section>
  <h2>Issues by status</h2>
  <ul><?php foreach ($status['by_status'] as $s): ?><li><?= h($s['status']) ?>: <?= $s['n'] ?></li><?php endforeach ?></ul>
</section>

<section>
  <h2>Last import</h2>
  <?php if ($li): ?>
    <p><?= $when(strtotime($li['at'])) ?>: <?= $li['imported'] ?> imported, <?= $li['skipped'] ?> unchanged, <?= count($li['errors']) ?> errors.</p>
    <?php if ($li['errors']): ?><ul><?php foreach ($li['errors'] as $e): ?><li><?= h($e) ?></li><?php endforeach ?></ul><?php endif ?>
  <?php else: ?>
    <p>No import has run yet.</p>
  <?php endif ?>
</section>

<section>
  <h2>Library files with no index entry</h2>
  <?php foreach ($unindexed as $name => $files): ?>
    <?php if ($files === null): ?><p><?= h($name) ?>: library folder not reachable from this server.</p>
    <?php elseif (!$files): ?><p><?= h($name) ?>: none.</p>
    <?php else: ?>
      <details>
        <summary><?= h($name) ?>: <?= count($files) ?> <?= count($files) === 1 ? 'file' : 'files' ?></summary>
        <ul><?php foreach (array_slice($files, 0, 200) as $f): ?><li><?= h($f) ?></li><?php endforeach ?></ul>
        <?php if (count($files) > 200): ?><p>First 200 shown.</p><?php endif ?>
      </details>
    <?php endif ?>
  <?php endforeach ?>
</section>

<section>
  <h2>Cache</h2>
  <p><?= number_format($cache_bytes / 1024 ** 2, 1) ?> MB used of <?= number_format($cache_cap / 1024 ** 3, 1) ?> GB.</p>
</section>
<script src="/status.js?v=<?= filemtime(dirname(__DIR__) . '/public/status.js') ?>" defer></script>
