<?php
declare(strict_types=1);

$delta = static function (?string $value, string $unit = ''): string {
  if ($value === null) return '—';
  $sign = $value[0] === '-' || $value === '0' || $value === '0.0' ? '' : '+';
  return $sign . html(groupDigits($value)) . $unit;
};
?>
<div class="inspection-table" role="region" aria-label="費目別の年度比較" tabindex="0">
  <table class="budget-totals budget-comparison">
    <thead><tr><th scope="col">費目・対象</th><th scope="col">年度</th><th scope="col">変更後予算額（円）</th><th scope="col">実績額（円）</th><th scope="col">実績残（円）</th><th scope="col">執行率</th><th scope="col">警告</th><th scope="col">実績明細</th></tr></thead>
    <?php foreach ($visible as $code => $rows):
      $item = $budget['items'][$code];
      $oldItem = $previous['items'][$code] ?? null;
      $previousByType = array_column($previous['summary'][$code]['rows'] ?? [], null, 'type');
      foreach ($rows as $row):
        $comparison = budgetComparison($row, $item['mode'], $oldItem, $previousByType);
        $diff = $comparison['difference'];
    ?>
      <tbody data-comparison="<?= html($code . ':' . $row['type']) ?>">
        <?php foreach ([$row, $comparison['previous']] as $past => $line):
          $annual = $past ? $previous : $budget;
          $name = $annual['items'][$code]['name'] ?? $item['name'];
        ?>
          <tr<?= $past ? '' : ' class="budget-whole"' ?>>
            <?php if (!$past): ?>
              <th scope="rowgroup" rowspan="3"><?= html($item['name']) ?><?= $item['active'] ? '' : '（無効）' ?>
                <small><?= html($row['label']) ?></small>
                <?php if ($oldItem && $oldItem['name'] !== $item['name']): ?><small>前年：<?= html($oldItem['name']) ?></small><?php endif ?>
              </th>
            <?php endif ?>
            <th scope="row"><?= $annual['year'] ?>年度</th>
            <?php if (!$line): ?>
              <td colspan="6"><?= html($comparison['reason']) ?>のため比較不可</td>
            <?php else: ?>
              <td><?= $budgetAmount($line, $annual['items'][$code]['mode']) ?>
                <?php if (!$row['type']): ?>
                  <small><?= $modes[$annual['items'][$code]['mode']] ?></small>
                  <?php if ($past && $item['mode'] !== $oldItem['mode']): ?><small>方式変更・全体のみ比較</small><?php endif ?>
                <?php elseif ($line['budget'] === null && $annual['items'][$code]['mode'] === 'by_type'): ?>
                  <small>未配分</small>
                <?php endif ?>
              </td>
              <td><?= $money($line['actual']) ?>
                <?php if ($line['missing']): ?><small>未入力 <?= groupDigits($line['missing']) ?>件</small><?php endif ?>
              </td>
              <td><?= $money($line['balance']) ?></td>
              <td><?= $line['rate'] === null ? '—' : html(groupDigits($line['rate'])) . '%' ?></td>
              <td><?php if ($line['warning'] !== ''): ?><strong class="<?= $line['warning'] === '注意' ? 'caution' : 'over' ?>"><?= html($line['warning']) ?></strong><?php endif ?></td>
              <td><?php if ($annual['summary'][$code]['available']):
                $params = $query + ['item' => $code, 'target' => $line['type']];
                if ($past) $params['prior'] = 1;
              ?>
                <a href="<?= html('/?' . http_build_query($params)) ?>#budget-actuals"
                   aria-label="<?= html($annual['year'] . '年度 ' . $name . '・' . $line['label']) ?>の明細">明細</a>
              <?php else: ?>—<?php endif ?></td>
            <?php endif ?>
          </tr>
        <?php endforeach ?>
        <tr>
          <th scope="row">前年差</th>
          <td><?= $delta($diff['budget']) ?></td><td><?= $delta($diff['actual']) ?></td>
          <td><?= $delta($diff['balance']) ?></td><td><?= $delta($diff['rate'], 'ポイント') ?></td>
          <td colspan="2"></td>
        </tr>
      </tbody>
    <?php endforeach; endforeach ?>
  </table>
</div>
