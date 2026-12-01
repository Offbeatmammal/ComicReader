<?php
/** Which imprints an account may see. @var array $imprints @var bool $all @var list<int> $own */
use function ComicReader\h;
?>
<fieldset>
  <legend>Titles they can see</legend>
  <label class="check"><input type="checkbox" name="all_imprints" value="1"<?= $all ? ' checked' : '' ?>> All titles, including ones added later</label>
  <?php foreach ($imprints as $m): ?>
    <label class="check"><input type="checkbox" name="imprints[]" value="<?= $m['id'] ?>"<?= in_array((int) $m['id'], $own, true) ? ' checked' : '' ?>> <?= h($m['name']) ?></label>
  <?php endforeach ?>
  <p class="hint">“All titles” overrides the individual ticks.</p>
</fieldset>
