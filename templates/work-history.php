<?php
declare(strict_types=1);

$park = $v['park'];
$departmentId = $v['departmentId'];
$departmentName = $v['department'];
$report = $v['history'];
$filters = $report['filters'];
$fromSummary = array_key_exists('summary', $input);
$scope = ['department_id' => $departmentId, 'q' => $v['q'], 'layout' => $v['layout']] + ($park ? ['id' => $park['id']] : []) + $v['backFilters'];
if ($fromSummary) $scope = workReturnParams($scope, 'q');
$summaryParam = $fromSummary ? ['summary' => $input['summary']] : [];
$history = workReturnQuery(['origin_id' => $park['id'] ?? ''] + array_filter($filters, fn($value) => $value !== '') + $summaryParam);
$staff = $v['role'] === 'staff';
?>
<div class="heading">
  <h2><?= html($departmentName) ?>の作業実績</h2>
  <?php if ($fromSummary): ?>
    <a id="back" href="<?= html(workSummaryReturn($scope, $v['summaryFilters'])) ?>">作業日誌の集計に戻る</a>
  <?php else: ?>
    <a id="back" href="/?page=<?= html($v['detail']) ?>#detail"><?= html($park['name']) ?>（台帳ID <?= $park['id'] ?>）の詳細に戻る</a>
  <?php endif ?>
</div>
<details id="work-search" class="filters"<?= $error || ($input['closed'] ?? '') !== '1' ? ' open' : '' ?>>
  <summary>検索条件（年度は4月から翌年3月まで）</summary>
  <form method="get" role="search" class="search" action="/">
    <input type="hidden" name="page" value="work-history">
    <?php foreach ($scope + $summaryParam as $field => $value): ?>
      <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
    <?php endforeach ?>
    <?php foreach (['year' => '年度（西暦）', 'from' => '開始日', 'to' => '終了日', 'facility_id' => '公園',
        'work_type_id' => '作業種別', 'person_id' => '作業員', 'status' => '作業状態', 'content' => '作業内容（部分一致）'] as $field => $label): ?>
      <label class="field"><?= $label ?>
        <?php if (isset($report['choices'][$field])): ?>
          <select name="<?= $field ?>" id="<?= $field ?>">
            <option value="">すべて</option>
            <?php foreach ($report['choices'][$field] as $key => $name): ?>
              <option value="<?= html($key) ?>"<?= (string) $key === $filters[$field] ? ' selected' : '' ?>><?= html($name) ?></option>
            <?php endforeach ?>
          </select>
        <?php else: ?>
          <input name="<?= $field ?>" id="<?= $field ?>" value="<?= html($filters[$field]) ?>"
            <?php if ($field === 'year'): ?>type="number" min="1000" max="9998"
            <?php elseif ($field === 'content'): ?>type="search" maxlength="100"
            <?php else: ?>type="date"<?php endif ?>
            <?= $error?->field === $field ? 'aria-invalid="true" aria-describedby="work-error"' : '' ?>>
        <?php endif ?>
      </label>
    <?php endforeach ?>
    <button>検索</button>
    <a href="/?page=work-history<?= html(ledgerSuffix($scope + $summaryParam)) ?>">条件を解除</a>
  </form>
</details>
<?php if ($error): ?>
  <strong id="work-error" class="invalid"><?= html($error->getMessage()) ?></strong>
  <?php return; ?>
<?php endif ?>
<div class="heading">
  <h2>検索結果</h2>
  <?php if ($staff && $park && $park['status'] !== 'retired'): ?>
    <a class="button secondary" data-work-entry href="/?page=work-log<?= html(ledgerSuffix($scope + ['history' => $history])) ?>">日誌を登録</a>
  <?php endif ?>
</div>
<div class="search">
  <strong>作業<?= count($report['rows']) ?>件</strong>
  <strong>延べ<?= $report['minutes'] ?>分</strong>
  <strong>時間未入力<?= $report['missing'] ?>件</strong>
  <?php if ($staff && $report['rows']): ?>
    <form method="post" action="/?page=work-history" id="work-export" class="search">
      <?php csrfInput() ?>
      <?php foreach (['department_id' => $departmentId] + ($park ? ['id' => $park['id']] : []) + $summaryParam + $filters as $field => $value): ?>
        <input type="hidden" name="<?= $field ?>" value="<?= html($value) ?>">
      <?php endforeach ?>
      <button class="secondary" name="csv" value="detail">明細CSV</button>
      <button class="secondary" name="csv" value="summary">作業種別ごとの集計CSV</button>
      <span role="status"></span>
    </form>
  <?php endif ?>
