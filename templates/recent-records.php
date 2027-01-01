<?php
declare(strict_types=1);
if (!$records): ?>
  <p>記録はありません。</p>
<?php else: ?>
  <ol class="recent-records" aria-label="直近の記録（最大3件）">
    <?php foreach ($records as $record): ?>
      <li>
        <time><?= html($record['date']) ?></time>
        <strong><?= html($record['target']) ?></strong>
        <span><?= html($record['summary']) ?></span>
      </li>
    <?php endforeach ?>
  </ol>
<?php endif ?>
