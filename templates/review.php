<?php
/** The review queue. @var string $tab flagged | unassigned | missing */
use ComicReader\Review;
use function ComicReader\{h, issueName, thumb};

$label = fn(int $imprintId) => $labels[$imprintId] ?? 'Issue';
$q = fn(array $p) => h('?' . http_build_query(array_filter($p + ['i' => $only], fn($v) => $v !== null && $v !== '' && $v !== 1)));
?>
<h1>Review</h1>
<nav class="switch" aria-label="Review lists">
  <a href="/review"<?= $tab === 'flagged' ? ' aria-current="page"' : '' ?>>Flagged</a>
  <a href="/review/unassigned"<?= $tab === 'unassigned' ? ' aria-current="page"' : '' ?>>Unassigned pages</a>
  <a href="/review/missing"<?= $tab === 'missing' ? ' aria-current="page"' : '' ?>>Missing episodes</a>
</nav>

<?php if ($tab === 'flagged'): ?>
  <details class="about">
    <summary>How this works</summary>
    <p class="hint">Issues the scanner wasn’t sure about. Clear the near-certain groups in bulk after checking a few,
      then work through the rest one by one. Verifying freezes an issue, so later scanner runs leave it alone.</p>
    <p class="hint">“Unclear story boundaries”: the pages are probably right, but nothing on them (a title, credits or a
      “next issue” line) confirmed where the story starts or ends. “Left out”: a page put in no story.</p>
    <p class="hint keys-hint">With a keyboard: <kbd>j</kbd> / <kbd>k</kbd> move between issues, <kbd>Enter</kbd> opens one, <kbd>v</kbd> twice marks it verified (offered only when every flag is minor).</p>
  </details>
  <?php if (count($imprints) > 1 || $only !== ''): ?>
    <nav class="chips" aria-label="Imprint">
      <a href="/review<?= h('?' . http_build_query(array_filter(['f' => $group === 'all' ? null : $group, 'sort' => $sort === 'worst' ? null : $sort]))) ?>"<?= $only === '' ? ' aria-current="page"' : '' ?>>All imprints <span class="count"><?= array_sum(array_column($imprints, 'count')) ?></span></a>
      <?php foreach ($imprints as $m): ?>
        <a href="/review<?= $q(['f' => $group === 'all' ? null : $group, 'sort' => $sort === 'worst' ? null : $sort, 'i' => $m['code']]) ?>"<?= $only === $m['code'] ? ' aria-current="page"' : '' ?>><?= h($m['name']) ?> <span class="count"><?= $m['count'] ?></span></a>
      <?php endforeach ?>
    </nav>
  <?php endif ?>
  <nav class="chips" aria-label="Filter">
    <?php foreach (Review::GROUPS as $g => $glabel): if (!$counts[$g] && $group !== $g) continue; // nothing to filter to ?>
      <a href="/review<?= $q(['f' => $g === 'all' ? null : $g, 'sort' => $sort === 'worst' ? null : $sort]) ?>"<?= $group === $g ? ' aria-current="page"' : '' ?>><?= h($glabel) ?> <span class="count"><?= $counts[$g] ?></span></a>
    <?php endforeach ?>
  </nav>
  <p class="filters">
    <?= implode(' · ', array_map(fn(string $s) => $s === $sort ? '<strong>' . h(Review::SORTS[$s]) . '</strong>'
        : '<a href="/review' . $q(['f' => $group === 'all' ? null : $group, 'sort' => $s === 'worst' ? null : $s]) . '">' . h(Review::SORTS[$s]) . '</a>',
        array_keys(Review::SORTS))) ?>
    <span class="total">— <?= $total ?> to review</span>
  </p>

  <?php if (in_array($group, ['weak', 'minor'], true) && $total > 0): // bulk verify only for the near-certain groups ?>
    <form method="post" action="/review/verify" class="bulk-verify">
      <?= ComicReader\View::csrfField() ?>
      <input type="hidden" name="f" value="<?= h($group) ?>"><input type="hidden" name="sort" value="<?= h($sort) ?>"><input type="hidden" name="i" value="<?= h($only) ?>">
      <input type="hidden" name="all" value="1"><input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/review') ?>">
      <button type="submit" data-arm="Mark all <?= $total ?> issues in “<?= h(Review::GROUPS[$group]) ?>” as verified. Check a few first (you can undo)">Mark all <?= $total ?> as verified</button>
    </form>
  <?php endif ?>

  <ol class="queue">
    <?php foreach ($rows as $r): $name = issueName($label($r['imprint_id']), $r['number']); ?>
      <li>
        <a class="queue-cover" href="/issue/<?= $r['id'] ?>?<?= h(http_build_query(['review' => 1, 'f' => $group, 'sort' => $sort, 'i' => $only ?: null])) ?>">
          <?= isset($covers[$r['id']]) ? thumb($covers[$r['id']], "$name cover") : '' ?>
        </a>
        <div class="queue-body">
          <a href="/issue/<?= $r['id'] ?>?<?= h(http_build_query(['review' => 1, 'f' => $group, 'sort' => $sort, 'i' => $only ?: null])) ?>"><strong><?= h($name) ?></strong></a>
          <div class="bar" aria-hidden="true"><?php foreach ($bars[$r['id']] ?? [] as $seg): ?><span class="<?= $seg['c'] === null ? 'off' : 'ep-' . $seg['c'] ?><?= $seg['hidden'] ? ' hid' : '' ?><?= $seg['spread'] ? ' wide' : '' ?>"></span><?php endforeach ?></div>
          <ul class="flags"><?php foreach (array_unique($r['flags']) as $f): ?><li class="flag-<?= Review::kindOf($f) ?>"><?= h(Review::describe($f, $names)) ?></li><?php endforeach ?><?php if (isset($suggested[$r['id']])): ?><li class="flag-suggested">Story names suggested</li><?php endif ?></ul>
        </div>
        <?php // one-tap verify only where every flag is minor: an issue with an unexpected story or a missing one needs a look
        if (Review::inGroup('minor', array_map(Review::kindOf(...), $r['flags']))): ?>
          <form method="post" action="/review/verify" class="queue-ok">
            <?= ComicReader\View::csrfField() ?>
            <input type="hidden" name="issue_ids[]" value="<?= $r['id'] ?>">
            <input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/review') ?>">
            <button type="submit" data-arm="Mark <?= h($name) ?> as verified (you can undo)">Looks right ✓</button>
          </form>
        <?php else: ?>
          <a class="button queue-ok" href="/issue/<?= $r['id'] ?>?<?= h(http_build_query(['review' => 1, 'f' => $group, 'sort' => $sort, 'i' => $only ?: null])) ?>">Check pages ›</a>
        <?php endif ?>
      </li>
    <?php endforeach ?>
  </ol>
  <?php if (!$rows): ?><p>Nothing to review here.</p><?php endif ?>

  <?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Queue pages">
      <?php if ($page > 1): ?><a rel="prev" href="/review<?= $q(['f' => $group === 'all' ? null : $group, 'sort' => $sort === 'worst' ? null : $sort, 'page' => $page - 1]) ?>">‹ Previous</a><?php endif ?>
      <span>Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?><a rel="next" href="/review<?= $q(['f' => $group === 'all' ? null : $group, 'sort' => $sort === 'worst' ? null : $sort, 'page' => $page + 1]) ?>">Next ›</a><?php endif ?>
    </nav>
  <?php endif ?>

