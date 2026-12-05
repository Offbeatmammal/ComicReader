<?php
/** Touch reader for an arc or an issue. @var string $base reader URL prefix, e.g. /read/arc/305/ */
use function ComicReader\h;

$q = $fit === 'w' ? '?fit=w' : '';
$starts = array_filter(array_column($jump, 'n'), fn(int $s) => $s <= $n);
$current = $starts ? max($starts) : 0; // first page of the story being read
?>
<h1 class="visually-hidden"><?= h($title) ?></h1>

<div class="stage fit-<?= $fit ?>" id="stage">
  <?php $shown = $page['alt'] ?? $page; // the sharper copy from another edition, when there is one (reader.js: unless originals) ?>
  <img id="page" src="/img/page/<?= $shown['id'] ?>?w=<?= $page['spread'] ? 2800 : 1600 ?>"
       alt="<?= h($title) ?>, page <?= $n ?>" draggable="false"
       <?php if ($shown['w'] && $shown['h']): ?>width="<?= $shown['w'] ?>" height="<?= $shown['h'] ?>"<?php endif ?>>
</div>

<div class="controls" id="controls">
  <div class="reader-bar">
    <?php if ($n > 1): ?><a rel="prev" href="<?= h($base . ($n - 1) . $q) ?>">‹ Previous</a><?php else: ?><a rel="prev" hidden></a><?php endif ?>
    <span id="label" aria-live="polite"><?= h($page['label']) ?> · <?= $n ?>/<?= $total ?></span>
    <?php if ($n < $total): ?><a rel="next" href="<?= h($base . ($n + 1) . $q) ?>">Next ›</a>
    <?php elseif ($end['next']): ?><a rel="next" class="primary at-end" href="<?= h($end['next'][1]) ?>"><?= h($end['next'][0]) ?> ›</a>
    <?php else: ?><a rel="next" hidden></a><?php endif ?>
  </div>
  <?php /* Looking back at an earlier page: the way back to where you had got to. reader.js keeps it in step. */ ?>
  <p class="resume" id="resume"<?= $furthest > $n ? '' : ' hidden' ?>>
    You've read up to page <span class="furthest"><?= $furthest ?></span> ·
    <a href="<?= h($base . $furthest . $q) ?>">Back to page <span class="furthest"><?= $furthest ?></span></a>
  </p>
  <?php /* After the last page: where to go next. reader.js shows it on the last page and keeps it hidden elsewhere. */ ?>
  <?php ob_start() ?>
    <p>End of <?= h($title) ?></p>
    <p class="actions">
      <?php if ($end['next']): ?><a class="button primary" href="<?= h($end['next'][1]) ?>"><?= h($end['next'][0]) ?> ›</a><?php endif ?>
      <a class="button<?= $end['next'] ? '' : ' primary' ?>" href="/">Home</a>
      <?php if ($end['back']): ?><a href="<?= h($end['back'][1]) ?>"><?= h($end['back'][0]) ?></a><?php endif ?>
    </p>
  <?php $endBox = ob_get_clean() ?>
  <div class="reader-end" id="reader-end"<?= $n < $total ? ' hidden' : '' ?>><?= $endBox ?></div>
  <?php /* Turning past the last page (swipe, tap, arrow key) opens the same choices over the page */ ?>
  <dialog class="reader-end-dialog" id="end-dialog" aria-label="End of <?= h($title) ?>">
    <?= $endBox ?>
    <form method="dialog"><button class="button">Stay on this page</button></form>
  </dialog>
  <input type="range" id="scrub" min="1" max="<?= $total ?>" value="<?= $n ?>" aria-label="Page" hidden>
  <?php /* Turning pages stays in view; everything else waits behind More so the page is not covered on a phone */ ?>
  <details class="more" id="more">
    <summary>More</summary>
  <div class="reader-bar">
    <?php if (count($jump) > 1): ?>
      <form method="get" action="<?= h($base) ?>" class="jump" id="jump">
        <label><?= $base === '' || str_starts_with($base, '/read/arc/') ? 'Episode' : 'Story' ?>
          <select name="go">
            <?php foreach ($jump as $j): ?>
              <option value="<?= $j['n'] ?>"<?= $j['n'] === $current ? ' selected' : '' ?>><?= h($j['label']) ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <button>Go</button>
      </form>
    <?php endif ?>
    <?php if ($issues): ?><a id="whole-issue" href="/read/issue/<?= $page['issue'] ?>/?at=<?= $page['id'] ?>">Read the whole <?= h($issues[$page['issue']]) ?></a><?php endif ?>
    <a id="fit" href="<?= h($base . $n . ($fit === 'w' ? '' : '?fit=w')) ?>">Fit <?= $fit === 'w' ? 'page' : 'width' ?></a>
    <button type="button" id="fullscreen" hidden>Full screen</button>
    <?php if (isset($storiesOnly)): /* an issue read: covers and story pages only, or every page (remembered) */ ?>
      <a id="stories-only" href="<?= h($base . '?' . http_build_query(['at' => $page['id'], 'stories' => $storiesOnly ? 0 : 1])) ?>"><?= $storiesOnly ? 'Show every page' : 'Story pages only' ?></a>
    <?php endif ?>
    <?php if (array_filter(array_column($client, 'alt'))): /* reader.js shows it on pages with a sharper copy */ ?>
      <button type="button" id="originals" hidden>Show the original scans</button>
      <span id="alt-from" hidden></span>
    <?php endif ?>
    <form method="post" action="/bookmark" id="pin">
      <?= ComicReader\View::csrfField() ?>
      <input type="hidden" name="base" value="<?= h($base) ?>"><input type="hidden" name="title" value="<?= h($title) ?>">
      <input type="hidden" name="page" value="<?= $n ?>"><input type="hidden" name="total" value="<?= $total ?>">
      <input type="hidden" name="label" value="<?= h($page['label']) ?>">
      <input type="hidden" name="pin" value="<?= $pinned ? '0' : '1' ?>">
      <button type="submit" aria-pressed="<?= $pinned ? 'true' : 'false' ?>"><?= $pinned ? '★ Bookmarked' : '☆ Bookmark' ?></button>
    </form>
    <?php if ($markable): ?>
      <form method="post" action="/read/mark" id="mark-read">
        <?= ComicReader\View::csrfField() ?>
        <input type="hidden" name="kind" value="<?= h($markable['kind']) ?>"><input type="hidden" name="id" value="<?= (int) $markable['id'] ?>">
        <input type="hidden" name="done" value="<?= $markable['read'] ? '0' : '1' ?>">
        <input type="hidden" name="return" value="<?= h($base . $n . $q) ?>">
        <button type="submit"><?= $markable['read'] ? 'Mark ' . ($markable['kind'] === 'issue' ? 'issue' : 'story') . ' unread' : 'Mark ' . ($markable['kind'] === 'issue' ? 'issue' : 'story') . ' read' ?></button>
      </form>
    <?php endif ?>
    <span id="offline-status" aria-live="polite"></span>
  </div>
  </details>
  <?php if ($canEdit): $kinds = ComicReader\PageKind::labels(); ?>
    <details class="edit-panel" id="edit">
      <summary>Edit this page</summary>
      <?php /* reader.js keeps page_ids[] and return pointed at the page on screen */ ?>
      <form method="post" action="/edit">
        <?= ComicReader\View::csrfField() ?><input type="hidden" name="action" value="hide">
        <input type="hidden" name="page_ids[]" value="<?= $page['id'] ?>" class="edit-page"><input type="hidden" name="return" class="edit-return">
        <button type="submit" data-arm="Hide this page: it will never show when reading (you can undo)">Hide page</button>
      </form>
      <form method="post" action="/edit">
        <?= ComicReader\View::csrfField() ?><input type="hidden" name="action" value="kind">
        <input type="hidden" name="page_ids[]" value="<?= $page['id'] ?>" class="edit-page"><input type="hidden" name="return" class="edit-return">
        <label>Not part of a story:
          <select name="kind"><?php foreach ($kinds as $k => $label): ?><option value="<?= $k ?>"><?= h($label) ?></option><?php endforeach ?></select>
        </label>
        <button type="submit" data-arm="Take this page out of its story (you can undo)">Apply</button>
      </form>
      <form method="post" action="/edit" class="story-form">
        <?= ComicReader\View::csrfField() ?><input type="hidden" name="action" value="assign">
        <input type="hidden" name="page_ids[]" value="<?= $page['id'] ?>" class="edit-page"><input type="hidden" name="return" class="edit-return">
        <label>Move to story:
          <select name="arc_id" class="story-picker"><option value="">Loading stories…</option></select>
        </label>
        <input type="search" class="story-search" placeholder="Find another story" aria-label="Find another story">
        <details class="new-story">
          <summary>New story</summary>
          <label>Series <input name="new_series" autocomplete="off" placeholder="e.g. Star Patrol"></label>
          <label>Story title <input name="new_title" autocomplete="off" placeholder="blank if it has none"></label>
        </details>
        <button type="submit" data-arm="Move this page to the chosen story (you can undo)">Move</button>
      </form>
      <p><a class="edit-issue" href="/issue/<?= $page['issue'] ?>?check=1">Edit several pages of this issue at once</a></p>
    </details>
    <script src="/edit.js?v=<?= filemtime(dirname(__DIR__) . '/public/edit.js') ?>" defer></script>
  <?php endif ?>
  <p class="hint" id="hint" hidden>Swipe or tap the edges to turn pages · pinch or double-tap to zoom · tap the middle for controls</p>
  <?php if ($flash) require __DIR__ . '/_flash.php' ?>
</div>

<script type="application/json" id="arc-data"><?= json_encode(
    ['base' => $base, 'title' => $title, 'n' => $n, 'fit' => $fit, 'pages' => $client, 'csrf' => $csrf, 'end' => $end, 'furthest' => $furthest, 'issues' => $issues ?: null],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
<script src="/reader.js?v=<?= filemtime(dirname(__DIR__) . '/public/reader.js') ?>" defer></script>
