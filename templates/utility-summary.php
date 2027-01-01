<?php
declare(strict_types=1);

$s = $v['utilitySummary'];
$back = '/?page=' . $s['detail'];
$invalid = static fn(string $field): string => $error?->field === $field
  ? ' aria-invalid="true" aria-describedby="condition-error"' : '';
$months = ['' => '表示しない'];
foreach (UTILITY_FISCAL_MONTHS as $month) {
  $months[$month] = $month . '月';
}
// 集計前のエラーでは送信済みのキーだけを保つ。名称は再集計で閲覧範囲を照合してから表示する。
if ($error && $error->field !== 'category' && preg_match('/\A(?:id:[1-9][0-9]{0,18}|unknown|confirmed|unset|unread)\z/', $s['category'])) {
  $s['categories'][$s['category']] = '選択済みの種別（再集計時に確認）';
}
$choices = [
  'utility_type' => ['料金種別', UTILITY_TYPES],
  'category' => [$labelDomain . '種別', $s['categories']],
  'month' => ['明細の月', $months],
];
?>
<form method="get" action="/" class="search summary-search" role="search">
  <?php foreach ($s['base'] as $name => $value): ?>
    <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <label class="field">年度（必須）
    <input name="year" id="year" inputmode="numeric" pattern="[0-9]{4}" size="6" required value="<?= html($s['year']) ?>"<?= $invalid('year') ?>>
  </label>
  <?php foreach ($choices as $name => [$label, $options]): ?>
    <label class="field"><?= html($label) ?>
      <select name="<?= html($name) ?>" id="<?= html($name) ?>"<?= $name === 'month' ? '' : ' required' ?><?= $invalid($name) ?>>
        <?php if ($name !== 'month' && !isset($options[$s[$name]])): ?><option value="">選択してください</option><?php endif ?>
        <?php foreach ($options as $key => $text): ?>
          <option value="<?= html($key) ?>"<?= (string) $key === $s[$name] ? ' selected' : '' ?>><?= html($text) ?></option>
        <?php endforeach ?>
      </select>
    </label>
  <?php endforeach ?>
  <button>集計する</button>
  <a href="<?= html($back) ?>">台帳に戻る・所管を変更</a>
</form>
<?php if ($error !== null): ?>
  <p id="condition-error"><?= html($error->getMessage()) ?></p>
  <?php return;
endif;