<?php elseif ($tab === 'unassigned'): ?>
  <p class="hint">Pages the scanner thinks are story but put in no story. Open the issue, tick them and move them to
    the right story, or mark them as what they really are.</p>
  <table>
    <thead><tr><th>Issue</th><th>Pages</th><th>Positions</th></tr></thead>
    <tbody>
      <?php foreach ($unassigned as $u): ?>
        <tr><td><a href="/issue/<?= $u['id'] ?>?review=1"><?= h(issueName($label($u['imprint_id']), $u['number'])) ?></a></td>
            <td><?= $u['n'] ?></td><td><?= h($u['positions']) ?></td></tr>
      <?php endforeach ?>
    </tbody>
  </table>
  <?php if (!$unassigned): ?><p>None.</p><?php endif ?>

<?php else: ?>
  <p class="hint">Stories with episodes that should be in issues you have, but aren’t assigned. Each link opens that
    issue with the story already chosen in “Move to story”.</p>
  <table>
    <thead><tr><th>Story</th><th>In the library but not assigned</th></tr></thead>
    <tbody>
      <?php foreach ($missing as $m): ?>
        <tr><td><a href="/arc/<?= $m['arc_id'] ?>"><?= h($m['story']) ?></a></td>
            <td><?php foreach ($m['issues'] as $number => $issueId): ?><a href="/issue/<?= $issueId ?>?review=1&amp;story=<?= $m['arc_id'] ?>"><?= h(ComicReader\Numbering::format($label($m['imprint_id']), $number)) ?></a> <?php endforeach ?></td></tr>
      <?php endforeach ?>
    </tbody>
  </table>
  <?php if (!$missing): ?><p>None.</p><?php endif ?>
<?php endif ?>
<?php if ($tab === 'flagged'): ?><script src="/edit.js?v=<?= filemtime(dirname(__DIR__) . '/public/edit.js') ?>" defer></script><?php endif ?>
<script src="/queue.js?v=<?= filemtime(dirname(__DIR__) . '/public/queue.js') ?>" defer></script>
