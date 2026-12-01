<?php
use function ComicReader\{h, issueName, thumb};

$view = 'issues';
$base = "/i/{$imprint['code']}/issues";
$link = fn(int $p, bool $old, ?bool $unread = null) => h($base . '?' . http_build_query(['sort' => $old ? 'oldest' : 'newest', 'page' => $p]
    + ($unread === null ? [] : ['unread' => (int) $unread])));
?>
<h1><?= h($imprint['name']) ?></h1>
<?php require __DIR__ . '/_switch.php' ?>

<p class="filters">
  <?= $total ?> <?= h(strtolower($plural)) ?> ·
  <?php if ($oldest): ?><a href="<?= $link(1, false) ?>">Newest first</a> · <strong>Oldest first</strong>
  <?php else: ?><strong>Newest first</strong> · <a href="<?= $link(1, true) ?>">Oldest first</a><?php endif ?>
  · <?php if ($hideRead): ?>Hiding read · <a href="<?= $link(1, $oldest, false) ?>">Show them</a>
  <?php elseif ($read): ?><a href="<?= $link(1, $oldest, true) ?>">Hide read</a><?php endif ?>
</p>
<form class="filters jump-to" method="get" action="<?= h($base) ?>">
  <?php if ($oldest): ?><input type="hidden" name="sort" value="oldest"><?php endif ?>
  <label>Go to <?= h($imprint['number_label']) ?> <input type="text" name="n" inputmode="decimal" pattern="\d+(\.\d+)?" size="6" required
    placeholder="<?= ComicReader\Numbering::isVolume($imprint['number_label']) ? 'e.g. 3.12 or 201' : 'e.g. 213' ?>"></label>
  <button>Go</button>
</form>

<ul class="cards covers">
  <?php foreach ($issues as $i): $name = issueName($imprint['number_label'], $i['number']); $isRead = isset($read[(int) $i['id']]); ?>
    <li id="n<?= $i['number'] ?>"<?= $isRead ? ' class="read"' : '' ?>>
      <a href="/read/issue/<?= $i['id'] ?>/1">
        <?= $i['cover'] ? thumb(['id' => $i['cover'], 'w' => $i['w'], 'h' => $i['h'], 'spread' => $i['spread']], "$name cover") : '' ?>
        <strong><?= h($name) ?></strong>
      </a>
      <span>
        <?php if ($isRead): ?><span class="read-mark">✓ Read</span> ·<?php endif ?>
        <a href="/issue/<?= $i['id'] ?>">Contents</a>
        <?php if ($canEdit): ?>
          · <a href="/issue/<?= $i['id'] ?>?check=1">Check</a>
          <?php if (!in_array($i['status'], ['auto', 'verified'], true)): ?><span class="badge"><?= h(ComicReader\Review::statusLabel($i['status'])) ?></span><?php endif ?>
        <?php endif ?>
      </span>
    </li>
  <?php endforeach ?>
</ul>

<?php if ($pages > 1): ?>
  <nav class="pager" aria-label="<?= h($plural) ?> pages">
    <?php if ($page > 1): ?><a href="<?= $link(1, $oldest) ?>">« First</a> <a rel="prev" href="<?= $link($page - 1, $oldest) ?>">‹ Previous</a><?php endif ?>
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?><a rel="next" href="<?= $link($page + 1, $oldest) ?>">Next ›</a> <a href="<?= $link($pages, $oldest) ?>">Last »</a><?php endif ?>
  </nav>
<?php endif ?>
