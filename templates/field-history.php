<?php
declare(strict_types=1);

if (!$fieldHistory) {
  return;
}
?>
<dt>変更履歴</dt>
<dd>
  <details>
    <summary>記録時の分類と追加項目（<?= html(groupDigits(count($fieldHistory))) ?> 件）</summary>
    <?php if ($entity === 'equipment'): ?><p>旧設備の最初の分類は移行時の記録です。</p><?php endif ?>
    <ul>
      <?php foreach ($fieldHistory as $entry): ?>
        <li><?= html((new DateTimeImmutable($entry['recorded_at'], new DateTimeZone('UTC')))
          ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s')) ?>
          <?php if ($entry['field_id'] !== null): ?>
            <?= html($entry['label']) ?>（項目 ID <?= html($entry['field_id']) ?>）
            <?= html(match ($entry['value_state']) {
              'unknown' => '不明', 'none' => 'なし', 'unentered' => '消去',
              default => match ($entry['data_type']) {
                'integer', 'number' => groupDigits($entry['value_raw']) . $entry['unit'],
                default => $entry['option_label'] ?? ($entry['value_raw'] . $entry['unit']),
              },
            }) ?>
          <?php else: ?>
            種別 <?= html(isset($entry['type_id']) ? $entry['type_name'] . '（ID ' . $entry['type_id'] . '）' : '未入力') ?>
            <?php if ($entry['facility_id'] !== null): ?>
              ／ 地域 <?= html(isset($entry['area_id']) ? $entry['area_name'] . '（ID ' . $entry['area_id'] . '）' : '未入力') ?>
              ／ 管理区分 <?= html(isset($entry['management_id']) ? $entry['management_name'] . '（ID ' . $entry['management_id'] . '）' : '未入力') ?>
            <?php endif ?>
          <?php endif ?>
        </li>
      <?php endforeach ?>
    </ul>
  </details>
</dd>
