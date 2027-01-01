<?php
declare(strict_types=1);
?>
<?php if ($work['links']): ?>
  <div class="dash-links">
    <?php foreach ($work['links'] as $link): ?>
      <a href="<?= html($link['url']) ?>"><?= html($link['label']) ?> <strong><?= html($link['value']) ?></strong></a>
    <?php endforeach ?>
  </div>
<?php endif ?>
