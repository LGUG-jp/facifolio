<?php
declare(strict_types=1);

$kind = $v['historyKind'];
$preview = $v['historyPreview'] ?? null;
$saved = $v['savedHistory'] ?? null;
$route = '/?page=history-import' . ledgerSuffix(['domain' => $domain, 'kind' => $kind] + $v['back']);
?>
<div class="csv-progress">
  <strong><?= html($v['csvUnit']['name']) ?> ／ <?= html($labelDomain) ?></strong>
  <a href="/?page=<?= html($v['detail']) ?>">台帳に戻る</a>
</div>
<?php if ($saved): ?>
  <p class="success" id="csv-saved" tabindex="-1" role="status"><?= !empty($saved['replay']) ? '受付済みの結果です。' : '' ?>移行 <?= html(groupDigits($saved['inserted'])) ?>件、移行済み（加算なし） <?= html(groupDigits($saved['skipped'])) ?>件。</p>
  <a href="<?= html($route) ?>">別のCSVを取り込む</a>
<?php else: ?>
<form method="post" action="<?= html($route) ?>" class="fields csv-form">
  <?php csrfInput() ?>
  <?php if ($preview): ?>
    <input type="hidden" name="key" value="<?= html($v['key']) ?>">
    <input type="hidden" name="csv" value="<?= html($v['csv']) ?>">
    <p>台帳、日付、操作と明細を照合してください。確定後は一括で元に戻せません。</p>
    <div class="csv-table" tabindex="0" role="region" aria-label="移行内容">
      <table>
        <thead><tr><th scope="col">行・移行元履歴ID</th><th scope="col">台帳ID・名称</th><th scope="col">版・操作</th><th scope="col">照合結果</th><th scope="col">移行元の明細</th></tr></thead>
        <tbody>
        <?php foreach ($preview['rows'] as $number => $row): $item = $preview['plan'][$number]; ?>
          <tr><th scope="row"><?= html($number) ?>行目 ／ <?= html($row['source_id']) ?></th>
            <td><?= html($row['facility_id']) ?> ／ <?= html($item['name']) ?></td>
            <td><?= html($row['version']) ?> ／ <?= html($row['operation']) ?></td>
            <td><?= html($item['summary']) ?></td>
            <td><?php foreach (array_diff_key($row, HISTORY_BASE_COLUMNS) as $field => $value): ?>
              <?php if ($value !== ''): ?><?= html($v['columns'][$field]) ?>：<?= html(match ($field) {
                'amount_yen', 'usage_amount', 'minutes', 'duration_minutes' => groupDigits($value),
                default => $value,
              }) ?><br><?php endif ?>
            <?php endforeach ?></td></tr>
        <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <div class="actions">
      <button name="action" value="save">移行を確定</button>
      <button class="secondary" name="action" value="edit">入力に戻る</button>
      <button class="secondary" name="action" value="cancel">全件取り消す</button>
    </div>
  <?php else: ?>
    <details><summary>CSVの書式ガイド</summary>
    <p>見出しと明細1～50行、UTF-8、256 KiB以内。</p>
    <p>同じ移行元履歴ID・版の再取込は加算しません。同じ版に異なる内容があると全件を中止します。</p>
    <?php if ($kind === 'repair'): ?>
      <p>版1の「登録」から順に入力します。「訂正」は全項目と変更理由、「取消」は共通4列と変更理由だけを入力します。</p>
    <?php else: ?>
      <p>有効な最新行のみ、正の整数の版と操作「登録」で入力します。当時情報の根拠から末尾の4列はまとめて省略できます。履歴が不足すると不明になります。</p>
      <?php if ($kind === 'work_log'): ?><p>1作業1行。作業員IDは | で区切り、状態は done、ongoing、needed のいずれかです。</p>
      <?php elseif ($kind === 'utility'): ?><p>料金種別は electricity または water、対象月は YYYY-MM、使用量状態は measured、unknown、no_bill のいずれかです。</p>
      <?php else: ?><p>結果は <?= html(implode('、', array_keys(INSPECTION_RESULTS))) ?> のいずれかです。</p><?php endif ?>
    <?php endif ?>
    <label for="headers">見出し（コピー用）</label>
    <textarea readonly id="headers" rows="3"><?= html(implode(',', $v['columns'])) ?></textarea>
    </details>
    <label for="csv">移行CSV（見出しと明細）</label>
    <textarea name="csv" id="csv" rows="8" spellcheck="false"<?= $error?->field === 'csv' ? ' aria-invalid="true"' : '' ?>><?= html($v['csv'] ?? '') ?></textarea>
    <div class="actions"><button name="action" value="preview">移行内容を確認</button></div>
  <?php endif ?>
</form>
<?php endif ?>
