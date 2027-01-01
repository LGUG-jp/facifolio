<?php
declare(strict_types=1);

$fieldHistory = $v['fieldHistory'][$entity][$row['id']] ?? [];
foreach ($v['fieldValues'][$entity === 'facility' ? 0 : $row['id']] ?? [] as $item):
  $display = match ($item['value_state']) {
    'unknown' => '不明',
    'none' => 'なし',
    'entered' => match ($item['data_type']) {
      'boolean' => $item['value_raw'] === 'true' ? 'はい' : 'いいえ',
      'integer', 'number' => groupDigits($item['value_raw']) . $item['unit'],
      'select' => $item['option_label'] . ($item['option_active'] ? '' : '（無効）'),
      default => $item['value_raw'] . $item['unit'],
    },
  };
  ?>
  <dt><?= html($item['label']) ?> <small>項目ID <?= html($item['id']) ?></small>
    <?php if (!$item['is_active']): ?>（無効）<?php endif ?>
    <?php if ($item['target_type_id'] !== null && $item['target_type_id'] !== $row['type_master_id']): ?>（旧種別）<?php endif ?>
  </dt>
  <dd><?= html($display) ?></dd>
<?php endforeach ?>
<?php require __DIR__ . '/field-history.php' ?>
