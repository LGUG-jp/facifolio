<?php
declare(strict_types=1);
$plan = $v['migrationPlan'] ?? [];
$csv = $v['migrationCsv'] ?? '';
$display = static fn(?array $value, string $type): string => $value === null ? '未入力' : match ($value['value_state']) {
  'unknown' => '不明（状態）', 'none' => 'なし（状態）',
  default => $value['option_id'] === null
    ? '「' . (in_array($type, ['integer', 'number'], true) ? groupDigits($value['value_raw']) : $value['value_raw']) . '」'
    : '選択肢ID ' . $value['option_id'],
};
?>
<a href="/?page=master-settings">分類と追加項目に戻る</a>
<h2>台帳値の移行</h2>
<?php if (!empty($v['migrationSaved'])): ?><p role="status" class="success">台帳値の移行を確定しました。</p><?php endif ?>
<form method="post" action="/?page=master-settings&amp;migration=1" class="fields">
  <?php csrfInput() ?>
  <?php if ($plan): ?>
    <input type="hidden" name="scope" value="<?= html($v['migrationScope']) ?>">
    <input type="hidden" name="key" value="<?= html($v['migrationKey']) ?>">
    <textarea hidden name="csv"><?= html($csv) ?></textarea>
    <h3><?= html($v['migrationScopes'][$v['migrationScope']]) ?>の移行先を確認</h3>
    <p>各IDの左が移行元、右が移行先です。すべての対応と値を確認してください。</p>
    <?php foreach ($plan as $line => $item): $row = $item['row']; ?>
      <section>
        <h4><?= html($line) ?>行目　<?= html($row['name']) ?>（台帳ID <?= html($row['source']) ?> → <?= html($row['id']) ?>）</h4>
        <?php if ($row['type'] !== ''): ?><p><?= html($row['type_name']) ?>（種別ID <?= html($row['source_type']) ?> → <?= html($row['type']) ?>）</p><?php endif ?>
        <p><?= html($row['label']) ?>（項目ID <?= html($row['source_field']) ?> → <?= html($row['field']) ?>、<?= html(MASTER_FIELD_TYPES[$row['datatype']] . ' ' . $row['unit']) ?>）</p>
        <?php if ($row['option'] !== ''): ?><p><?= html($row['option_label']) ?>（選択肢ID <?= html($row['source_option']) ?> → <?= html($row['option']) ?>）</p><?php endif ?>
        <p><?= html($display($item['old'], $row['datatype'])) ?> → <?= $item['new'] === null ? '消去' : html($display($item['new'], $row['datatype'])) ?><?= $item['old'] === $item['new'] ? '（変更なし）' : '' ?></p>
      </section>
    <?php endforeach ?>
    <div class="actions">
      <button name="action" value="apply">対応を確認して一括確定</button>
      <button class="secondary" name="action" value="revise">修正する</button>
      <button class="secondary" name="action" value="cancel">取り消す</button>
    </div>
  <?php else: ?>
    <label for="scope">領域・所管</label>
    <select name="scope" id="scope">
      <?php foreach ($v['migrationScopes'] as $scope => $label): ?>
        <option value="<?= html($scope) ?>"<?= ($v['migrationScope'] ?? '') === $scope ? ' selected' : '' ?>><?= html($label) ?></option>
      <?php endforeach ?>
    </select>
    <div class="actions">
      <button class="secondary" name="action" value="catalog">種別・項目・選択肢の対応表を出力</button>
      <button class="secondary" name="action" value="export">台帳値の移行CSVを出力</button>
    </div>
    <details><summary id="guide">移行CSVの書式ガイド</summary>
      <p>見出しと明細1～50行、UTF-8、256 KiB以内。業務データを含むため、設定の共有には使えません。</p>
      <p>既存の種別、項目、選択肢に値を移します。定義は変更しません。元IDを残し、移行先のID・版・名称・型・単位を対応表と台帳に合わせます。無効な項目の行は参照用です。</p>
      <p>状態は entered（入力済み）、unknown（不明）、none（なし）です。entered の空欄は変更しません。選択式は値を空にして選択肢を指定します。</p>
      <p>任意値の消去は <code>__CLEAR__</code>、文字列として登録するときは <code>'__CLEAR__</code> と入力します。</p>
    </details>
    <label for="csv">移行CSV（見出しと明細）</label>
    <textarea id="csv" name="csv" rows="10" aria-describedby="guide"<?= $error ? ' aria-invalid="true"' : '' ?>><?= html($csv) ?></textarea>
    <div class="actions">
      <button name="action" value="preview">対応と差分を確認</button>
      <a href="/?page=master-settings&amp;migration=1">入力を取り消す</a>
    </div>
  <?php endif ?>
</form>
