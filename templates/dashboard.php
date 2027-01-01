<?php
declare(strict_types=1);

$d = $v['dashboard'];
$year = $d['year'];
$work = $d['work'];
$energy = $d['utilities'];
$base = ['page' => 'dashboard'] + $d['base'];
$hidden = static function (array $values): void {
  foreach ($values as $name => $value) { ?>
    <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
  <?php }
};
$number = static fn(?string $value): string => $value === null ? '—' : html(groupDigits($value));
?>
<form class="search dash-year" action="/" method="get" role="search">
  <?php $hidden($base + $d['compare']) ?>
  <label class="field">対象年度（必須）<input type="number" name="year" min="1000" max="9998" required value="<?= $year ?>"></label>
  <button class="secondary">表示</button>
  <button type="button" class="secondary" id="dash-print" hidden>印刷</button>
</form>
<p class="dash-print"><?= html($menu['department']) ?> ／ <?= $year ?>年度</p>
<section class="dash-priorities" aria-labelledby="priorities">
  <h2 id="priorities">要対応・要確認 <small>所管全体</small></h2>
  <?php if (!$d['actions']): ?>
    <p><?= !$work['links'] && !$energy && !$d['budgets'] ? 'この所管に表示できる集計はありません。' : '表示対象の業務に要確認項目はありません。' ?></p>
  <?php else: ?>
    <?php foreach (array_chunk($d['actions'], 3) as $index => $group): ?>
      <?php if ($index === 1): ?><details><summary>ほかの確認項目（<?= count($d['actions']) - 3 ?>項目）</summary><?php endif ?>
      <div class="dash-actions">
      <?php foreach ($group as $action): ?>
        <div class="dash-action <?= $action['priority'] <= 20 ? 'urgent' : '' ?>">
          <?php if (count($action['months'] ?? []) > 1): ?>
            <details><summary><?= html($action['label']) ?> <strong><?= html($action['value']) ?></strong></summary>
              <?php foreach ($action['months'] as $row): ?>
                <a href="<?= html($row['url']) ?>"><?= $row['month'] ?>月（<?= groupDigits($row['count']) ?>件）</a>
              <?php endforeach ?>
            </details>
          <?php else: ?>
            <a href="<?= html($action['url']) ?>"><?= isset($action['months']) ? $action['months'][0]['month'] . '月 ' : '' ?><?= html($action['label']) ?> <strong><?= html($action['value']) ?></strong></a>
          <?php endif ?>
        </div>
      <?php endforeach ?>
      </div>
    <?php endforeach ?>
    <?php if (count($d['actions']) > 3): ?></details><?php endif ?>
    <?php if ($energy || !empty($menu['inspectionRole'])): ?>
      <small><?= $energy ? '光熱費の入力確認：前月まで' : '' ?> <?= !empty($menu['inspectionRole']) ? '設備判定：全期間の最新記録' : '' ?></small>
    <?php endif ?>
  <?php endif ?>
