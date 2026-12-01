<?php
/** The one-off message after a form, with Undo when it was an edit. @var array{message: string, undo: ?int} $flash */
use function ComicReader\h;
?>
<div class="notice flash" role="status">
  <span><?= h($flash['message']) ?></span>
  <?php if ($flash['undo']): ?>
    <form method="post" action="/edit/undo">
      <?= ComicReader\View::csrfField() ?>
      <input type="hidden" name="log" value="<?= (int) $flash['undo'] ?>">
      <input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/') ?>">
      <button type="submit">Undo</button>
    </form>
  <?php endif ?>
</div>
