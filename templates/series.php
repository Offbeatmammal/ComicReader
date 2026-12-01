<?php
use ComicReader\Library;
use function ComicReader\{h, issueList, numbers, thumb};

$label = $series['number_label'];
// What each story is searched by: the series name, its title and creators (the same rule as the Series page).
$hay = fn(array $a) => mb_strtolower($series['name'] . ' ' . $a['title'] . ' ' . implode(' ', json_decode($a['creators'], true) ?: []));
$shown = count(array_filter($arcs, fn(array $a) => Library::seriesMatches(['name' => $hay($a), 'search' => ''], $q)));
?>
<h1><?= h($series['name']) ?></h1>
<?php $filtering = count($arcs) > 3 || $q !== ''; ?>
<?php if (!$filtering || $canEdit): ?>
  <p><?= $filtering ? '' : count($arcs) . ' ' . (count($arcs) === 1 ? 'story' : 'stories') ?><?php if ($canEdit): ?><?= $filtering ? '' : ' · ' ?>code <code><?= h($series['code']) ?></code><?php endif ?></p>
<?php endif ?>
<?php if (array_sum(array_column($arcs, 'held_count')) > 0): ?>
  <p class="actions">
    <?php if ($latest): ?><a class="button primary" href="/read/arc/<?= $latest['id'] ?>/<?= $latest['mark']['page'] ?>">Continue <?= h(Library::title($latest['title'])) ?> (page <?= $latest['mark']['page'] ?> of <?= $latest['mark']['total'] ?>)</a><?php endif ?>
    <?php if ($mark): ?><a class="button<?= $latest ? '' : ' primary' ?>" href="/read/series/<?= $series['id'] ?>/<?= $mark['page'] ?>">Continue the series (page <?= $mark['page'] ?> of <?= $mark['total'] ?>)</a><?php endif ?>
    <a class="button<?= $mark || $latest ? '' : ' primary' ?>" href="/read/series/<?= $series['id'] ?>/1<?= $mark ? '?restart=1' : '' ?>">Read the whole series from the start</a>
  </p>
<?php endif ?>

<?php if (count($arcs) > 3 || $q !== ''): // a search can hide every story, so the box to clear it must show ?>
  <form class="filters" method="get" role="search">
    <label>Find a story
      <input type="search" name="q" value="<?= h($q) ?>" placeholder="Title or creator" data-filter="section.arc"
             data-save="/series/<?= (int) $series['id'] ?>/view" data-csrf="<?= h($csrf) ?>"
             aria-controls="stories" autocomplete="off">
    </label>
    <button>Show</button>
  </form>
  <p id="filter-count" aria-live="polite" data-one="story" data-many="stories"><?= $shown ?> <?= $shown === 1 ? 'story' : 'stories' ?></p>
<?php endif ?>
<?php if ($readCount): ?>
  <p class="filters"><?= $hideRead
      ? 'Hiding ' . $readCount . ' read ' . ($readCount === 1 ? 'story' : 'stories') . ' · <a href="/series/' . (int) $series['id'] . '?unread=0">Show them</a>'
      : '<a href="/series/' . (int) $series['id'] . '?unread=1">Hide read stories (' . $readCount . ')</a>' ?></p>
<?php endif ?>
<div id="stories">
<?php foreach ($arcs as $a): ?>
  <?php $isRead = isset($read[(int) $a['id']]); ?>
  <section class="arc<?= $isRead ? ' read' : '' ?>" data-search="<?= h($hay($a)) ?>"<?= Library::seriesMatches(['name' => $hay($a), 'search' => ''], $q) ? '' : ' hidden' ?>>
    <h2><a href="/arc/<?= $a['id'] ?>"><?= h(Library::title($a['title'])) ?></a></h2>
    <p>
      <?php if ($a['number_from'] !== null): ?><?= h(numbers($label, $a['number_from'], $a['number_to'])) ?> · <?php endif ?>
      <?= $a['held_count'] ?><?= $a['expected_count'] ? '/' . $a['expected_count'] : '' ?> episodes
      <?php if ($canEdit && $a['unverified']): ?><span class="badge">to check</span><?php endif ?>
      <?php if ($isRead): ?>· <span class="read-mark">✓ Read</span>
      <?php elseif ($a['mark']): ?>· <?= $a['mark']['page'] >= $a['mark']['total'] ? 'Finished'
          : '<a href="/read/arc/' . $a['id'] . '/' . $a['mark']['page'] . '">Continue (page ' . $a['mark']['page'] . ')</a>' ?><?php endif ?>
    </p>
    <?php if (($canEdit && $a['unassigned']) || $a['not_in_library']): ?>
      <p class="missing">Missing:
        <?php if ($canEdit && $a['unassigned']): ?>in the library but not assigned <?= h(issueList($label, $a['unassigned'])) ?>.<?php endif ?>
        <?php if ($a['not_in_library']): ?>not in library <?= h(issueList($label, $a['not_in_library'])) ?>.<?php endif ?>
      </p>
    <?php endif ?>
    <?php if ($a['strip']): ?>
      <div class="strip"><?php foreach ($a['strip'] as $k => $p): ?><a href="/read/arc/<?= $a['id'] ?>/<?= $k + 1 ?>"><?= thumb($p, 'Page ' . ($k + 1)) ?></a><?php endforeach ?></div>
    <?php endif ?>
  </section>
<?php endforeach ?>
</div>
<script src="/filter.js?v=<?= filemtime(dirname(__DIR__) . '/public/filter.js') ?>" defer></script>