</div>
<p>延べ時間は<?= $filters['person_id'] === '' ? '一人当たりの分数と人数の積' : '選んだ作業員一人の分数' ?>を合計します。時間未入力の作業は件数だけに含めます。取消済みと旧版は集計・CSVの対象外です。</p>
<?php if ($report['rows']): ?>
  <?php if ($staff): ?>
    <p>CSVは検索済みの条件で最新の記録を出力します（UTF-8、BOM付き、CRLF）。式として扱われる文字列などには先頭に「'」を付けます。先頭のゼロを保つには表計算ソフトで該当列を文字列として取り込んでください。</p>
  <?php endif ?>
  <div class="inspection-table" role="region" tabindex="0" aria-label="作業種別ごとの集計">
    <table>
      <thead><tr><th>作業種別（同じIDは直近の作業時の名称）</th><th>作業件数</th><th>延べ時間（人・分）</th><th>時間未入力件数</th></tr></thead>
      <tbody>
        <?php foreach ($report['groups'] as $id => $group): ?>
          <tr><th scope="row"><?= html($group['name']) ?>（ID <?= $id ?>）</th><td><?= $group['count'] ?></td>
            <td><?= $group['minutes'] ?></td><td><?= $group['missing'] ?></td></tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </div>
<?php else: ?>
  <p class="empty">条件に合う有効な日誌はありません。</p>
<?php endif ?>
<?php foreach (['rows' => '明細', 'cancelled' => '取消済み'] as $key => $heading):
  if (!$report[$key]) continue;
  ?>
  <h2><?= $heading ?>（<?= count($report[$key]) ?>件）</h2>
  <div class="inspection-table" role="region" tabindex="0" aria-label="<?= $heading ?>">
    <table>
      <thead><tr><th>作業日・日誌ID</th><th><?= $report['equipment'] ? '公園・設備' : '公園' ?></th><th>当時の所管・分類</th><th>作業種別・状態</th>
        <th>作業内容</th><th>作業員</th><th>分／人</th><th>延べ（人・分）</th><th>履歴・操作</th></tr></thead>
      <tbody>
        <?php foreach ($report[$key] as $row): ?>
          <tr>
            <th scope="row"><?= html($row['work_on']) ?><br>ID <?= $row['id'] ?> ／ 版 <?= $row['version'] ?></th>
            <td><?= html($row['facility_name']) ?>（台帳ID <?= $row['facility_id'] ?>）
              <?php if ($report['equipment']): ?><br>
              <?= $row['equipment_id'] ? html($row['equipment_name']) . '（設備ID ' . $row['equipment_id'] . '）' : '公園全体' ?>
              <?php endif ?></td>
            <td><?= html($row['department_name']) ?> ／ <?= html($row['classification']['type_name'] ?? '公園種別不明') ?>
              <?php foreach (['area_name','management_name'] as $name): ?>
                <?php if (isset($row['classification'][$name])): ?> ／ <?= html($row['classification'][$name]) ?><?php endif ?>
              <?php endforeach ?>
              <?php if ($row['equipment_id']): ?> ／ <?= html($row['equipment_type_name'] ?? '設備種別不明') ?><?php endif ?>
              （<?= WORK_SOURCES[$row['snapshot_source']] ?>）
              <?php if ($row['confirmation_reference']): ?>参照番号 <?= html($row['confirmation_reference']) ?><?php endif ?></td>
            <td><?= html($row['work_type_name']) ?>（ID <?= $row['work_type_id'] ?>）<br><?= WORK_STATUSES[$row['status']] ?></td>
            <td><?= nl2br(html($row['content'])) ?></td><td><?= html(workWorkerNames($row['workers'])) ?></td>
            <td><?= html($row['duration_minutes'] ?? '未入力') ?></td>
            <td><?= $key === 'rows' ? html($row['minutes'] ?? '未入力') : '対象外' ?></td>
            <td>
              <?php if ($row['reason'] !== ''): ?>理由　<?= html($row['reason']) ?><?php endif ?>
              <?php if (isset($report['versions'][$row['id']])): ?>
                <details>
                  <summary>旧版</summary>
                  <?php foreach ($report['versions'][$row['id']] as $old): ?>
                    <p>版 <?= html($old['version']) ?> ／ <?= html($old['work_on']) ?> ／ <?= html($old['facility_name']) ?>
                      ／ <?= html($old['equipment_name'] ?? '公園全体') ?> ／ <?= html($old['work_type_name']) ?>
                      ／ <?= WORK_STATUSES[$old['status']] ?> ／ <?= html($old['content']) ?>
                      ／ <?= html(workWorkerNames($old['workers'])) ?> ／ <?= html($old['duration_minutes'] ?? '未入力') ?>（分／人）
                      <?= html($old['reason']) ?></p>
                  <?php endforeach ?>
                </details>
              <?php endif ?>
              <?php if (!empty($row['correct'])): ?>
                <a data-work-entry href="/?page=work-log<?= html(ledgerSuffix(['id' => $row['facility_id']] + $scope + ['log_id' => $row['id'], 'history' => $history])) ?>">訂正・取消</a>
              <?php elseif ($row['version'] === 1): ?>初版<?php endif ?>
            </td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </div>
<?php endforeach ?>
