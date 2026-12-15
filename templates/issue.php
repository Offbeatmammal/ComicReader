<?php
use function ComicReader\{h, thumb};

$name = ComicReader\issueName($issue['number_label'], $issue['number']);
// One colour per story run in this issue, in page order (the palette in style.css), and its name for the key
$colours = $key = [];
foreach ($pages as $p) {
    if ($p['episode_id'] !== null && !$p['missing'] && !isset($colours[$p['episode_id']])) {
        $colours[$p['episode_id']] = count($colours) % 8;
        $key[$p['episode_id']] = ComicReader\Library::storyName($p['series_name'], ComicReader\Library::title($p['arc_title']));
    }
}
if (!$check): // the reader's view: what is in this issue, and ways into the reader
?>
<h1><?= h($issue['imprint_name']) ?> <?= h($name) ?></h1>
<p class="actions">
  <a class="button primary" href="/read/issue/<?= $issue['id'] ?>/1">Read the whole issue</a>
  <?php if ($prev): ?><a href="/issue/<?= $prev ?>">‹ Previous</a><?php endif ?>
  <?php if ($next): ?><a href="/issue/<?= $next ?>">Next ›</a><?php endif ?>
  <?php if ($canEdit): ?><a href="/issue/<?= $issue['id'] ?>?check=1">Check pages</a><?php endif ?>
  <?php $markKind = 'issue'; $markId = $issue['id']; $markRead = $read; require __DIR__ . '/_mark_read.php' ?>
</p>
<?php if ($read): ?><p class="muted">You’ve read this.</p><?php endif ?>
<?php if ($contents): ?>
  <section aria-labelledby="contents-h">
    <h2 id="contents-h">Stories</h2>
    <ul class="contents">
      <?php foreach ($contents as $c): ?>
        <li><span class="swatch ep-<?= $colours[$c['episode_id']] ?? 'x' ?>" aria-hidden="true"></span><a href="/read/arc/<?= $c['arc_id'] ?>/?at=<?= $c['page'] ?>"><?= h($c['name']) ?></a><?= $c['ep_no'] !== null ? ' · Ep ' . h($c['ep_no']) : '' ?>
          · <a href="/arc/<?= $c['arc_id'] ?>">all episodes</a></li>
      <?php endforeach ?>
    </ul>
  </section>
<?php endif ?>
<section aria-labelledby="pages-h">
  <h2 id="pages-h">Pages</h2>
  <?php $k = 0; ?>
  <ol class="sheet">
    <?php foreach ($pages as $p): if ($p['missing']) continue; $k++;
        $c = $p['episode_id'] === null ? null : ($colours[$p['episode_id']] ?? null); ?>
      <li class="<?= $c === null ? 'kind-other' : 'ep-' . $c ?>">
        <a href="/read/issue/<?= $issue['id'] ?>/<?= $k ?>"><?= thumb($p, "Page $k" . ($p['series_name'] ? ": {$p['series_name']}" : '')) ?></a>
        <span><?= $k ?></span>
      </li>
    <?php endforeach ?>
  </ol>
</section>
<?php return; endif ?>
<?php /* Editors' page sheet ("Check pages"): the scan as imported, to fix with the tick boxes. */

$expected = json_decode((string) $issue['contents'], true) ?? [];
$flags = json_decode($issue['flags'], true) ?? [];
// "Tick" beside a flag or a story ticks the pages it is about and scrolls to them (edit.js); without JS it jumps there
$arcPages = [];
foreach ($pages as $p) {
    if ($p['arc_id'] !== null && !$p['hidden']) $arcPages[$p['arc_id']][] = (int) $p['pos'];
}
$tick = fn(array $pos, string $what) => !$canEdit || !$pos ? '' : '<a class="tick-pages" href="#page-' . ($pos[0] + 1)
    . '" data-select="' . implode(' ', array_map(fn(int $n) => $n + 1, $pos)) . '" aria-label="' . h("Tick $what") . '">Tick</a>';
