<?php
declare(strict_types=1);

$budget = $v['budget'];
$config = $budget['admin'];
$year = $budget['year'];
$multiple = !$config && $budget['batch'];
$scopeLabel = '年度 ／ ' . ($budget['domain'] === 'park' ? '公園' : '施設') . ' ／ ' . $budget['department'];
$context = $year . $scopeLabel;
$modes = ['' => '方式未設定'] + BUDGET_MODES;
$actions = ['initial' => '当初', 'adjust' => '増減', 'cancel' => '取消', 'mode' => '方式変更', 'item' => '費目設定'];
$money = static fn(string|int|null $amount): string => $amount === null ? '—' : html(groupDigits($amount));
$budgetAmount = static fn(array $row, string $mode): string => $row['budget'] !== null
  ? $money($row['budget']) : (budgetAlertMatches($row, 'unset', $mode) ? '未設定' : '—');
$base = $budget['base'] + ['year' => $year];
$previous = $budget['previous'] ?? null;
$prior = $budget['prior'] ?? false;
$detailYear = $prior ? $previous : $budget;
$selection = [];
$selectedRow = null;
$alert = $budget['alert'] ?? '';
if (!$config) {
  $counts = $budget['counts'];
  $visible = $budget['visible'];
  $requested = $_GET['item'] ?? null;
  if (is_string($requested) && !empty($detailYear['summary'][$requested]['available'])) {
    foreach ($detailYear['summary'][$requested]['rows'] as $row) {
      if (($_GET['target'] ?? null) !== (string) $row['type']) continue;
      $selection = ['item' => $requested, 'target' => $row['type']];
      if ($prior) $selection['prior'] = 1;
      $selectedRow = $row;
      break;
    }
  }
}
$toggle = $alert === '' ? $base : $base + ['alert' => $alert];
if ($previous) {
  $base['compare'] = 1;
  if ($budget['kind'] !== '') $base['kind'] = $budget['kind'];
} else $toggle['compare'] = 1;
$query = $alert === '' ? $base : $base + ['alert' => $alert];
$latest = '/?' . http_build_query($query + $selection);
$contractTable = static function (array $lines, string $label) use ($money): void {
?>
   <div class="inspection-table budget-contracts" role="region" aria-label="<?= html($label) ?>" tabindex="0">
     <table>
       <thead><tr><th scope="col">案件（別タブ）</th><th scope="col">種別</th><th scope="col">状態</th>
         <th scope="col" class="budget-number">支払済み（円）</th><th scope="col" class="budget-number">発注済み未払（円）</th><th scope="col" class="budget-number">未発注予定（円）</th></tr></thead>
       <tbody>
         <?php foreach ($lines as $line): ?>
           <tr>
             <th scope="row"><a href="<?= html($line['link']) ?>" target="_blank" rel="noopener"><?= html($line['name']) ?></a></th>
             <td><?= html($line['type_name']) ?></td><td><?= html($line['status']) ?></td>
             <td class="budget-number"><?= $money($line['paid']) ?></td>
             <td class="budget-number"><?= $money($line['unpaid']) ?></td>
             <td class="budget-number"><?= $line['planned'] === null ? '不明' : $money($line['planned']) ?></td>
           </tr>
         <?php endforeach ?>
       </tbody>
     </table>
   </div>
<?php
};
?>
<div class="budget">
  <form id="budget-search" method="get" action="/" class="search" role="search">
    <?php foreach ($budget['base'] as $name => $value): ?>
      <?php if ($config && $name === 'department_id'): ?>
        <label class="field">部署<select name="department_id" required>
          <?php foreach ($budget['departments'] as $id => $department): ?>
            <option value="<?= html($id) ?>"<?= $id === $budget['unit'] ? ' selected' : '' ?>><?= html($department) ?></option>
          <?php endforeach ?>
        </select></label>
      <?php else: ?>
        <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
      <?php endif ?>
    <?php endforeach ?>
    <?php if ($alert !== ''): ?><input type="hidden" name="alert" value="<?= html($alert) ?>"><?php endif ?>
    <?php if ($previous): ?><input type="hidden" name="compare" value="1"><?php endif ?>
    <label class="field">対象年度（必須）<input type="number" name="year" min="1000" max="9998" value="<?= $year ?>" required></label>
    <?php if ($previous): ?>
      <label class="field">集計対象<select name="kind">
        <?php foreach ($budget['kinds'] as $id => $label): ?>
          <option value="<?= html($id) ?>"<?= (string) $id === $budget['kind'] ? ' selected' : '' ?>><?= html($label) ?></option>
        <?php endforeach ?>
      </select></label>
    <?php endif ?>
    <button class="secondary">表示</button>
    <?php if (!$config && $year > 1000): ?>
      <a data-budget-toggle href="<?= html('/?' . http_build_query($toggle)) ?>"><?= $previous ? '単年度に戻る' : '前年度と比較' ?></a>
    <?php endif ?>
    <a href="<?= html('/?page=' . $budget['detail']) ?>"><?= $config ? '管理設定に戻る' : '台帳に戻る・所管を変更' ?></a>
    <?php if ($budget['staff']): ?><a href="#budget-editor">予算を入力</a><?php endif ?>
  </form>
  <h2 id="budget-context"><?= html($context) ?></h2>
  <p id="budget-saved" class="success" role="status" tabindex="-1" hidden>保存しました。</p>
  <div id="budget-overview">
  <?php if ($config): ?>
    <?php guideButton('budget-scope-guide', '費目と管理方式の適用範囲',
      '費目名と有効状態は、この年度の全領域・全部署に適用します。',
      '管理方式は表示中の領域・部署だけに適用します。') ?>
    <div class="inspection-table" role="region" aria-label="予算設定" tabindex="0">
      <table><thead><tr><th scope="col">費目</th><th scope="col">実績の集計元</th><th scope="col">状態</th><th scope="col">管理方式</th></tr></thead><tbody>
        <?php foreach ($budget['items'] as $code => $item): ?>
          <tr data-budget-item="<?= html($code) ?>"><th scope="row"><?= html($item['name']) ?></th>
            <td><?= html($code === 'repair' ? '修繕額・工事の支払' : (BUDGET_ITEMS[$code] ?? '費目を指定した委託の支払')) ?></td>
            <td><?= $item['active'] ? '有効' : '無効' ?></td><td><?= $modes[$item['mode']] ?></td></tr>
        <?php endforeach ?>
      </tbody></table>
    </div>
  <?php else: ?>
    <?php if ($previous): ?>
      <div class="heading">
        <h3>年度比較　<?= $year ?>年度と<?= $year - 1 ?>年度（各4月〜翌3月の登録実績）</h3>
        <?php if ($budget['staff'] && $visible): ?>
          <form id="budget-export" method="post" action="/?page=budget-csv&amp;domain=<?= html($budget['domain']) ?>" target="_blank" rel="noopener">
            <?php csrfInput() ?>
            <?php foreach (['department_id' => $budget['unit'], 'year' => $year, 'alert' => $alert, 'kind' => $budget['kind']] as $field => $value): ?>
              <input type="hidden" name="<?= $field ?>" value="<?= html($value) ?>">
            <?php endforeach ?>
            <button class="secondary">比較CSVを出力</button>
            <span role="status"></span>
          </form>
        <?php endif ?>
      </div>
    <?php endif ?>
    <nav class="budget-alerts" aria-label="執行状況の絞り込み">
      <?php foreach (BUDGET_ALERTS as $key => $label): ?>
        <a href="<?= html('/?' . http_build_query($key === '' ? $base : $base + ['alert' => $key])) ?>"<?= $key === $alert ? ' aria-current="page"' : '' ?>>
          <strong><?= html($label) ?></strong>
          <span>全体 <?= groupDigits($counts[$key][0]) ?>件 ／ 内訳 <?= groupDigits($counts[$key][1]) ?>件</span>
        </a>
      <?php endforeach ?>
    </nav>
    <?php if (!$visible): ?>
      <p>該当する予算はありません。<a href="<?= html('/?' . http_build_query(array_diff_key($base, ['kind' => true]))) ?>">すべて表示</a></p>
    <?php elseif ($previous): ?>
      <?php require __DIR__ . '/budget-comparison.php' ?>
    <?php else: ?>
    <div class="inspection-table" role="region" aria-label="費目別の執行状況" tabindex="0">
      <table class="budget-totals">
        <thead><tr><th scope="col">費目・対象</th><th scope="col">変更後予算額（円）</th><th scope="col">実績額（円）</th><th scope="col">実績残（円）</th><th scope="col">執行率</th><th scope="col">警告</th><th scope="col">金額未入力</th><th scope="col">実績明細</th></tr></thead>
        <?php foreach ($visible as $code => $rows): $item = $budget['items'][$code]; $summary = $budget['summary'][$code]; ?>
          <tbody data-budget-item="<?= html($code) ?>">
          <?php foreach ($rows as $row): $whole = $row['type'] === 0; ?>
            <tr data-budget-row="<?= html($code . ':' . $row['type']) ?>" class="<?= $whole ? 'budget-whole' : 'budget-part' ?>">
              <th scope="row">
                <?php if ($whole || $alert !== ''): ?>
                  <?= html($item['name']) ?><?= $item['active'] ? '' : '（無効）' ?>
                <?php endif ?>
                <?php if ($whole): ?>
                  <small><?= $modes[$item['mode']] ?><?= $item['mode'] === 'by_type' ? '・全体' : '' ?></small>
                <?php else: ?>
                  <?= html($row['label']) ?>
                <?php endif ?>
              </th>
              <td><?= $budgetAmount($row, $item['mode']) ?></td>
              <td><?= $money($row['actual']) ?></td><td><?= $money($row['balance']) ?></td>
              <td><?php if ($row['rate'] === null): ?>—<?php else: ?>
                <?= html(groupDigits($row['rate'])) ?>%
                <meter aria-hidden="true" max="100" value="<?= min(100, (float) $row['rate']) ?>"></meter>
              <?php endif ?></td>
              <td><?php if ($row['warning'] !== ''): ?><strong class="<?= $row['warning'] === '注意' ? 'caution' : 'over' ?>"><?= html($row['warning']) ?></strong><?php endif ?></td>
              <td><?= $row['actual'] === null && !$row['missing'] ? '—' : html(groupDigits($row['missing'])) . '件' ?></td>
              <td><?php if ($summary['available']): ?>
                <a href="<?= html('/?' . http_build_query($query + ['item' => $code, 'target' => $row['type']])) ?>#budget-actuals"
                   aria-label="<?= html($item['name'] . '・' . $row['label']) ?>の明細">明細</a>
              <?php else: ?>—<?php endif ?></td>
            </tr>
          <?php endforeach ?>
          </tbody>
        <?php endforeach ?>
      </table>
    </div>
    <?php endif ?>
    <?php
      $showForecast = false;
      if (!$previous) {
        foreach ($visible as $rows) {
          foreach ($rows as $row) {
            if ($row['forecast'] === null) continue;
            $showForecast = true;
            break 2;
          }
        }
      }
      if ($showForecast):
    ?>
       <h3>発注・予定を含めた残額（円）</h3>
       <div class="inspection-table" role="region" aria-label="発注・予定を含めた残額" tabindex="0">
         <table class="budget-totals budget-forecast">
           <thead><tr><th scope="col">費目・対象</th><th scope="col">実績残</th><th scope="col">発注済み未払</th>
             <th scope="col">発注考慮残</th><th scope="col">未発注予定</th><th scope="col">執行見込残</th><th scope="col">明細</th></tr></thead>
           <tbody>
           <?php foreach ($visible as $code => $rows):
             foreach ($rows as $row):
               $forecast = $row['forecast'];
               if ($forecast === null) continue;
               $name = $budget['items'][$code]['name'] . '・' . $row['label'];
           ?>
             <tr data-forecast="<?= html($code . ':' . $row['type']) ?>" class="<?= $row['type'] ? 'budget-part' : 'budget-whole' ?>">
               <th scope="row"><?= html($name) ?></th>
               <td><?= $money($row['balance']) ?><?php if ($row['budget'] === null): ?><small>予算未設定</small><?php endif ?></td>
               <td><?= $money($forecast['unpaid']) ?></td>
               <td><?= $money($forecast['ordered_balance']) ?></td>
               <td><?= $forecast['unknown'] ? '不明 ' . groupDigits($forecast['unknown']) . '件' : $money($forecast['planned']) ?></td>
               <td><?= $forecast['unknown'] && $row['budget'] !== null ? '不明' : $money($forecast['forecast_balance']) ?></td>
               <td><a href="<?= html('/?' . http_build_query($query + ['item' => $code, 'target' => $row['type']])) ?>#budget-actuals"
                      aria-label="<?= html($name) ?>の見込明細">明細</a></td>
             </tr>
           <?php endforeach; endforeach ?>
           </tbody>
         </table>
       </div>
       <p>実績残から未払を引いた額が発注考慮残、さらに未発注予定を引いた額が執行見込残です。警告は実績のみで判定します。</p>
    <?php endif ?>
    <?php foreach ($previous ? [$budget, $previous] : [$budget] as $annual):
       if (!$annual['unmapped']) continue;
     ?>
       <details data-unmapped="<?= $annual['year'] ?>">
         <summary><?= $annual['year'] ?>年度の費目未対応の委託（<?= groupDigits(count($annual['unmapped'])) ?>件・予算集計外）</summary>
         <?php $contractTable($annual['unmapped'], $annual['year'] . '年度の費目未対応の委託') ?>
       </details>
     <?php endforeach ?>
    <?php foreach ($visible as $code => $rows): ?>
      <?php foreach ($previous ? [$budget, $previous] : [$budget] as $annual):
        $note = $annual['summary'][$code]['note'] ?? '';
        if ($note === '') continue;
      ?>
        <p><?= $previous ? $annual['year'] . '年度 ' : '' ?><?= html($annual['items'][$code]['name']) ?>：<?= html($note) ?></p>
      <?php endforeach ?>
    <?php endforeach ?>
    <?php if ($selectedRow):
      $code = $selection['item'];
      $summary = $detailYear['summary'][$code];
      $detailContext = $detailYear['year'] . $scopeLabel;
      $groups = [[], []];
      foreach ($summary['details'] as $line) {
        if (!$selection['target'] || $selection['target'] === $line['type']) $groups[(int) $line['excluded']][] = $line;
      }
    ?>
      <section id="budget-actuals" tabindex="-1" aria-labelledby="budget-actuals-title">
        <h3 id="budget-actuals-title"><?= html($detailContext . ' ／ ' . $detailYear['items'][$code]['name'] . '・' . $selectedRow['label']) ?>の実績明細</h3>
        <p>実績額 <?= $money($selectedRow['actual']) ?>円 ／ 実績残 <?= $money($selectedRow['balance']) ?>円 ／ 執行率 <?= $selectedRow['rate'] === null ? '—' : html(groupDigits($selectedRow['rate'])) . '%' ?>
          <strong><?= html($selectedRow['warning']) ?></strong>
          <?php if (!$prior && !budgetAlertMatches($selectedRow, $alert, $budget['items'][$code]['mode'])): ?>現在は絞り込み条件に該当しません。<?php endif ?>
          <a href="<?= html('/?' . http_build_query($query)) ?>#budget-overview">明細を閉じる</a>
        </p>
        <?php if (!isset($visible[$code]) && $summary['note'] !== ''): ?><p><?= html($summary['note']) ?></p><?php endif ?>
         <?php if ($forecast = $selectedRow['forecast']): ?>
           <section id="budget-forecast-lines" aria-labelledby="budget-forecast-title">
             <h4 id="budget-forecast-title">執行見込の内訳（<?= groupDigits(count($forecast['lines'])) ?>件）</h4>
             <p>発注済み未払 <?= $money($forecast['unpaid']) ?>円 ／ 発注考慮残 <?= $forecast['ordered_balance'] === null ? '—（予算未設定）' : $money($forecast['ordered_balance']) . '円' ?></p>
             <p>未発注予定 <?= $forecast['unknown'] ? '不明 ' . groupDigits($forecast['unknown']) . '件' : $money($forecast['planned']) . '円' ?> ／
               執行見込残 <?= $selectedRow['budget'] === null ? '—（予算未設定）' : ($forecast['unknown'] ? '不明（予定額不明）' : $money($forecast['forecast_balance']) . '円') ?></p>
             <?php if ($forecast['lines']): ?>
               <p>支払済みは実績額に含まれます。複数種別・種別不明の案件は全体だけに含めます。</p>
               <?php $contractTable($forecast['lines'], '執行見込の内訳') ?>
             <?php endif ?>
           </section>
         <?php endif ?>
        <?php foreach ($groups as $excluded => $lines): if ($excluded && !$lines) continue; ?>
          <h4><?= $excluded ? '計上外（当時所管不明）' : '対象明細' ?> <?= groupDigits(count($lines)) ?>件</h4>
          <?php if (!$lines): ?><p>該当する明細はありません。</p><?php else: ?>
            <div class="inspection-table" role="region" aria-label="<?= $excluded ? '計上外' : '対象明細' ?>" tabindex="0">
              <table><thead><tr><th scope="col">対象日・月</th><th scope="col">台帳</th><th scope="col">当時の種別</th><th scope="col" class="budget-number">実績額（円）</th><th scope="col">備考</th><th scope="col">登録内容の確認</th></tr></thead><tbody>
                <?php foreach ($lines as $line): ?>
                  <tr><th scope="row"><?= html($line['date']) ?></th><td><?= html($line['name']) ?></td><td><?= html($line['type_name']) ?></td>
                    <td class="budget-number"><?= $money($line['amount']) ?></td><td><?= html($line['note']) ?></td>
                     <td><?php if ($line['link']): ?><a href="<?= html($line['link']) ?>" target="_blank" rel="noopener"><?= !empty($line['maintenance']) ? '委託' : (!empty($line['project']) ? '工事' : ($code === 'repair' ? '修繕' : '光熱費')) ?>（別タブ）</a><?php else: ?>—<?php endif ?></td></tr>
                <?php endforeach ?>
              </tbody></table>
            </div>
          <?php endif ?>
        <?php endforeach ?>
      </section>
    <?php elseif (isset($_GET['item']) || isset($_GET['target'])): ?>
      <p id="budget-actuals" tabindex="-1">指定の実績明細は表示できません。年度・費目・対象と利用権限を確認してください。</p>
    <?php endif ?>
    <details><summary>実績残と警告の見方</summary>
      <p>実績残 ＝ 変更後予算額 − 閲覧できる有効明細の実績額。「—」は算出対象外です。内訳は全体に含まれます。</p>
      <p>丸め前の執行率で光熱費は 60% 超で注意、全費目は 100% 超で超過です。0 円予算では率を出さず、実績が正なら超過にも数えます。</p>
    </details>
    <details><summary><?= $previous ? $year . '年度の' : '' ?>予算の変更履歴（<?= groupDigits(count($budget['history'])) ?>件）</summary>
      <div class="inspection-table" role="region" aria-label="予算の変更履歴" tabindex="0">
        <table><thead><tr><th scope="col">適用日</th><th scope="col">費目</th><th scope="col">対象</th><th scope="col">操作</th><th scope="col">金額（円）</th><th scope="col">理由</th><th scope="col">登録者</th></tr></thead><tbody>
          <?php foreach ($budget['history'] as $entry): ?>
            <tr><td><?= html($entry['date']) ?></td><td><?= html($budget['items'][$entry['item']]['name']) ?></td>
              <td><?= html($entry['type_name']) ?><?= $entry['type'] ? '（ID ' . html($entry['type']) . '）' : '' ?></td>
              <td><?= $actions[$entry['action']] ?></td><td class="budget-number"><?= $money($entry['amount']) ?></td>
              <td><?= html($entry['reason']) ?></td><td><?= html($entry['user']) ?></td></tr>
          <?php endforeach ?>
        </tbody></table>
      </div>
    </details>
  <?php endif ?>
  </div>
  <?php if ($config || $budget['staff']): ?>
    <h2 id="budget-editor" tabindex="-1"><?= $config ? '設定を変更' : ($previous ? $year . '年度の予算を入力' : '予算を入力') ?></h2>
    <?php if ($config): ?>
      <?php guideButton('budget-mode-guide', '管理方式の設定と変更',
        '新しい費目は「費目設定」で保存してから、管理方式を選びます。',
        '管理方式を変更するには、その費目の登録済み予算をすべて取り消してください。') ?>
    <?php else: ?>
      <details><summary>適用日・貼り付け・キー操作</summary>
        <p>当初額は年度初日付。増減<?= $budget['cancel'] ? '・取消' : '' ?>には年度内の適用日と理由が必要です。</p>
        <p>列順にタブ区切りで貼り付けます。選択欄は表示名、日付は YYYY-MM-DD。<?= $multiple ? '改行で次の行に進み、全行をまとめて保存します。' : '1行ずつ保存します。' ?></p>
        <p>次の欄：Enter または Tab ／ 前の欄：Shift+Tab</p>
      </details>
    <?php endif ?>
    <noscript>入力には JavaScript が必要です。</noscript>
    <div id="budget-notice" class="alert" role="alert" tabindex="-1" hidden></div>
    <form id="budget-form" method="post" action="/?page=<?= $config ? 'budget-config' : 'budget' ?>&amp;domain=<?= html($budget['domain']) ?>"
        data-actor="<?= html($v['user']['id']) ?>" data-latest="<?= html($latest) ?>" autocomplete="off" novalidate>
      <?php csrfInput() ?>
      <input type="hidden" name="key" value="<?= html($budget['key']) ?>">
      <input type="hidden" name="revision" value="<?= html($budget['revision']) ?>">
      <input type="hidden" name="department_id" value="<?= html($budget['unit']) ?>">
      <input type="hidden" name="year" value="<?= $year ?>">
      <template id="budget-template">
        <tr>
          <th scope="row"></th>
          <td><select data-field="action">
            <?php foreach ($config ? ['mode', 'item'] : ($budget['cancel'] ? ['initial', 'adjust', 'cancel'] : ['initial', 'adjust']) as $action): ?>
              <option value="<?= $action ?>"><?= $actions[$action] ?></option>
            <?php endforeach ?>
          </select></td>
          <td><select data-field="item"><option value="">選択</option>
            <?php foreach ($budget['items'] as $code => $item): ?>
              <option value="<?= html($code) ?>" data-active="<?= (int)$item['active'] ?>" data-mode="<?= html($item['mode']) ?>"
                <?php if (!$config): ?>data-amounts="<?= html(json_encode($item['amounts'], JSON_THROW_ON_ERROR)) ?>"
                  data-ids="<?= html(json_encode($budget['budgetIds'][$code] ?? [], JSON_THROW_ON_ERROR)) ?>"
                  data-retired="<?= html(json_encode(array_intersect_key($budget['retiredTypes'], $item['amounts']), JSON_THROW_ON_ERROR)) ?>"<?php endif ?>><?= html($item['name']) ?></option>
            <?php endforeach ?>
          </select></td>
          <?php if ($config): ?>
            <td><select data-field="mode"><?php foreach ($modes as $mode => $label): ?><option value="<?= $mode ?>"><?= $label ?></option><?php endforeach ?></select></td>
            <td><input data-field="name"></td>
            <td><select data-field="active"><option value="1">有効</option><option value="0">無効</option></select></td>
          <?php else: ?>
            <td><select data-field="type"><option value="">選択</option><option value="0">部署一括</option>
              <?php foreach ($budget['types'] as $id => $name): ?><option value="<?= html($id) ?>"><?= html($name) ?></option><?php endforeach ?>
            </select></td>
            <td><input data-field="amount" size="16"></td>
            <td><input data-field="date" type="date" min="<?= $year ?>-04-01" max="<?= $year + 1 ?>-03-31"></td>
            <td><input data-field="reason" size="20"></td>
            <?php if ($multiple): ?><td><button class="secondary" type="button" data-copy>複製</button><button class="secondary" type="button" data-remove>除く</button></td><?php endif ?>
          <?php endif ?>
        </tr>
      </template>
      <?php if (!$config): ?>
        <label class="field">操作列から貼り付け（<?= $multiple ? '末尾に追加・最大50行' : '入力行を置換' ?>）
          <input id="budget-paste" placeholder="ここで Ctrl+V">
        </label>
      <?php endif ?>
      <small>入力できる欄はすべて必須</small>
      <div class="inspection-table" role="region" aria-label="入力表" tabindex="0">
        <table id="budget-grid"><thead><tr><th scope="col">行</th><th scope="col">操作</th><th scope="col">費目</th>
          <?php if ($config): ?><th scope="col">管理方式</th><th scope="col">費目名</th><th scope="col">状態</th>
          <?php else: ?><th scope="col">対象</th><th scope="col">当初額・増減額（円）</th><th scope="col">適用日</th><th scope="col">理由</th><?php if ($multiple): ?><th scope="col">入力行</th><?php endif ?><?php endif ?>
        </tr></thead><tbody></tbody></table>
      </div>
      <div class="actions">
        <?php if ($multiple): ?><button type="button" class="secondary" id="budget-add">行を追加</button><?php endif ?>
        <button id="budget-check" disabled>入力内容を確認</button>
      </div>
    </form>
    <dialog class="sheet" id="budget-review" aria-labelledby="budget-title">
      <h2 id="budget-title">保存内容の確認</h2><p><?= html($context) ?></p>
      <ol></ol><div class="actions"><button class="secondary" autofocus>入力に戻る</button><button id="budget-submit">保存する</button></div>
    </dialog>
  <?php else: ?><p>閲覧のみです。予算の入力には担当権限が必要です。</p><?php endif ?>
</div>
