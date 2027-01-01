<?php
declare(strict_types=1);

$base = ['page' => 'inspection-coverage'] + $v['back'];
$group = $v['group'];
$show = $v['show'];
$statuses = ['' => '撤去済みを含むすべて', 'active' => '稼働中のみ', 'retired' => '撤去済みのみ'];
?>
<div class="heading">
  <h2><?= html($v['department']) ?></h2>
  <a href="/?page=<?= html($v['detail']) ?>">公園台帳に戻る</a>
</div>
<form class="search defaults" role="search" method="get" action="/">
  <?php foreach ($base + compact('group', 'show') as $field => $value): ?>
    <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <?php foreach (['from' => '開始日', 'to' => '終了日'] as $field => $label): ?>
    <label class="field"><?= $label ?><input type="date" id="<?= $field ?>" name="<?= $field ?>"
      value="<?= html($input[$field] ?? '') ?>"<?= $error?->field === $field ? ' aria-invalid="true" aria-describedby="period-error"' : '' ?>></label>
  <?php endforeach ?>
  <?php if ($v['equipment']): ?>
    <label class="field">設備の状態<select name="status">
      <?php foreach ($statuses as $code => $label): ?>
        <option value="<?= $code ?>"<?= $code === $v['status'] ? ' selected' : '' ?>><?= $label ?></option>
      <?php endforeach ?>
    </select></label>
  <?php endif ?>
  <button class="find">集計する</button>
  <a href="/?<?= html(http_build_query($base)) ?>">条件を解除</a>
  <?php if ($error): ?><strong id="period-error" class="invalid"><?= html($error->getMessage()) ?></strong><?php endif ?>
</form>
<?php
if ($error) return;
$period = ['from' => $v['from'], 'to' => $v['to']];
$conditions = $base + $period + ['status' => $v['status']];
$link = static fn(array $filter) => '/?' . http_build_query($conditions + $filter) . '#targets';
?>
<p class="inspection-context">
  <strong><?= $v['from'] || $v['to'] || $v['status'] ? '絞り込み中' : '集計範囲' ?></strong>
  <?= $v['from'] || $v['to'] ? html(($v['from'] ?? '') . ' ～ ' . ($v['to'] ?? '')) : '全期間' ?>
  <?php if ($v['equipment']): ?> ／ 設備は<?= $statuses[$v['status']] ?><?php endif ?>
</p>
<div class="coverage">
  <section class="fields">
    <h2>所管全体の点検率</h2>
    <div class="inspection-table" tabindex="0" role="region" aria-label="区分別の点検率">
      <table>
        <thead><tr><th scope="col">区分</th><th scope="col">点検済み / 対象</th><th scope="col">点検率</th><th scope="col">未点検</th></tr></thead>
        <tbody>
          <?php foreach ($v['groups'] as $key => $label):
            $total = $v['totals'][$key];
            $done = $v['done'][$key]; ?>
            <tr><th scope="row"><?= $label ?></th>
              <?php if (!$total): ?><td colspan="3">対象なし</td>
              <?php else: ?>
                <?php $coverage = html(groupDigits($done)) . ' / ' . html(groupDigits($total));
                $missing = html(groupDigits($total - $done)); ?>
                <td><a href="<?= html($link(['group' => $key, 'show' => 'all'])) ?>" aria-label="<?= $label ?>の点検済み <?= $coverage ?>件、全対象を表示"<?= $group === $key && $show === 'all' ? ' aria-current="true"' : '' ?>><?= $coverage ?>件</a></td>
                <td><?= round(100 * $done / $total, 1) ?>%</td>
                <td><a href="<?= html($link(['group' => $key, 'show' => 'missing'])) ?>" aria-label="<?= $label ?>の未点検 <?= $missing ?>件を表示"<?= $group === $key && $show === 'missing' ? ' aria-current="true"' : '' ?>><?= $missing ?>件</a></td>
              <?php endif ?>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <p>期間内に1回以上点検した対象を数えます。公園全体の分母は所管する全公園です。<?php if ($v['equipment']): ?>設備は台帳の1行を1件と数えます。<?php endif ?></p>
  </section>
  <section class="fields">
    <h2 id="targets" tabindex="-1"><?= $v['groups'][$group] ?>の<?= $show === 'missing' ? '未点検' : '全対象' ?>（<?= html(groupDigits($v['count'])) ?>件）</h2>
    <?php if (!$v['rows']): ?>
      <p class="empty"><?= match (true) {
        $v['offset'] > 0 => 'このページに表示する対象はありません。',
        !$v['totals'][$group] => '対象なし。条件に合う台帳はありません。',
        default => 'この期間の対象はすべて点検済みです。',
      } ?></p>
    <?php else: ?>
      <div class="inspection-table" tabindex="0" role="region" aria-label="点検対象の明細">
        <table>
          <thead><tr><th scope="col">公園</th><th scope="col">対象</th><th scope="col">最新の点検日</th><th scope="col">最新結果</th></tr></thead>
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
        <?php if ($v['rows']): ?><?= html(groupDigits($v['offset'] + 1)) ?>～<?= html(groupDigits($v['offset'] + count($v['rows']))) ?>件目<?php endif ?>
        <?php if ($v['offset'] + 50 < $v['count']): ?><a href="<?= html($link(compact('group','show') + ['start' => $v['offset'] + 51])) ?>">次へ</a><?php endif ?>
      </nav>
    <?php endif ?>
  </section>
</div>
