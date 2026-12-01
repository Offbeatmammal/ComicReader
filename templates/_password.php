<?php
/**
 * New password + repeat, with the rules list public/password.js turns from red to green as each is met, and a
 * submit button that waits until all are. The server checks the same rules (Password::unmet()).
 * @var string $label  the first field's label @var string $button  the submit button's text
 */
use ComicReader\Password;
use function ComicReader\h;
?>
<label>
  <?= h($label) ?>
  <input type="password" name="password" autocomplete="new-password" minlength="<?= Password::MIN_LENGTH ?>" required
         aria-describedby="pw-rules">
</label>
<label>
  Type it again
  <input type="password" name="password2" autocomplete="new-password" minlength="<?= Password::MIN_LENGTH ?>" required>
</label>
<ul class="pw-rules" id="pw-rules" data-min="<?= Password::MIN_LENGTH ?>" data-symbols="<?= h(Password::SYMBOLS) ?>">
  <?php foreach (Password::RULES + ['match' => 'Both typed the same'] as $rule => $text): ?>
    <li data-rule="<?= $rule ?>"><span class="mark" aria-hidden="true"></span><?= h($text) ?><span class="visually-hidden rule-state"> (not yet)</span></li>
  <?php endforeach ?>
</ul>
<p class="actions">
  <button type="submit"><?= h($button) ?></button>
  <span class="wait-note" aria-live="polite" hidden></span>
</p>