?>
<h1>Check pages: <?= h($issue['imprint_name']) ?> <?= h($name) ?></h1>
<p class="actions">
  <a class="button" href="/read/issue/<?= $issue['id'] ?>/1">Read</a>
  <a href="/issue/<?= $issue['id'] ?>">Contents</a>
  <?php if ($prev): ?><a href="/issue/<?= $prev ?>?check=1">‹ Previous</a><?php endif ?>
  <?php if ($next): ?><a href="/issue/<?= $next ?>?check=1">Next ›</a><?php endif ?>
</p>
<div id="sheet-head"><?php /* edit.js swaps this and #sheet-pages in after an edit, instead of reloading */ ?>
<p><code><?= h($issue['file']) ?></code> <span class="badge"><?= h(ComicReader\Review::statusLabel($issue['status'])) ?></span></p>

<?php if ($review): $rq = ['f' => $review['group'], 'sort' => $review['sort'], 'i' => $review['only'] ?: null]; ?>
  <section class="review-panel" aria-labelledby="review-h">
    <h2 id="review-h">Review</h2>
    <table>
      <thead><tr><th>Story</th><th>Expected</th><th>Assigned</th><th><span class="visually-hidden">Right?</span></th><th><span class="visually-hidden">Pages</span></th></tr></thead>
      <tbody>
        <?php foreach ($review['compare'] as $c): ?>
          <tr class="<?= $c['ok'] ? 'ok' : 'off' ?>">
            <td><?= $c['arc_id'] ? '<a href="/arc/' . $c['arc_id'] . '">' . h($c['story']) . '</a>' : h($c['story']) ?></td>
            <td><?= $c['expected'] !== null ? '~' . h($c['expected']) . 'p' : (($c['listed'] ?? false) ? 'listed, no page count' : 'not listed') ?></td>
            <td><?= $c['actual'] ?>p</td>
            <td><span aria-hidden="true"><?= $c['ok'] ? '✓' : '✗' ?></span><span class="visually-hidden"><?= $c['ok'] ? 'right' : 'not right' ?></span></td>
            <td><?= $c['arc_id'] ? $tick($arcPages[$c['arc_id']] ?? [], "the pages of {$c['story']}") : '' ?></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
    <p class="hint">A spread counts as two pages. Fix pages with the tick boxes below, then verify.</p>
    <div class="review-actions">
      <form method="post" action="/review/verify" id="verify-form">
        <?= ComicReader\View::csrfField() ?>
        <input type="hidden" name="issue_ids[]" value="<?= $issue['id'] ?>">
        <input type="hidden" name="f" value="<?= h($review['group']) ?>"><input type="hidden" name="sort" value="<?= h($review['sort']) ?>"><input type="hidden" name="i" value="<?= h($review['only']) ?>">
        <?php if ($review['queued']): ?>
          <input type="hidden" name="next" value="1">
          <button type="submit" class="button primary">Mark verified &amp; next</button>
        <?php else: ?>
          <input type="hidden" name="return" value="/issue/<?= $issue['id'] ?>?check=1">
          <button type="submit">Mark verified</button>
        <?php endif ?>
      </form>
      <?php if ($review['queued'] && $review['next']): ?><a class="button" href="/issue/<?= $review['next'] ?>?<?= h(http_build_query(['review' => 1] + $rq)) ?>">Skip</a><?php endif ?>
      <a class="button" href="<?= h($review['list']) ?>"><?= $review['queued'] ? 'Back to the queue' : 'Review queue' ?></a>
      <form method="post" action="/review/reset" class="reset">
        <?= ComicReader\View::csrfField() ?>
        <input type="hidden" name="issue_id" value="<?= $issue['id'] ?>">
        <input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/') ?>">
        <button type="submit" class="danger" data-arm="Throw away every hand edit to this issue and go back to the scanner’s version. This can’t be undone">Reset to automatic</button>
      </form>
    </div>
  </section>
<?php endif ?>