</section>
<div class="dash-panels">
  <?php if ($d['budgets']):
    $budgetUrl = '/?' . http_build_query(['page' => 'budget'] + $d['links']); ?>
    <section id="finance" tabindex="-1">
      <div class="heading"><h2>予算の執行状況</h2><a href="<?= html($budgetUrl) ?>">簡易予算を開く</a></div>
      <table>
        <thead><tr><th scope="col">費目全体</th><th scope="col">実績残（円）</th><th scope="col">執行率</th><th scope="col">判定</th></tr></thead>
        <tbody>
        <?php $additional = 0;
        foreach ($d['budgets'] as $code => $item):
          $row = $item['row'];
          $forecast = $row['forecast'];
          $outstanding = $forecast && ($forecast['unknown'] || $forecast['planned'] !== '0' || $forecast['unpaid'] !== '0');
          if (str_starts_with($code, 'custom') && (!$outstanding || ++$additional > 2)) continue;
          $status = $row['budget'] === null ? '未設定' : ($row['warning'] ?: ($row['actual'] === null ? '算出外' : ($row['budget'] === '0' ? '0円予算' : '—'))); ?>
          <tr>
            <th scope="row">
              <?php if ($item['available']): ?>
                <a href="<?= html($budgetUrl . ledgerSuffix(['item' => $code, 'target' => 0])) ?>#budget-actuals"><?= html($item['name']) ?></a>
              <?php else: ?><?= html($item['name']) ?>（参照不可）<?php endif ?>
            </th>
            <td><?= $number($row['balance']) ?></td>
            <td><?= $row['rate'] === null ? '—' : $number($row['rate']) . '%' ?></td>
            <td><span class="<?= $status === '超過' ? 'over' : ($status === '注意' ? 'watch' : '') ?>"><?= html($status) ?></span></td>
          </tr>
          <?php if ($outstanding): ?>
            <tr><td colspan="4">
              <?php if ($row['budget'] === null): ?>予算未設定 ／ 未払 <?= $number($forecast['unpaid']) ?>円 ／ 未発注 <?= $forecast['unknown'] ? '不明' : $number($forecast['planned']) . '円' ?>
              <?php else: ?>発注考慮残 <?= $number($forecast['ordered_balance']) ?>円 ／ 執行見込残 <?= $forecast['unknown'] ? '不明（予定額不明）' : $number($forecast['forecast_balance']) . '円' ?><?php endif ?>
            </td></tr>
          <?php endif ?>
        <?php endforeach ?>
      </tbody>
      </table>
      <p>記録当時の所管 ／ 閲覧可能な実績の判明分</p>
      <?php if (array_filter(array_column($d['budgets'], 'note'))): ?>
        <details><summary>集計範囲の注意点</summary>
          <?php foreach ($d['budgets'] as $item): if ($item['note'] !== ''): ?>
            <p><?= html($item['name'] . '：' . $item['note']) ?></p>
          <?php endif; endforeach ?>
        </details>
      <?php endif ?>
      <?php if (count($d['budgets']) > 3): ?><a href="<?= html($budgetUrl) ?>">全<?= count($d['budgets']) ?>費目と種別内訳を見る</a><?php endif ?>
    </section>
  <?php endif ?>
  <?php if ($energy):
    $metric = $energy['metric'];
    $type = $energy['utility_type'];
    $unit = $metric === 'amount_yen' ? '円' : ($type === 'electricity' ? 'kWh' : 'm³');
    $period = $energy['period'];
    $months = $period['months'];
    $summaryUrl = '/?' . http_build_query(['page' => 'utility-summary', 'utility_type' => $type, 'category' => $energy['category']] + $d['links']); ?>
    <section id="energy" tabindex="-1" data-type="<?= html($type) ?>" data-metric="<?= html($metric) ?>">
      <div class="heading"><h2>光熱費の推移</h2><a href="<?= html($summaryUrl) ?>">年度集計を開く</a></div>
      <form method="get" action="/#energy">
        <?php $hidden($base + ['year' => $year]) ?>
        <select name="dash_type" aria-label="料金種別">
          <?php foreach (UTILITY_TYPES as $code => $label): ?><option value="<?= html($code) ?>"<?= $type === $code ? ' selected' : '' ?>><?= html($label) ?></option><?php endforeach ?>
        </select>
        <select name="dash_metric" aria-label="比較指標">
          <option value="amount_yen"<?= $metric === 'amount_yen' ? ' selected' : '' ?>>料金</option>
          <option value="usage_amount"<?= $metric === 'usage_amount' ? ' selected' : '' ?>>使用量</option>
        </select>
        <select name="dash_category" aria-label="<?= html($labelDomain) ?>種別">
          <?php foreach ($energy['categories'] as $code => $label): ?><option value="<?= html($code) ?>"<?= $energy['category'] === $code ? ' selected' : '' ?>><?= html($label) ?></option><?php endforeach ?>
        </select>
        <button class="secondary">比較</button>
      </form>
      <?php if ($energy['invalid']): ?>
        <p role="alert">対象の種別がありません。種別を選び直して比較してください。</p>
      <?php else: ?>
        <div class="dash-total">
          <a href="<?= html($summaryUrl) ?>">年度計（判明分） <strong><?= $number($energy['totals']['current'][$metric]) ?> <?= $unit ?></strong></a>
          <?php if ($months): ?><a href="<?= html($summaryUrl) ?>#period">前年同期比（4月～<?= end($months) ?>月） <?= $number($period['delta'][$metric]) ?></a><?php endif ?>
        </div>
        <?php $max = 0;
        foreach ($energy['months'] as $pair) $max = max($max, (float) $pair['current'][$metric], (float) $pair['previous'][$metric]); ?>
        <p class="dash-print"><?= html(UTILITY_TYPES[$type] . ' ／ ' . $energy['categories'][$energy['category']] . ' ／ ' . $unit) ?></p>
        <div class="dash-chart">
          <?php foreach ($energy['months'] as $month => $pair):
            $values = [];
            foreach (['current', 'previous'] as $series) $values[] = $pair[$series][$metric] ?? '—';
            $caption = $month . '月：当年度 ' . groupDigits($values[0]) . ' ／ 前年度 ' . groupDigits($values[1]) . ' ' . $unit; ?>
            <a href="<?= html($summaryUrl . '&month=' . $month) ?>#details" aria-label="<?= html($caption) ?>" title="<?= html($caption) ?>">
              <svg viewBox="0 0 30 70" aria-hidden="true" focusable="false">
                <?php foreach ($values as $i => $value):
                  $x = $i * 15 + 2;
                  if ($value === '—' || $value === '0'): ?>
                    <text x="<?= $x ?>" y="66"><?= $value ?></text>
                  <?php else: $height = max(1, (float) $value / $max * 66); ?>
                    <rect x="<?= $x ?>" y="<?= 68 - $height ?>" width="11" height="<?= $height ?>" class="<?= $i ? 'previous' : 'current' ?>"/>
                  <?php endif; endforeach ?>
              </svg>
              <?= $month ?>月
            </a>
          <?php endforeach ?>
        </div>
        <p>現所管 ／ 左：当年度　右：前年度（<?= $unit ?>）　—：値なし</p>
        <details><summary>月別の数値と欠測理由</summary>
          <table><thead><tr><th scope="col">月</th><th scope="col">当年度</th><th scope="col">前年度</th><th scope="col">当年度の内訳</th></tr></thead><tbody>
          <?php foreach ($energy['months'] as $month => $pair): ?>
            <tr><th scope="row"><a href="<?= html($summaryUrl . '&month=' . $month) ?>#details"><?= $month ?>月</a></th>
              <td><?= $number($pair['current'][$metric]) ?></td><td><?= $number($pair['previous'][$metric]) ?></td>
              <td><?php foreach ($pair['current']['reasons'] as $reason => $count): ?><?= html($reason) ?> <?= groupDigits($count) ?>件 <?php endforeach ?></td></tr>
          <?php endforeach ?>
          </tbody></table>
        </details>
      <?php endif ?>
    </section>
  <?php endif ?>
</div>
<?php require __DIR__ . '/dashboard-work.php' ?>
