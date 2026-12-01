<?php
/** Series / issues switch for an imprint. @var array $imprint @var 'series'|'issues' $view */
use function ComicReader\h;

$code = h($imprint['code']);
?>
<nav class="switch" aria-label="Browse by">
  <a href="/i/<?= $code ?>?view=series"<?= $view === 'series' ? ' aria-current="page"' : '' ?>>Series</a>
  <a href="/i/<?= $code ?>/issues"<?= $view === 'issues' ? ' aria-current="page"' : '' ?>><?= h($imprint['number_label']) ?>s</a>
</nav>
<p class="hint"><?= $view === 'series'
    ? 'Every series and its stories, to read story by story.'
    : 'Every issue as it came out.' ?></p>
