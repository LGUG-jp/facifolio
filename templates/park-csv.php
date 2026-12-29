<?php
declare(strict_types=1);

$unit = $v['csvUnit'];
$preview = isset($v['plan']);
$display = static function (?array $value, array $definition): string {
  if (!$value) return '未入力';
  return match ($value['value_state']) {
    'unknown' => '不明（状態）',
    'none' => 'なし（状態）',
    'entered' => $value['option_id'] !== null
      ? $definition['options'][$value['option_id']]['label'] . '（選択肢ID ' . $value['option_id'] . '）'
      : '「' . $value['value_raw'] . '」' . $definition['unit'],
  };
};
?>
<a href="/?page=<?= html($v['detail']) ?>"><?= html($unit['name']) ?>の公園台帳に戻る</a>
<?php if (isset($v['csvSaved'])): ?>
  <p class="success" role="status"><?= html($v['csvSaved']) ?>件の更新を受け付けました。</p>
  <a href="/?page=park-csv<?= html(ledgerSuffix($v['back'])) ?>">別のCSVを取り込む</a>
<?php else: ?>
<form class="fields" action="/?page=park-csv" method="post">
  <?php csrfInput() ?>
  <?php foreach ($v['back'] as $field => $value): ?>
    <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <?php if ($preview): ?>
    <h2>更新内容の確認</h2>
    <p><?= html($unit['name']) ?>の既存の公園<?= count($v['plan']) ?>件のうち、<?= count(array_filter(array_column($v['plan'], 'changes'))) ?>件を更新します。まだ保存していません。</p>
    <?php foreach ($v['plan'] as $line => $item): ?>
      <section>
        <h3><?= html($line) ?>行目　<?= html($item['name']) ?></h3>
        <p>台帳ID <?= html($item['id']) ?> ／ 管理番号 <?= html($item['number']) ?> ／ 版 <?= html($item['version']) ?></p>
        <?php if ($item['missing']): ?><p class="alert">必須項目が未入力のままです。<?= html(implode('、', $item['missing'])) ?></p><?php endif ?>
        <?php if (!$item['changes']): ?><p>変更なし</p><?php endif ?>
        <dl>
          <?php foreach ($item['changes'] as $id => $after):
            $d = $v['definitions'][$id]; ?>
            <dt><?= html($d['label']) ?>（項目ID <?= html($id) ?>）</dt>
            <dd>現在　<?= html($display($item['before'][$id] ?? null, $d)) ?></dd>
            <dd><strong>更新後　<?= $after === null ? '消去' : html($display($after, $d)) ?></strong></dd>
          <?php endforeach ?>
        </dl>
      </section>
    <?php endforeach ?>
    <input type="hidden" name="key" value="<?= html($v['key']) ?>">
    <input type="hidden" name="csv" value="<?= html($v['csv']) ?>">
    <input type="hidden" name="revision" value="<?= html($v['revision']) ?>">
    <?php foreach ($v['mapping'] as $header => $key): ?>
      <input type="hidden" name="column_<?= hash('sha256', (string) $header) ?>" value="<?= html($key) ?>">
    <?php endforeach ?>
    <?php if ($v['remember']): ?>
      <input type="hidden" name="remember" value="1">
      <p>この部署で自分が使う列の対応も上書き保存します。</p>
    <?php endif ?>
    <div class="actions">
      <button type="submit" name="action" value="edit" class="secondary">入力を修正</button>
      <button type="submit" name="action" value="cancel" class="secondary">取り消す</button>
      <button type="submit" name="action" value="save">更新を確定</button>
    </div>
  <?php else: ?>
    <?php if ($error): ?><p>今回の入力は保存していません。<a href="/?page=parks&amp;department_id=<?= html($unit['id']) ?>" target="_blank" rel="noopener">最新の台帳を別タブで確認</a></p><?php endif ?>
    <p><?= html($unit['name']) ?>の既存の公園が対象です。台帳ID、出力時の版、管理番号、公園名の4列で照合し、追加項目だけを変更します。</p>
    <p>公園種別ごとに、UTF-8のカンマ区切りで見出しと1～50件のデータを指定します。最大50列、256 KiBです。管理番号の先頭のゼロを残してください。</p>
    <p>空欄は変更しません。消去は <code>__CLEAR__</code>、同じ文字列を値として入れるときは <code>'__CLEAR__</code> と入力します。選択項目は選択肢IDを使います。</p>
    <?php if (!isset($v['mapping'])): ?>
      <label hidden>CSVファイルを読み込む <input id="csv-file" type="file" accept=".csv,text/csv"></label>
      <p id="csv-message" role="status"></p>
    <?php endif ?>
    <label class="field" for="csv"><?= isset($v['mapping']) ? 'CSVの内容を修正' : 'CSVの内容（直接入力可）' ?></label>
    <textarea name="csv" id="csv" rows="8" spellcheck="false"<?= $error?->field === 'csv' ? ' aria-invalid="true"' : '' ?>><?= html($v['csv'] ?? '') ?></textarea>
    <button name="action" value="columns"<?= isset($v['mapping']) ? ' class="secondary"' : '' ?>><?= isset($v['mapping']) ? '見出しを読み直す' : '列の対応を確認' ?></button>
    <?php if (isset($v['mapping'])):
      $options = PARK_CSV_KEYS;
      foreach ($v['definitions'] as $id => $d) {
        $options["field_$id"] = $d['label'] . '（項目ID ' . $id . '・' . MASTER_FIELD_TYPES[$d['data_type']] . '）';
      } ?>
      <h2 id="columns" tabindex="-1">列の対応</h2>
      <p>見出しごとに取込先を選びます。見出しを変更したときは読み直してください。</p>
      <input type="hidden" name="revision" value="<?= html($v['revision']) ?>">
      <?php foreach ($v['mapping'] as $header => $selected): ?>
        <label class="field"><?= html($header) ?>
          <select name="column_<?= hash('sha256', (string) $header) ?>">
            <option value=""><?= $selected !== '' && !isset($options[$selected]) ? '利用できない項目です。選び直してください' : '取込先を選択' ?></option>
            <?php foreach ($options as $key => $label): ?>
              <option value="<?= html($key) ?>"<?= $selected === $key ? ' selected' : '' ?>><?= html($label) ?></option>
            <?php endforeach ?>
          </select>
        </label>
      <?php endforeach ?>
      <label><input type="checkbox" name="remember" value="1"<?= $v['remember'] ? ' checked' : '' ?>> 確定時にこの部署で自分が使う列の対応を上書き保存する</label>
      <button name="action" value="preview">変更前と変更後を確認</button>
    <?php endif ?>
  <?php endif ?>
</form>
<?php endif ?>
