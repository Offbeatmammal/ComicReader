<?php // Mark read / Mark unread for one story or issue: $markKind (arc|issue), $markId, $markRead (bool)
use function ComicReader\h; ?>
<form method="post" action="/read/mark">
  <?= ComicReader\View::csrfField() ?>
  <input type="hidden" name="kind" value="<?= h($markKind) ?>"><input type="hidden" name="id" value="<?= (int) $markId ?>">
  <input type="hidden" name="done" value="<?= $markRead ? '0' : '1' ?>">
  <input type="hidden" name="return" value="<?= h($_SERVER['REQUEST_URI'] ?? '/') ?>">
  <button type="submit" class="link"><?= $markRead ? 'Mark unread' : 'Mark read' ?></button>
</form>