$years = ['current' => (int) $s['year'], 'previous' => (int) $s['year'] - 1];
$unit = $s['utility_type'] === 'electricity' ? 'kWh' : 'm³';
$context = $s['department'] . ' ／ ' . UTILITY_TYPES[$s['utility_type']] . ' ／ ' . $s['categories'][$s['category']];
$printContext = $labelDomain . 'の光熱費 ／ ' . $years['current'] . '年度 ／ ' . $context;
$query = $s['base'] + ['year' => $s['year'], 'utility_type' => $s['utility_type'], 'category' => $s['category']];
$metrics = ['amount_yen' => '料金（円）', 'usage_amount' => '使用量（' . $unit . '）'];
$number = static fn(string|int|null $value): string => $value === null ? '—' : html(groupDigits($value));
$comparison = $s['period'];
$included = $comparison['months'];
$monthUrl = static fn(int $month): string => '/?' . http_build_query($query + ['month' => $month], '', '&', PHP_QUERY_RFC3986) . '#details';
?>
<section class="utility-summary" data-utility="<?= html($s['utility_type']) ?>">
  <svg class="patterns" width="0" height="0" aria-hidden="true" focusable="false">
    <defs>
      <?php foreach ($metrics as $key => $label): ?>
        <pattern id="previous-<?= html($key) ?>" data-metric="<?= html($key) ?>"
            width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
          <rect width="2" height="6"/>
        </pattern>
      <?php endforeach ?>
    </defs>
  </svg>
  <h2><?= $years['current'] ?>年度 ／ <?= html($context) ?></h2>
  <section id="period" class="summary-period" tabindex="-1">
    <?php if (!$included): ?>
      <h2>前年同期比較</h2>
      <p>この年度には前月までに終了した月がありません。</p>
    <?php else: ?>
      <h2>前年同期比較（4月<?= count($included) > 1 ? '～' . end($included) . '月' : '' ?>の判明分）</h2>
      <?php if (count($included) === 12): ?>
        <p>料金 <?= $number($comparison['delta']['amount_yen']) ?> ／ 使用量 <?= $number($comparison['delta']['usage_amount']) ?></p>
      <?php else: ?>
      <div class="inspection-table" role="region" aria-label="前年同期比較" tabindex="0">
        <table>
          <thead><tr>
            <th scope="col">年度</th>
            <?php foreach ($metrics as $key => $label): ?>
              <th scope="col" class="metric" data-metric="<?= html($key) ?>"><?= html($label) ?></th>
            <?php endforeach ?>
            <th scope="col">検針日未確認</th><th scope="col">明細未入力</th>
          </tr></thead>
          <tbody>
          <?php foreach ($years as $series => $year): ?>
            <tr>
              <th scope="row"><?= $year ?>年度</th>
              <?php foreach ($metrics as $key => $label): ?>
                <td class="metric">
                  <?= $number($comparison[$series][$key]) ?>
                  <?php if ($series === 'current'): ?>
                    <span>（前年同期比 <?= $number($comparison['delta'][$key]) ?>）</span>
                  <?php endif ?>
                </td>
              <?php endforeach ?>
              <?php foreach (['検針日未確認', '明細未入力'] as $reason): ?>
                <td><?= groupDigits($comparison[$series]['reasons'][$reason] ?? 0) ?>件</td>
              <?php endforeach ?>
            </tr>
          <?php endforeach ?>
          </tbody>
        </table>
      </div>
      <?php endif ?>
      <details class="period-help"><summary>対象月の明細と比較方法</summary>
      <div class="period-links">
        <a href="#comparison">月別比較へ</a>
        <span>対象月の明細：</span>
        <?php foreach ($included as $month): ?>
          <a href="<?= html($monthUrl($month)) ?>"><?= $month ?>月</a>
        <?php endforeach ?>
      </div>
      <p>欠測または前年が0のときは増減率なし。「参考」は前年同月比で10%超の増減（丸め前）。</p>
      <p>棒の基準は料金・使用量別に、年度計と月別それぞれの両年度の最大値です。</p>
      </details>
    <?php endif ?>
  </section>
  <div class="summary-charts">
  <?php foreach (['annual' => [0 => $s['totals']], 'monthly' => $s['months']] as $period => $groups):
    $annual = $period === 'annual';
    // 棒の尺度は年度計と月計で分け、月計は両年度の全月で共通にする。
    $maxima = ['amount_yen' => 0, 'usage_amount' => 0];
    foreach ($groups as $pair) {
      foreach ($pair as $row) {
        foreach ($metrics as $key => $label) {
          $maxima[$key] = max($maxima[$key], (float) $row[$key]);
        }
      }
    }
    ?>
    <section class="<?= $period ?>">
    <?php if ($annual): ?>
      <h2>年度計（4月～翌3月の判明分）</h2>
    <?php else: ?>
      <h2 id="comparison" tabindex="-1">前年同月比較</h2>
    <?php endif ?>
    <div class="inspection-table" role="region" aria-label="<?= $annual ? '年度計' : '月別比較' ?>" tabindex="0">
      <table>
        <caption>塗り：<?= $years['current'] ?>年度 ／ 斜線：<?= $years['previous'] ?>年度</caption>
        <colgroup>
          <?php if (!$annual): ?><col class="month-link"><?php endif ?>
          <col class="period"><col span="3">
        </colgroup>
        <thead>
          <tr class="print-context">
            <td colspan="<?= $annual ? 4 : 5 ?>"><b><?= html($printContext) ?></b></td>
          </tr>
          <tr>
            <?php if (!$annual): ?><th scope="col">明細</th><?php endif ?>
            <th scope="col"><?= $annual ? '年度' : '検針年月' ?></th>
            <?php foreach ($metrics as $key => $label): ?>
              <th scope="col" class="metric" data-metric="<?= html($key) ?>"><?= html($label) ?></th>
            <?php endforeach ?>
            <th scope="col">欠測理由・件数</th>
          </tr>
        </thead>
        <?php foreach ($groups as $month => $pair): ?>
          <tbody>
          <?php foreach ($years as $series => $year):
            $row = $pair[$series];
            $ym = $annual ? null : sprintf('%04d-%02d', $year + ($month < 4 ? 1 : 0), $month);
            ?>
            <tr>
              <?php if (!$annual && $series === 'current'): ?>
                <th scope="rowgroup" rowspan="2"><a id="month-<?= $month ?>"<?= (string) $month === $s['month'] ? ' aria-current="true"' : '' ?> href="<?= html($monthUrl($month)) ?>"><?= $month ?>月明細</a></th>
              <?php endif ?>
              <th scope="row"><?= $annual ? $year . '年度' : html($ym) ?></th>
              <?php foreach ($metrics as $key => $label): ?>
                <td class="metric">
                  <span data-<?= $annual ? 'year' : 'ym' ?>="<?= $annual ? $year : html($ym) ?>" data-metric="<?= html($key) ?>"><?= $number($row[$key]) ?></span>
                  <?php if (!$annual && $series === 'current' && in_array($month, $included, true)):
                    $delta = utilityDelta($row, $pair['previous'], $key, $overTen);
                    if ($delta !== null): ?>
                      <span class="month-change"><?= $overTen ? '参考 ' : '' ?><?= $number($delta) ?></span>
                    <?php endif ?>
                  <?php endif ?>
                  <?php if ((float) $row[$key] > 0): ?>
                    <svg data-metric="<?= html($key) ?>" aria-hidden="true" focusable="false">
                      <rect width="<?= (float) $row[$key] / $maxima[$key] * 100 ?>%" height="100%"
                        <?php if ($series === 'previous'): ?>fill="url(#previous-<?= html($key) ?>)" stroke="currentColor"<?php endif ?>/>
                    </svg>
                  <?php endif ?>
                </td>
              <?php endforeach ?>
              <td>
                <?php if (!$row['reasons']): ?>
                  <?= $row['amount_yen'] === null && $row['usage_amount'] === null ? '対象なし' : 'なし' ?>
                <?php else: ?>
                  <?php foreach ($row['reasons'] as $reason => $count): ?>
                    <span class="reason"><?= html($reason) ?> <?= groupDigits($count) ?>件</span>
                  <?php endforeach ?>
                <?php endif ?>
              </td>
            </tr>
          <?php endforeach ?>
          </tbody>
        <?php endforeach ?>
      </table>
    </div>
    <?php if ($annual): ?>
      <div class="heading"><span class="summary-notes">—：値なし ／ 0：登録済みのゼロ</span>
        <?php guideButton('utility-total-guide', '光熱費の集計範囲', '検針日未確認の明細は種別集計の対象外です。使用量が不明でも判明した料金は集計します。') ?>
      </div>
    <?php endif ?>
    </section>
  <?php endforeach ?>
  </div>
  <?php if ($s['month'] !== ''):
    $calendarYear = $years['current'] + ((int) $s['month'] < 4 ? 1 : 0);
    $detailPeriod = $s['reasonFilter'] !== ''
      ? sprintf('%d年%d月・%s %s件', $calendarYear, $s['month'], $s['reasonFilter'], groupDigits(count($s['details'])))
      : sprintf('%d年%d月・%d年%d月の明細', $calendarYear, $s['month'], $calendarYear - 1, $s['month']);
    $sources = ['historical' => '当時の履歴', 'confirmed' => '原資料確認', 'unknown' => '所管または種別が不明', 'estimated' => '最古の履歴から推定']; ?>
    <div class="summary-heading">
      <h2 id="details" tabindex="-1"><?= html($detailPeriod) ?> ／ <?= html($context) ?></h2>
      <?php if ($s['reasonFilter'] !== ''): ?>
        <a href="<?= html($monthUrl((int) $s['month'])) ?>">絞り込みを解除して両年度の明細を表示</a>
      <?php endif ?>
      <a href="#month-<?= html($s['month']) ?>"><?= html($s['month']) ?>月の比較に戻る</a>
      <?php if (!empty($menu['utilityBatch'])):
        $batchUrl = '/?' . http_build_query(['page' => 'utility-batch', 'utility_type' => $s['utility_type'],
          'billing_ym' => sprintf('%04d-%02d', $calendarYear, $s['month'])] + $s['base']); ?>
        <a href="<?= html($batchUrl) ?>" target="_blank" rel="noopener"><?= $calendarYear ?>年<?= html($s['month']) ?>月の一括入力（所管全体・別タブ）</a>
      <?php endif ?>
    </div>
    <?php if (!$s['details']): ?>
      <p><?= $s['reasonFilter'] === '' ? '両年度とも対象なし' : '現在、この条件に該当する契約はありません。' ?></p>
    <?php else: ?>
      <div class="inspection-table" role="region" aria-label="月別明細" tabindex="0">
        <table>
          <colgroup><col class="period"><col span="7"></colgroup>
          <thead>
            <tr class="print-context">
              <td colspan="8"><b><?= html($printContext) ?> ／ <?= html($detailPeriod) ?></b></td>
            </tr>
            <tr>
              <th scope="col">対象年月<br>検針日</th>
              <th scope="col"><?= html($labelDomain) ?>名<br>台帳 ID</th>
              <th scope="col">契約 ID<br>管理主体</th>
              <th scope="col">当時の所管・種別<br>根拠</th>
              <th scope="col">集計区分</th>
              <th scope="col">状態</th>
              <?php foreach ($metrics as $label): ?><th scope="col" class="metric"><?= html($label) ?></th><?php endforeach ?>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($s['details'] as $row):
            $params = [
              'domain' => $s['base']['domain'], 'department_id' => $s['base']['department_id'],
              'id' => $row['facility_id'], 'billing_ym' => $row['billing_ym'], 'utility_type' => $s['utility_type'],
            ];
            $anchor = '#contract-' . $row['contract_id'];
            $action = '契約を確認';
            if ($row['can_enter']) {
              if ($row['reading_date'] === null) {
                $action = '検針日を入力';
              } else {
                $action = '明細を入力';
                $params['contract_key'] = $row['contract_id'];
                $anchor = '#billing';
              }
            }
            $url = '/?page=utility' . ledgerSuffix($params) . $anchor; ?>
            <tr>
              <th scope="row"><?= html($row['billing_ym']) ?><br><?= html($row['reading_date'] ?? '未確認') ?></th>
              <td><?= html($row['facility_name']) ?><br>台帳 ID <?= html($row['facility_id']) ?></td>
              <td>契約 ID <?= html($row['contract_id']) ?><br><?= html($row['manager']) ?><br>
                <a href="<?= html($url) ?>" target="_blank" rel="noopener"><?= $action ?>（別タブ）</a>
              </td>
              <td><?= html($row['department_name_at_event'] ?? '所管不明') ?> ／ <?= html($row['type_name_at_event'] ?? ($row['type_unset_at_event'] ? '種別未設定' : '種別不明')) ?><br>
                <?= html($row['snapshot_source'] === null ? '明細なし' : $sources[$row['snapshot_source']]) ?></td>
              <td><?= html($row['category_label']) ?></td>
              <td><?= html($row['usage_state'] === null ? ($row['reading_date'] === null ? '検針日未確認' : '明細未入力') : UTILITY_STATES[$row['usage_state']]) ?></td>
              <td class="metric"><?= $row['amount_yen'] === null && in_array($row['usage_state'], ['measured', 'unknown'], true) ? '料金未入力' : $number($row['amount_yen']) ?></td>
              <td class="metric"><?= $number($row['usage_amount']) ?></td>
            </tr>
          <?php endforeach ?>
          </tbody>
        </table>
      </div>
    <?php endif ?>
  <?php endif ?>
  <div class="actions">
    <?php if ($s['month'] !== ''): ?><a href="#month-<?= html($s['month']) ?>"><?= html($s['month']) ?>月の比較に戻る</a><?php endif ?>
    <a href="#year">条件を変更</a>
    <a href="<?= html($back) ?>">台帳に戻る</a>
  </div>
</section>
