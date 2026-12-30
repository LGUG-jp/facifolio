<?php
declare(strict_types=1);

$report = $v['summary'];
$filters = $report['filters'];
$back = workReturnParams($v['back'], 'q');
$base = ['page' => 'work-summary'] + $back;
$activeFilters = array_filter($filters, fn($value) => $value !== '');
$summaryQuery = workReturnQuery($activeFilters);
$detailLink = static fn(array $override = []) => '/?page=work-history'
  . ledgerSuffix($back + workReturnParams($override + $activeFilters, 'content') + ['summary' => $summaryQuery]);
?>
<div class="heading">
  <h2><?= html($v['department']) ?> ／ 所管の作業実績</h2>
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
<?php require __DIR__ . '/work-report.php' ?>