<?php if ($suggestions): ?>
  <section class="suggestions" aria-labelledby="suggest-h">
    <h2 id="suggest-h">Suggested story names</h2>
    <p class="hint">Read from the story’s first page by the title pass, but not certain: check the pages below first.
      Each one moves its pages into that story; you can undo it.</p>
    <ul>
      <?php foreach ($suggestions as $s): $story = ComicReader\Library::storyName($s['series'], $s['title'] ?: ComicReader\Importer::UNTITLED); ?>
        <li>
          <form method="post" action="/edit">
            <?= ComicReader\View::csrfField() ?>
            <input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/') ?>">
            <input type="hidden" name="action" value="assign">
            <?php foreach ($s['page_ids'] as $pid): ?><input type="hidden" name="page_ids[]" value="<?= $pid ?>"><?php endforeach ?>
            <input type="hidden" name="new_series" value="<?= h($s['series']) ?>">
            <input type="hidden" name="new_title" value="<?= h($s['title']) ?>">
            <a href="#page-<?= $s['from'] ?>">Pages <?= $s['from'] ?>–<?= $s['to'] ?></a>: <strong><?= h($story) ?></strong>
            <?php if ($s['note']): ?><span class="badge"><?= h($s['note']) ?></span><?php endif ?>
            <button type="submit" title="Move pages <?= $s['from'] ?>–<?= $s['to'] ?> to <?= h($story) ?> (you can undo)">Use this</button>
          </form>
        </li>
      <?php endforeach ?>
    </ul>
  </section>
<?php endif ?>

<?php if ($flags):
    $done = array_map(fn(string $f) => ComicReader\Review::flagDone($f, $pages, $issue['status']), $flags);
    $left = count($flags) - count(array_filter($done)); ?>
  <section aria-labelledby="flags-h">
    <h2 id="flags-h">Flags <span class="muted"><?= $left === 0 ? 'all checked' : (count($flags) - $left) . ' of ' . count($flags) . ' checked' ?></span></h2>
    <ul class="flag-list">
      <?php foreach ($flags as $k => $f): ?>
        <li<?= $done[$k] ? ' class="checked"' : '' ?>><span aria-hidden="true"><?= $done[$k] ? '✓' : '•' ?></span>
          <?= h($said = ComicReader\Review::describe($f, $names)) ?><?= $done[$k] ? '<span class="visually-hidden"> (checked)</span>' : '' ?>
          <?= $tick(ComicReader\Review::flagPages($f, $pages), "the pages of: $said") ?></li>
      <?php endforeach ?>
    </ul>
    <?php if ($left && $issue['status'] !== 'verified'): ?><p class="hint">A flag is ticked once its pages have been set by hand. Verify the issue when the rest look right.</p><?php endif ?>
  </section>
<?php endif ?>

<?php if ($expected): ?>
  <details>
    <summary>Expected contents (<?= count($expected) ?> stories)</summary>
    <table>
      <thead><tr><th>Series</th><th>Story</th><th>Pages</th><th>Span</th></tr></thead>
      <tbody>
        <?php foreach ($expected as $b): ?>
          <tr><td><?= h($b['series']) ?></td><td><?= h($b['title']) ?></td><td><?= h($b['pages'] ?? '') ?></td>
              <td><?= h(ComicReader\numbers($issue['number_label'], $b['first'] ?? null, $b['last'] ?? null)) ?></td></tr>
        <?php endforeach ?>
      </tbody>
    </table>
    <?php $gcd = array_find(array_column($expected, 'source'), fn(?string $u) => str_starts_with((string) $u, 'https://www.comics.org/')); ?>
    <?php if ($gcd): // CC BY-SA asks for credit wherever the data is shown ?>
      <p class="hint">Contents from the <a href="<?= h($gcd) ?>">Grand Comics Database</a>, licensed
        <a href="https://creativecommons.org/licenses/by-sa/4.0/">CC BY-SA 4.0</a>.</p>
    <?php endif ?>
  </details>
<?php endif ?>
</div>

