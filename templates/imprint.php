<?php
use ComicReader\Library;
use function ComicReader\{h, numbers, thumb};

$view = 'series';
$shown = count(array_filter($series, fn(array $s) => Library::seriesMatches($s, $q)));
?>
<h1><?= h($imprint['name']) ?></h1>
<?php require __DIR__ . '/_switch.php' ?>

<form class="filters" method="get" role="search">
  <label>Search series, stories or creators
    <input type="search" name="q" value="<?= h($q) ?>" placeholder="e.g. Strontium Dog" data-filter=".cards > li"
           data-save="/i/<?= h($imprint['code']) ?>/view" data-csrf="<?= h($csrf) ?>" aria-controls="series-list" autocomplete="off">
  </label>
  <label>Sort
    <select name="sort" data-autosubmit>
      <?php foreach (['name' => 'A–Z', 'first' => 'First appearance', 'episodes' => 'Episodes held'] as $v => $l): ?>
        <option value="<?= $v ?>"<?= $sort === $v ? ' selected' : '' ?>><?= $l ?></option>
      <?php endforeach ?>
    </select>
  </label>
  <?php if ($imprint['single_story']): ?><input type="hidden" name="view" value="series"><?php endif ?>
  <button>Show</button>
</form>

<p id="filter-count" aria-live="polite"><?= $shown ?> series</p>
<ul class="cards" id="series-list">
  <?php foreach ($series as $s): ?>
    <li data-search="<?= h(mb_strtolower($s['name'] . ' ' . $s['search'])) ?>" data-series="<?= $s['id'] ?>"
        data-name="<?= h(mb_strtolower($s['name'])) ?>"<?= Library::seriesMatches($s, $q) ? '' : ' hidden' ?>>
      <a href="/series/<?= $s['id'] ?>">
        <?= $s['cover'] ? thumb(['id' => $s['cover']], '') : '<span class="no-cover">No pages yet</span>' ?>
        <strong><?= h($s['name']) ?></strong>
      </a>
      <span><?= $s['arcs'] ?> <?= $s['arcs'] == 1 ? 'story' : 'stories' ?> · <?= $s['episodes'] ?> <?= $s['episodes'] == 1 ? 'episode' : 'episodes' ?><?php if ($s['first_no'] !== null): ?>
        · <?= h(numbers($imprint['number_label'], $s['first_no'], $s['last_no'])) ?><?php endif ?></span>
    </li>
  <?php endforeach ?>
</ul>
<script type="application/json" id="arc-index"><?= json_encode($arcIndex, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<script src="/filter.js?v=<?= filemtime(dirname(__DIR__) . '/public/filter.js') ?>" defer></script>
