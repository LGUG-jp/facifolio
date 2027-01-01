<?php
declare(strict_types=1);

$park = $v['park'];
$departmentId = $v['departmentId'];
$departmentName = $v['department'];
$report = $v['history'];
$filters = $report['filters'];
$fromSummary = array_key_exists('summary', $input);
$scope = ['department_id' => $departmentId, 'q' => $v['q'], 'layout' => $v['layout']] + ($park ? ['id' => $park['id']] : []) + $v['backFilters'];
$attachmentScope = ['domain' => 'park', 'target_type' => 'work_log'] + $scope;
if ($fromSummary) $scope = workReturnParams($scope, 'q');
$summaryParam = $fromSummary ? ['summary' => $input['summary']] : [];
$history = workReturnQuery(['origin_id' => $park['id'] ?? ''] + array_filter($filters, fn($value) => $value !== '') + $summaryParam);
$staff = $v['role'] === 'staff';
$base = ['page' => 'work-history'] + $scope + $summaryParam;
$detailLink = static fn(array $override) => '/?' . http_build_query($base + workReturnParams($override + $filters, 'content'));
?>
<div class="heading">
  <h2><?= html($departmentName) ?> ／ <?= $filters['facility_id'] === '' ? '所管の全公園' : html($report['choices']['facility_id'][$filters['facility_id']]) ?>の作業履歴</h2>
  <?php if ($fromSummary): ?>
    <a id="back" href="<?= html(workSummaryReturn($scope, $v['summaryFilters'])) ?>#work-totals">作業日誌の集計に戻る</a>
  <?php else: ?>
    <a id="back" href="/?page=<?= html($v['detail']) ?>#<?= $v['historyAnchor'] ?? 'detail' ?>"><?= html($park['name']) ?>（台帳ID <?= $park['id'] ?>）の詳細に戻る</a>
  <?php endif ?>
</div>
<?php require __DIR__ . '/work-report.php'; if ($error) return; ?>
<div class="heading">
  <?php if ($filters['work_type_id'] !== ''): ?>
    <a href="<?= html($detailLink(['work_type_id' => ''])) ?>#work-totals">他の条件を保って全種別に戻る</a>
  <?php endif ?>
  <?php if ($staff && $park && $park['status'] !== 'retired'): ?>
    <a class="button secondary" data-work-entry href="/?page=work-log<?= html(ledgerSuffix($scope + ['history' => $history])) ?>"><?= html($park['name']) ?>（台帳ID <?= $park['id'] ?>）に日誌を登録</a>
  <?php endif ?>
  <?php if ($staff && $report['rows']): ?>
    <form method="post" action="/?page=work-history" id="work-export" class="search">
      <?php csrfInput() ?>
      <?php foreach (['department_id' => $departmentId] + ($park ? ['id' => $park['id']] : []) + $summaryParam + $filters as $field => $value): ?>
        <input type="hidden" name="<?= $field ?>" value="<?= html($value) ?>">
      <?php endforeach ?>
      <strong>適用中の条件で出力</strong>
      <button class="secondary" name="csv" value="detail">明細CSV（日誌ごと）</button>
      <button class="secondary" name="csv" value="summary">集計CSV（作業種別ごと）</button>
      <span role="status"></span>
    </form>
  <?php endif ?>
</div>
<?php if ($staff && $report['rows']): ?>
  <details class="filters"><summary>CSVの出力時点と取り込み方法</summary>
    <p>出力時点の最新の記録を出力します（UTF-8、BOM付き、CRLF）。式として扱われる文字列などには先頭に「'」を付けます。先頭のゼロを保つには表計算ソフトで該当列を文字列として取り込んでください。</p>
  </details>
<?php endif ?>
<?php foreach (['rows' => '明細', 'cancelled' => '取消済み'] as $key => $heading):
  if (!$report[$key]) continue;
  ?>
  <div class="heading">
    <h2 id="work-<?= $key ?>" tabindex="-1"><?= $heading ?>（<?= html(groupDigits(count($report[$key]))) ?>件） ／ <?= $key === 'rows' ? '集計対象' : '集計・CSV対象外' ?></h2>
    <a href="#work-totals">集計結果へ戻る</a>
  </div>
  <div class="inspection-table work-records" role="region" tabindex="0" aria-label="<?= $heading ?>">
    <table>
      <thead><tr><th scope="col">作業日・日誌ID</th><th scope="col"><?= $report['equipment'] ? '公園・設備' : '公園' ?></th><th scope="col">当時の所管・分類</th><th scope="col">作業種別・状態</th>
        <th scope="col">作業内容</th><th scope="col">作業員</th><th scope="col">分／人</th><th scope="col">延べ（人・分）</th><th scope="col">履歴・操作</th></tr></thead>
      <tbody>
        <?php foreach ($report[$key] as $row): ?>
          <tr>
            <th scope="row"><?= html($row['work_on']) ?><br>ID <?= $row['id'] ?> ／ <?= $key === 'rows' ? '現行版' : '取消済み' ?> <?= $row['version'] ?></th>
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
            <td><?= html(groupDigits($row['duration_minutes'] ?? '未入力')) ?></td>
            <td><?= $key === 'rows' ? html(groupDigits($row['minutes'] ?? '未入力')) : '対象外' ?></td>
            <td>
              <?php if ($row['reason'] !== ''): ?>理由　<?= html($row['reason']) ?><?php endif ?>
              <?php if (isset($report['versions'][$row['id']])): ?>
                <details>
                  <summary>旧版（<?= html(groupDigits(count($report['versions'][$row['id']]))) ?>件・対象外）</summary>
                  <?php foreach ($report['versions'][$row['id']] as $old): ?>
                    <p><strong>旧版 <?= html($old['version']) ?></strong> ／ <?= html($old['work_on']) ?> ／ <?= html($old['facility_name']) ?>
                      ／ <?= html($old['equipment_name'] ?? '公園全体') ?> ／ <?= html($old['work_type_name']) ?>
                      ／ <?= WORK_STATUSES[$old['status']] ?> ／ <?= html($old['content']) ?>
                      ／ <?= html(workWorkerNames($old['workers'])) ?> ／ <?= html(groupDigits($old['duration_minutes'] ?? '未入力')) ?>（分／人）
                      <?= html($old['reason']) ?></p>
                  <?php endforeach ?>
                </details>
              <?php endif ?>
              <?php if ($v['canViewAttachments']): ?>
                <div><a href="/?page=attachments<?= html(ledgerSuffix(['id' => $row['facility_id'], 'target_id' => $row['id']] + $attachmentScope)) ?>">日誌ID <?= html($row['id']) ?>の写真・図面</a></div>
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