<section>
  <h2>Pages</h2>
  <?php if ($canEdit): ?>
    <p class="hint">Tick pages<span class="keys-hint"> (shift-click ticks a run)</span>, then choose what to do below. Hidden pages are shown here
      faded; readers never see them. ✎ marks a page edited by hand.</p>
    <form method="post" action="/edit" class="story-form bulk-edit"
          data-page="<?= $pages[0]['id'] ?? '' ?>">
      <?= ComicReader\View::csrfField() ?>
      <input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/') ?>">
  <?php endif ?>
  <div id="sheet-pages">
  <?php if ($key): ?>
    <ul class="legend"><?php foreach ($key as $ep => $story): ?><li><span class="swatch ep-<?= $colours[$ep] ?>" aria-hidden="true"></span><?= h($story) ?></li><?php endforeach ?></ul>
  <?php endif ?>
  <?php $kindLabels = ComicReader\PageKind::labels(); ?>
  <ol class="sheet" data-zoom>
    <?php foreach ($pages as $p):
        // a page gone from the archive that holds nothing (no story, no edit) is a leftover of another file once
        // read under this number (an annual numbered "1763b"): nothing to check
        if ($p['missing'] && $p['episode_id'] === null && $p['source'] !== 'manual') continue;
        $c = $p['episode_id'] === null ? null : ($colours[$p['episode_id']] ?? null);
        $unplaced = $p['series_name'] === null && $p['kind'] === 'story' && !$p['hidden']; // story, but in no story: to fix
        $tag = $p['series_name'] !== null && $p['kind'] === 'cover' ? $p['series_name'] . ' · cover'
            : $p['series_name'] ?? ($unplaced ? 'no story' : ($kindLabels[$p['kind']] ?? $p['kind']));
        // the whole story name ("The Out: Book Two · Ep 3"): a tooltip here, the label in the touch viewer (magnify.js)
        $story = $p['series_name'] === null ? null : ComicReader\Library::storyName($p['series_name'], $p['arc_title'])
            . ($p['ep_no'] !== null ? ' · Ep ' . $p['ep_no'] : '');
    ?>
      <li<?= $story !== null ? ' data-story="' . h(($p['pos'] + 1) . " · $story") . '"' : '' ?> id="page-<?= $p['pos'] + 1 ?>" class="<?= $c === null ? 'kind-other' : 'ep-' . $c ?><?= $unplaced ? ' unplaced' : '' ?><?= $p['missing'] ? ' gone' : '' ?><?= $p['hidden'] ? ' hidden-page' : '' ?>">
        <a href="<?= $p['hidden'] || $p['missing'] ? '/img/page/' . $p['id'] : "/read/issue/{$issue['id']}/?at={$p['id']}" ?>"><?= thumb($p, 'Page ' . ($p['pos'] + 1) . ": $tag") ?></a>
        <?php if ($canEdit): ?>
          <label class="check"<?= $story !== null ? ' title="' . h($story) . '"' : '' ?>><input type="checkbox" class="pick" name="page_ids[]" value="<?= $p['id'] ?>">
            <?= $p['pos'] + 1 ?> · <?= h($tag) ?><?= $p['source'] === 'manual' ? '<span aria-hidden="true"> ✎</span><span class="visually-hidden">, edited by hand</span>' : '' ?></label>
          <?php if ($p['hidden']): ?><span class="badge">hidden</span><?php endif ?>
        <?php else: ?>
          <span<?= $story !== null ? ' title="' . h($story) . '"' : '' ?>><?= $p['pos'] + 1 ?> · <?= h($tag) ?></span>
        <?php endif ?>
      </li>
    <?php endforeach ?>
  </ol>
  </div>
  <?php if ($canEdit):
      $pre = $review['story'] ?? null;
      if ($pre && !in_array($pre['id'], array_column($stories, 'id'), true)) $stories[] = $pre;
      // One-tap story buttons: this issue's stories in page order, bordered in their colour on the sheet (a border, as
      // arm.js relabels a button as plain text), then the rest of the list (expected here, then from the issues either
      // side), as many as fit in a few rows
      $arcColour = [];
      foreach ($pages as $p) {
          if ($p['arc_id'] !== null && $p['episode_id'] !== null && isset($colours[$p['episode_id']])) $arcColour[(int) $p['arc_id']] ??= $colours[$p['episode_id']];
      }
      $byId = array_column($stories, null, 'id');
      $quick = [];
      foreach (array_keys($arcColour) as $id) if (isset($byId[$id])) $quick[$id] = $byId[$id];
      foreach ($stories as $s) $quick[$s['id']] ??= $s;
      $quick = array_slice($quick, 0, 12, true); ?>
      <div class="bulk-bar">
        <span id="picked" aria-live="polite">None selected</span>
        <div class="bar-note" role="status"><?php /* edit.js keeps the last edit's message and its Undo here */ ?></div>
        <?php if ($review): // the sheet is long: verify from here once the pages are right, without scrolling back up ?>
          <span class="bar-verify">
            <button type="submit" form="verify-form"><?= $review['queued'] ? 'Mark verified &amp; next' : 'Mark verified' ?></button>
            <?php if ($review['queued'] && $review['next']): ?><a class="button" href="/issue/<?= $review['next'] ?>?<?= h(http_build_query(['review' => 1] + $rq)) ?>">Skip</a><?php endif ?>
          </span>
        <?php endif ?>
        <?php if ($quick): ?>
          <div class="story-buttons" role="group" aria-label="Move the ticked pages to">
            <?php foreach ($quick as $id => $s): ?>
              <button type="submit" name="do" value="story:<?= $id ?>" class="ep-<?= $arcColour[$id] ?? 'x' ?>" title="Move the ticked pages to <?= h($s['label']) ?> (you can undo)"><?= h($s['label']) ?></button>
            <?php endforeach ?>
          </div>
        <?php endif ?>
        <span class="kind-buttons" role="group" aria-label="Mark the ticked pages as">
          <?php foreach (['ad', 'editorial', 'promo', 'scanner'] as $k): ?>
            <button type="submit" name="do" value="kind:<?= $k ?>" title="Mark the ticked pages as <?= h(ComicReader\PageKind::labels()[$k]) ?>, out of their stories<?= $k === 'scanner' ? ' and hidden from reading' : '' ?> (you can undo)"><?= ['ad' => 'Advert', 'editorial' => 'Editorial', 'promo' => 'Promo', 'scanner' => 'Scanner'][$k] ?></button>
          <?php endforeach ?>
        </span>
        <label><span class="visually-hidden">Change them:</span>
          <select name="action" class="bulk-action">
            <option value="assign" data-title="Move the ticked pages to the chosen story (you can undo)">Move to a story</option>
            <option value="hide" data-title="Hide the ticked pages from reading (you can undo)">Hide from reading</option>
            <option value="place" data-title="Move the ticked pages to read after the page you give (you can undo)">Move after page…</option>
            <option value="pair" data-title="Join the two ticked pages as one spread: they read side by side (you can undo)">Join as a spread</option>
            <?php if (array_filter(array_column($pages, 'pair_with'))): ?>
              <option value="unpair" data-title="Split the ticked joined spread back into two pages (you can undo)">Split the spread</option>
            <?php endif ?>
            <?php if (array_filter(array_column($pages, 'hidden'))): ?>
              <option value="show" data-title="Show the ticked pages when reading again (you can undo)">Show again</option>
            <?php endif ?>
            <optgroup label="Not part of a story">
              <?php foreach (ComicReader\PageKind::labels() as $k => $label): ?>
                <option value="kind:<?= $k ?>" data-title="Take the ticked pages out of their stories<?= $k === 'scanner' ? ' and hide them from reading' : '' ?> (you can undo)"><?= h($label) ?></option>
              <?php endforeach ?>
            </optgroup>
          </select>
        </label>
        <label data-show-for="place" class="after-page">After page <input type="number" name="after" min="0" max="<?= count($pages) ?>" inputmode="numeric" size="4"></label>
        <span class="move-to">
        <label>Story:
          <select name="arc_id" class="story-picker">
            <option value="">Choose a story…</option>
            <?php foreach ($stories as $s): ?><option value="<?= $s['id'] ?>"<?= $pre && $pre['id'] === $s['id'] ? ' selected' : '' ?>><?= h($s['label']) ?></option><?php endforeach ?>
          </select>
        </label>
        <input type="search" class="story-search" placeholder="Find another story" aria-label="Find another story">
        <details class="new-story">
          <summary>New story</summary>
          <label>Series <input name="new_series" autocomplete="off" placeholder="e.g. Star Patrol"></label>
          <label>Story title <input name="new_title" autocomplete="off" placeholder="blank if it has none"></label>
        </details>
        </span>
        <button type="submit" class="bulk-apply" title="Move the ticked pages to the chosen story (you can undo)">Apply</button>
      </div>
    </form>
    <script src="/edit.js?v=<?= filemtime(dirname(__DIR__) . '/public/edit.js') ?>" defer></script>
  <?php endif ?>
</section>
