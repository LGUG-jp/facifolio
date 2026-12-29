<?php
declare(strict_types=1);

$unit = $v['csvUnit'];
$create = $v['csvCreate'];
$fixed = $create ? ledgerImportKeys($domain) : PARK_CSV_KEYS;
$operation = $create ? '新規登録' : '更新';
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
<a href="/?page=<?= html($v['detail']) ?>"><?= html($unit['name']) ?>の<?= html($labelDomain) ?>台帳に戻る</a>
<?php if (isset($v['csvSaved'])): ?>
  <p class="success" role="status" id="csv-saved" tabindex="-1"><?= html($v['csvSaved']) ?>件の<?= $operation ?>を受け付けました。</p>
  <?php if ($create): ?>
    <a href="/?page=<?= $listPage ?>&amp;department_id=<?= html($unit['id']) ?>#results">この部署の<?= html($labelDomain) ?>を絞り込みなしで確認</a>
  <?php endif ?>
  <a href="/?page=<?= $domain ?>-csv<?= html(ledgerSuffix($v['back'])) ?>">別のCSVを取り込む</a>
<?php else: ?>
<form class="fields" action="/?page=<?= $domain ?>-csv" method="post">
  <?php csrfInput() ?>
  <?php foreach ($v['back'] as $field => $value): ?>
    <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <?php if ($domain === 'facility'): ?>
    <?php if ($preview): ?>
      <input type="hidden" name="import_type" value="<?= html($v['importType'] ?? '') ?>">
    <?php else: ?>
      <label for="import_type">今回登録する施設種別</label>
      <select id="import_type" name="import_type">
        <?php if ($error?->field === 'import_type' && isset($v['importType'])): ?>
          <option value="<?= html($v['importType']) ?>" selected>利用できない種別（ID <?= html($v['importType']) ?>）</option>
        <?php endif ?>
        <option value="">未設定</option>
        <?php foreach ($v['importTypes'] as $id => $type): ?>
          <option value="<?= $id ?>"<?= $id === ($v['importType'] ?? null) ? ' selected' : '' ?>><?= html($type['name']) ?>（ID <?= $id ?>）</option>
        <?php endforeach ?>
      </select>
      <p>全行にこの種別を使います。施設種別IDの列がある場合は全行を選択と一致させてください。種別を変えたら見出しを読み直してください。</p>
      <?php if (isset($v['mapping'])): ?>
        <input type="hidden" name="mapping_type" value="<?= html($v['importType'] ?? '') ?>">
      <?php endif ?>
    <?php endif ?>
  <?php endif ?>
  <?php if ($preview): ?>
    <h2><?= $operation ?>内容の確認</h2>
    <?php if ($create): ?>
      <p><?= html($unit['name']) ?>に<?= html($labelDomain) ?>を<?= count($v['plan']) ?>件新規登録します。まだ保存していません。</p>
    <?php else: ?>
      <p><?= html($unit['name']) ?>の既存の公園<?= count($v['plan']) ?>件のうち、<?= count(array_filter(array_column($v['plan'], 'changes'))) ?>件を更新します。まだ保存していません。</p>
    <?php endif ?>
    <?php foreach ($v['plan'] as $line => $item): ?>
      <section>
        <h3><?= html($line) ?>行目　<?= html($item['name']) ?></h3>
        <?php if (!$create): ?>
          <p>台帳ID <?= html($item['id']) ?> ／ 管理番号 <?= html($item['number']) ?> ／ 版 <?= html($item['version']) ?></p>
          <?php if ($item['missing']): ?><p class="alert">必須項目が未入力のままです。<?= html(implode('、', $item['missing'])) ?></p><?php endif ?>
          <?php if (!$item['changes']): ?><p>変更なし</p><?php endif ?>
        <?php endif ?>
        <dl>
          <?php if ($create): ?>
            <?php foreach ($item['attributes'] as $key => $value): ?>
              <dt><?= html($fixed[$key]) ?></dt>
              <dd><?= html(match ($key) {
                'status' => LEDGER_STATUSES[$value],
                'daily' => $value ? '対象' : '対象外',
                default => $value === '' ? '未入力' : $value,
              }) ?></dd>
            <?php endforeach ?>
            <?php foreach ($item['classes'] as $key => $value): ?>
              <dt><?= html($fixed[$key]) ?></dt>
              <dd><?= $value === null ? '未設定' : html($value . ' ／ ' . $item['classLabels'][$key]) ?></dd>
            <?php endforeach ?>
          <?php endif ?>
          <?php foreach ($item['changes'] as $id => $after):
            $d = $v['definitions'][$id]; ?>
            <dt><?= html($d['label']) ?>（項目ID <?= html($id) ?>）</dt>
            <?php if (!$create): ?><dd>現在　<?= html($display($item['before'][$id] ?? null, $d)) ?></dd><?php endif ?>
            <dd><strong><?= $operation ?>後　<?= $after === null ? '消去' : html($display($after, $d)) ?></strong></dd>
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
      <p>この部署で自分が使う<?= $domain === 'facility' ? '施設種別ごとの' : '' ?>列の対応も上書き保存します。</p>
    <?php endif ?>
    <div class="actions">
      <button type="submit" name="action" value="edit" class="secondary">入力を修正</button>
      <button type="submit" name="action" value="cancel" class="secondary">取り消す</button>
      <button type="submit" name="action" value="save"><?= $operation ?>を確定</button>
    </div>
  <?php else: ?>
    <?php if ($error): ?><p>今回の入力は保存していません。<a href="/?page=<?= $listPage ?>&amp;department_id=<?= html($unit['id']) ?>" target="_blank" rel="noopener">最新の台帳を別タブで確認</a></p><?php endif ?>
    <?php if ($create): ?>
      <p><?= html($unit['name']) ?>に新しい<?= html($labelDomain) ?>だけを登録します。<?= html($labelDomain) ?>名は必須です。台帳ID・版・所管の列は含めません。</p>
      <p>空欄は未入力です。状態は active（供用中）・suspended（休止）・retired（廃止）、日常管理対象は 1（対象）・0（対象外）です。分類と選択項目はIDを入力してください。</p>
      <p>消去はできません。文字列の <code>__CLEAR__</code> を登録するときは <code>'__CLEAR__</code> と入力します。</p>
    <?php else: ?>
      <p><?= html($unit['name']) ?>の既存の公園が対象です。台帳ID、出力時の版、管理番号、公園名の4列で照合し、追加項目だけを変更します。</p>
      <p>空欄は変更しません。消去は <code>__CLEAR__</code>、同じ文字列を値として入れるときは <code>'__CLEAR__</code> と入力します。選択項目は選択肢IDを使います。</p>
    <?php endif ?>
    <p><?= html($labelDomain) ?>種別ごとに、UTF-8のカンマ区切りで見出しと1～50件のデータを指定します。最大50列、256 KiBです。セル内の改行は使えません。管理番号の先頭のゼロを残してください。</p>
    <?php if (!isset($v['mapping'])): ?>
      <label hidden>CSVファイルを読み込む <input id="csv-file" type="file" accept=".csv,text/csv"></label>
      <p id="csv-message" role="status"></p>
    <?php endif ?>
    <label class="field" for="csv"><?= isset($v['mapping']) ? 'CSVの内容を修正' : 'CSVの内容（直接入力可）' ?></label>
    <textarea name="csv" id="csv" rows="8" spellcheck="false"<?= $error?->field === 'csv' ? ' aria-invalid="true"' : '' ?>><?= html($v['csv'] ?? '') ?></textarea>
    <button name="action" value="columns"<?= isset($v['mapping']) ? ' class="secondary"' : '' ?>><?= isset($v['mapping']) ? '見出しを読み直す' : '列の対応を確認' ?></button>
    <?php if (isset($v['mapping'])):
      $options = $fixed;
      foreach ($v['definitions'] as $id => $d) {
        $options["field_$id"] = $d['label'] . '（項目ID ' . $id . '・' . MASTER_FIELD_TYPES[$d['data_type']] . '）';
      } ?>
      <h2 id="columns" tabindex="-1">列の対応</h2>
      <?php if (!empty($v['mappingReloaded'])): ?>
        <p role="status">最新の列対応を読み込みました。取込先を確認し、上書きする場合は保存を選び直してください。</p>
      <?php endif ?>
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
      <label><input type="checkbox" name="remember" value="1"<?= $v['remember'] ? ' checked' : '' ?>> 確定時にこの部署で自分が使う<?= $domain === 'facility' ? '施設種別ごとの' : '' ?>列の対応を上書き保存する</label>
      <button name="action" value="preview"><?= $create ? '新規登録の内容を確認' : '変更前と変更後を確認' ?></button>
    <?php endif ?>
  <?php endif ?>
</form>
<?php endif ?>
