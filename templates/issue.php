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
?>
<h1>Check pages: <?= h($issue['imprint_name']) ?> <?= h($name) ?></h1>
<p class="actions">
  <a class="button" href="/read/issue/<?= $issue['id'] ?>/1">Read</a>
  <a href="/issue/<?= $issue['id'] ?>">Contents</a>
  <?php if ($prev): ?><a href="/issue/<?= $prev ?>?check=1">‹ Previous</a><?php endif ?>
  <?php if ($next): ?><a href="/issue/<?= $next ?>?check=1">Next ›</a><?php endif ?>
</p>
<p><code><?= h($issue['file']) ?></code> <span class="badge"><?= h(ComicReader\Review::statusLabel($issue['status'])) ?></span></p>

<?php if ($review): $rq = ['f' => $review['group'], 'sort' => $review['sort']]; ?>
  <section class="review-panel" aria-labelledby="review-h">
    <h2 id="review-h">Review</h2>
    <table>
      <thead><tr><th>Story</th><th>Expected</th><th>Assigned</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($review['compare'] as $c): ?>
          <tr class="<?= $c['ok'] ? 'ok' : 'off' ?>">
            <td><?= $c['arc_id'] ? '<a href="/arc/' . $c['arc_id'] . '">' . h($c['story']) . '</a>' : h($c['story']) ?></td>
            <td><?= $c['expected'] !== null ? '~' . h($c['expected']) . 'p' : (($c['listed'] ?? false) ? 'listed, no page count' : 'not listed') ?></td>
            <td><?= $c['actual'] ?>p</td>
            <td><?= $c['ok'] ? '✓' : '✗' ?></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
    <p class="hint">A spread counts as two pages. Fix pages with the tick boxes below, then verify.</p>
    <div class="review-actions">
      <form method="post" action="/review/verify">
        <?= ComicReader\View::csrfField() ?>
        <input type="hidden" name="issue_ids[]" value="<?= $issue['id'] ?>">
        <input type="hidden" name="f" value="<?= h($review['group']) ?>"><input type="hidden" name="sort" value="<?= h($review['sort']) ?>">
        <?php if ($review['queued']): ?>
          <input type="hidden" name="next" value="1">
          <button type="submit">Mark verified &amp; next</button>
        <?php else: ?>
          <input type="hidden" name="return" value="/issue/<?= $issue['id'] ?>?check=1">
          <button type="submit">Mark verified</button>
        <?php endif ?>
      </form>
      <?php if ($review['queued'] && $review['next']): ?><a class="button" href="/issue/<?= $review['next'] ?>?<?= h(http_build_query(['review' => 1] + $rq)) ?>">Skip</a><?php endif ?>
      <a href="/review?<?= h(http_build_query($rq)) ?>"><?= $review['queued'] ? 'Back to the queue' : 'Review queue' ?></a>
      <form method="post" action="/review/reset">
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
            <button type="submit" data-arm="Move pages <?= $s['from'] ?>–<?= $s['to'] ?> to <?= h($story) ?> (you can undo)">Use this</button>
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
          <?= h(ComicReader\Review::describe($f, $names)) ?><?= $done[$k] ? '<span class="visually-hidden"> (checked)</span>' : '' ?></li>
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

<section>
  <h2>Pages</h2>
  <?php if ($canEdit): ?>
    <p class="hint">Tick pages (shift-click ticks a run), then choose what to do below. Hidden pages are shown here
      faded; readers never see them. ✎ marks a page edited by hand.</p>
    <form method="post" action="/edit" class="story-form bulk-edit"
          data-page="<?= $pages[0]['id'] ?? '' ?>">
      <?= ComicReader\View::csrfField() ?>
      <input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/') ?>">
  <?php endif ?>
  <?php if ($key): ?>
    <ul class="legend"><?php foreach ($key as $ep => $story): ?><li><span class="swatch ep-<?= $colours[$ep] ?>" aria-hidden="true"></span><?= h($story) ?></li><?php endforeach ?></ul>
  <?php endif ?>
  <?php $kindLabels = ComicReader\PageKind::labels(); ?>
  <ol class="sheet">
    <?php foreach ($pages as $p):
        $c = $p['episode_id'] === null ? null : ($colours[$p['episode_id']] ?? null);
        $tag = $p['series_name'] ?? ($kindLabels[$p['kind']] ?? $p['kind']);
    ?>
      <li id="page-<?= $p['pos'] + 1 ?>" class="<?= $c === null ? 'kind-other' : 'ep-' . $c ?><?= $p['missing'] ? ' gone' : '' ?><?= $p['hidden'] ? ' hidden-page' : '' ?>">
        <a href="<?= $p['hidden'] || $p['missing'] ? '/img/page/' . $p['id'] : "/read/issue/{$issue['id']}/?at={$p['id']}" ?>"><?= thumb($p, 'Page ' . ($p['pos'] + 1) . ": $tag") ?></a>
        <?php if ($canEdit): ?>
          <label class="check"><input type="checkbox" class="pick" name="page_ids[]" value="<?= $p['id'] ?>">
            <?= $p['pos'] + 1 ?> · <?= h($tag) ?><?= $p['source'] === 'manual' ? ' ✎' : '' ?></label>
          <?php if ($p['hidden']): ?><span class="badge">hidden</span><?php endif ?>
        <?php else: ?>
          <span><?= $p['pos'] + 1 ?> · <?= h($tag) ?></span>
        <?php endif ?>
      </li>
    <?php endforeach ?>
  </ol>
  <?php if ($canEdit): ?>
      <div class="bulk-bar">
        <span id="picked" aria-live="polite">None selected</span>
        <label>Change them:
          <select name="action" class="bulk-action">
            <option value="assign" data-arm="Move the ticked pages to the chosen story (you can undo)">Move to a story</option>
            <option value="hide" data-arm="Hide the ticked pages from reading (you can undo)">Hide from reading</option>
            <?php if (array_filter(array_column($pages, 'hidden'))): ?>
              <option value="show" data-arm="Show the ticked pages when reading again (you can undo)">Show again</option>
            <?php endif ?>
            <optgroup label="Not part of a story">
              <?php foreach (ComicReader\PageKind::labels() as $k => $label): ?>
                <option value="kind:<?= $k ?>" data-arm="Take the ticked pages out of their stories (you can undo)"><?= h($label) ?></option>
              <?php endforeach ?>
            </optgroup>
          </select>
        </label>
        <span class="move-to">
        <label>Story:
          <select name="arc_id" class="story-picker">
            <option value="">Choose a story…</option>
            <?php $pre = $review['story'] ?? null; if ($pre && !in_array($pre['id'], array_column($stories, 'id'), true)) $stories[] = $pre; ?>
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
        <button type="submit" class="bulk-apply" data-arm="Move the ticked pages to the chosen story (you can undo)">Apply</button>
      </div>
    </form>
    <script src="/edit.js?v=<?= filemtime(dirname(__DIR__) . '/public/edit.js') ?>" defer></script>
  <?php endif ?>
</section>
<script src="/magnify.js?v=<?= filemtime(dirname(__DIR__) . '/public/magnify.js') ?>" defer></script>
