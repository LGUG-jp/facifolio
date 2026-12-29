<?php
declare(strict_types=1);

$base = ['page' => 'inspection-coverage'] + $v['back'];
$group = $v['group'];
$show = $v['show'];
?>
<div class="heading">
  <h2><?= html($v['department']) ?></h2>
  <a href="/?page=<?= html($v['detail']) ?>">公園台帳に戻る</a>
</div>
<p>期間内に1回以上点検した対象を数えます。日付の指定がない場合は全期間です。公園全体は所管する全公園が対象です。</p>
<form class="search" role="search" method="get" action="/">
  <?php foreach ($base + compact('group', 'show') as $field => $value): ?>
    <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <?php foreach (['from' => '開始日', 'to' => '終了日'] as $field => $label): ?>
    <label class="field"><?= $label ?><input type="date" id="<?= $field ?>" name="<?= $field ?>"
      value="<?= html($input[$field] ?? '') ?>"<?= $error?->field === $field ? ' aria-invalid="true" aria-describedby="period-error"' : '' ?>></label>
  <?php endforeach ?>
  <?php if ($error): ?><strong id="period-error" class="invalid"><?= html($error->getMessage()) ?></strong><?php endif ?>
  <?php if ($v['equipment']): ?>
    <label class="field">設備の状態<select name="status">
      <?php foreach (['' => '撤去済みを含むすべて', 'active' => '稼働中のみ', 'retired' => '撤去済みのみ'] as $code => $label): ?>
        <option value="<?= $code ?>"<?= $code === $v['status'] ? ' selected' : '' ?>><?= $label ?></option>
      <?php endforeach ?>
    </select></label>
  <?php endif ?>
  <button>集計する</button>
  <a href="/?<?= html(http_build_query($base)) ?>">条件を解除</a>
</form>
<?php
if ($error) return;
$period = ['from' => $v['from'], 'to' => $v['to']];
$conditions = $base + $period + ['status' => $v['status']];
$link = static fn(array $filter) => '/?' . http_build_query($conditions + $filter) . '#targets';
?>
<div class="inspection-table" tabindex="0" role="region" aria-label="区分別の点検率">
  <table>
    <thead><tr><th>区分</th><th>点検済み / 対象</th><th>点検率</th><th>未点検</th></tr></thead>
    <tbody>
      <?php foreach ($v['groups'] as $key => $label):
        $total = $v['totals'][$key];
        $done = $v['done'][$key]; ?>
        <tr><th scope="row"><?= $label ?></th>
          <?php if (!$total): ?><td colspan="3">対象なし</td>
          <?php else: ?>
            <td><a href="<?= html($link(['group' => $key, 'show' => 'all'])) ?>" aria-label="<?= $label ?>の点検済み <?= $done ?> / <?= $total ?>件、全対象を表示"><?= $done ?> / <?= $total ?>件</a></td>
            <td><?= round(100 * $done / $total, 1) ?>%</td>
            <td><a href="<?= html($link(['group' => $key, 'show' => 'missing'])) ?>" aria-label="<?= $label ?>の未点検 <?= $total - $done ?>件を表示"><?= $total - $done ?>件</a></td>
          <?php endif ?>
        </tr>
      <?php endforeach ?>
    </tbody>
  </table>
</div>
<h2 id="targets" tabindex="-1"><?= $v['groups'][$group] ?>の<?= $show === 'missing' ? '未点検' : '全対象' ?>（<?= $v['count'] ?>件）</h2>
<?php if (!$v['rows']): ?>
  <p class="empty"><?= $v['offset'] ? 'このページに表示する対象はありません。' : '該当する対象はありません。' ?></p>
<?php else: ?>
  <div class="inspection-table" tabindex="0" role="region" aria-label="点検対象の明細">
    <table>
      <thead><tr><th>公園</th><th>対象</th><th>最新の点検日</th><th>最新結果</th></tr></thead>
      <tbody>
        <?php foreach ($v['rows'] as $row):
          $target = $row['equipment_id'];
          $detail = ['page' => 'inspection-history', 'department_id' => $v['unit'], 'id' => $row['park_id'],
            'group' => $group, 'target' => $target ?? 0, 'status' => $target ? $v['status'] : ''] + $period; ?>
          <tr>
            <th scope="row"><?= html($row['park_name']) ?>（台帳ID <?= $row['park_id'] ?>）</th>
            <td><a href="/?<?= html(http_build_query($detail)) ?>"><?= $target
              ? html($row['equipment_name']) . '（設備ID ' . $target . '）' : '公園全体' ?>の点検履歴</a>
              <?= $row['equipment_status'] === 'retired' ? '（撤去済み）' : '' ?></td>
            <?php if ($row['inspected_on'] === null): ?><td colspan="2">未点検</td>
            <?php else: ?><td><?= html($row['inspected_on']) ?></td><td><?= INSPECTION_RESULTS[$row['result_code']] ?></td><?php endif ?>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </div>
<?php endif ?>
<?php if ($v['offset'] || $v['count'] > 50): ?>
  <nav class="actions" aria-label="明細のページ">
    <?php if ($v['offset']): ?><a href="<?= html($link(compact('group','show') + ['start' => $v['rows'] ? max(1, $v['offset'] - 49) : 1])) ?>"><?= $v['rows'] ? '前へ' : '先頭へ' ?></a><?php endif ?>
    <?php if ($v['rows']): ?><?= $v['offset'] + 1 ?>～<?= $v['offset'] + count($v['rows']) ?>件目<?php endif ?>
    <?php if ($v['offset'] + 50 < $v['count']): ?><a href="<?= html($link(compact('group','show') + ['start' => $v['offset'] + 51])) ?>">次へ</a><?php endif ?>
  </nav>
<?php endif ?>
