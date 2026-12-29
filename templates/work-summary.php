<?php
declare(strict_types=1);

$report = $v['summary'];
$filters = $report['filters'];
$back = $v['back'];
$base = ['page' => 'work-summary'] + $back;
$activeFilters = array_filter($filters, fn($value) => $value !== '');
$summaryQuery = http_build_query($activeFilters, '', '&', PHP_QUERY_RFC3986);
$detailLink = static fn(array $override = []) => '/?page=work-history'
  . ledgerSuffix($back + array_filter($override + $filters, fn($value) => $value !== '') + ['summary' => $summaryQuery]);
?>
<div class="heading">
  <h2><?= html($v['department']) ?>の作業実績</h2>
  <?php if (count($v['departments']) > 1): ?>
    <form class="scope" method="get" action="/">
      <input type="hidden" name="page" value="work-summary">
      <label for="department_id">所管部署</label>
      <select id="department_id" name="department_id">
        <?php foreach ($v['departments'] as $id => $name): ?>
          <option value="<?= html($id) ?>"<?= $id === $v['departmentId'] ? ' selected' : '' ?>><?= html($name) ?></option>
        <?php endforeach ?>
      </select>
      <button class="secondary">部署を切り替え</button>
    </form>
  <?php endif ?>
  <a id="back-ledger" href="/?page=<?= html($v['detail']) ?>">公園台帳に戻る</a>
</div>
<form method="get" role="search" class="search" action="/">
  <?php foreach ($base as $field => $value): ?>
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
  <button>集計する</button>
  <a href="/?page=work-summary<?= html(ledgerSuffix($back)) ?>">条件を解除</a>
</form>
<?php if ($error): ?>
  <strong id="work-error" class="invalid"><?= html($error->getMessage()) ?></strong>
  <?php return; ?>
<?php endif ?>
<div class="search">
  <strong>作業<?= count($report['rows']) ?>件</strong>
  <strong>延べ<?= $report['minutes'] ?>分</strong>
  <strong>時間未入力<?= $report['missing'] ?>件</strong>
  <a id="open-detail" class="button" href="<?= html($detailLink()) ?>">同じ条件で明細を開く</a>
</div>
<p>延べ時間は<?= $filters['person_id'] === '' ? '一人当たりの分数と人数の積' : '選んだ作業員一人の分数' ?>を合計します。時間未入力の作業は0分扱いにせず件数だけに含めます。取消済みと旧版は集計の対象外です。</p>
<?php if ($report['rows']): ?>
  <div class="inspection-table" role="region" tabindex="0" aria-label="作業種別ごとの集計">
    <table>
      <thead><tr><th>作業種別（同じIDは直近の作業時の名称）</th><th>作業件数</th><th>延べ時間（人・分）</th><th>時間未入力件数</th><th>明細</th></tr></thead>
      <tbody>
        <?php foreach ($report['groups'] as $id => $group): ?>
          <tr>
            <th scope="row"><?= html($group['name']) ?>（ID <?= $id ?>）</th>
            <td><?= $group['count'] ?></td>
            <td><?= $group['minutes'] ?></td>
            <td><?= $group['missing'] ?></td>
            <td><a href="<?= html($detailLink(['work_type_id' => (string) $id])) ?>" aria-label="<?= html($group['name']) ?>（ID <?= $id ?>）の明細を開く">明細を開く</a></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </div>
<?php else: ?>
  <p class="empty">条件に合う有効な日誌はありません。</p>
<?php endif ?>
