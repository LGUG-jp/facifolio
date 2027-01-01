<?php
declare(strict_types=1);

$unit = $v['csvUnit'];
$create = $v['csvCreate'];
$fixed = $create ? ledgerImportKeys($domain) : ledgerUpdateKeys($domain);
$operation = $create ? '新規登録' : '更新';
$preview = isset($v['plan']);
$mapped = isset($v['mapping']);
$step = isset($v['csvSaved']) ? 4 : ($preview ? 3 : ($mapped ? 2 : 1));
$display = static function (?array $value, array $definition): string {
  if (!$value) return '未入力';
  return match ($value['value_state']) {
    'unknown' => '不明（状態）',
    'none' => 'なし（状態）',
    'entered' => $value['option_id'] !== null
      ? $definition['options'][$value['option_id']]['label'] . '（選択肢ID ' . $value['option_id'] . '）'
      : '「' . (in_array($definition['data_type'], ['integer', 'number'], true)
        ? groupDigits($value['value_raw']) : $value['value_raw']) . '」' . $definition['unit'],
  };
};
?>
<div class="csv-progress">
  <ol aria-label="<?= $operation ?>の手順">
    <?php foreach ([1 => 'CSV入力', '列の対応', $operation . '内容の確認', '完了'] as $index => $name): ?>
      <li<?= $index === $step ? ' aria-current="step"' : '' ?>><?= $index ?>. <?= $name ?></li>
    <?php endforeach ?>
  </ol>
  <a href="/?page=<?= html($v['detail']) ?>"><?= html($unit['name']) ?>の<?= html($labelDomain) ?>台帳に戻る</a>
</div>
<?php if (isset($v['csvSaved'])): ?>
  <p class="success" role="status" id="csv-saved" tabindex="-1"><?= html(groupDigits($v['csvSaved'])) ?>件の<?= $operation ?>を受け付けました。</p>
  <?php if ($create): ?>
    <a href="/?page=<?= $listPage ?>&amp;department_id=<?= html($unit['id']) ?>#results">この部署の<?= html($labelDomain) ?>を絞り込みなしで確認</a>
  <?php endif ?>
  <a href="/?page=<?= $domain ?>-csv<?= html(ledgerSuffix($v['back'])) ?>">別のCSVを取り込む</a>
<?php else: ?>
<form class="fields csv-form" action="/?page=<?= $domain ?>-csv" method="post">
  <?php csrfInput() ?>
  <?php foreach ($v['back'] as $field => $value): ?>
    <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <?php if ($preview): ?>
    <?php if ($domain === 'facility'): ?>
      <input type="hidden" name="import_type" value="<?= html($v['importType'] ?? '') ?>">
    <?php endif ?>
    <?php if ($create): ?>
      <p><?= html($unit['name']) ?>に<?= html($labelDomain) ?>を<?= html(groupDigits(count($v['plan']))) ?>件新規登録します。<span class="csv-pending">まだ保存していません。</span></p>
    <?php else: ?>
      <p><?= html($unit['name']) ?>の既存の<?= html($labelDomain) ?><?= html(groupDigits(count($v['plan']))) ?>件のうち、<?= html(groupDigits(count(array_filter(array_column($v['plan'], 'changes'))))) ?>件を更新します。<span class="csv-pending">まだ保存していません。</span></p>
    <?php endif ?>
    <div class="csv-table" role="region" tabindex="0" aria-label="<?= $operation ?>内容の確認">
      <table>
        <thead>
          <tr>
            <th scope="col">CSV行</th>
            <th scope="col"><?= html($labelDomain) ?>名・管理番号<?= !$create ? '・台帳ID・版' : '' ?></th>
            <th scope="col">台帳項目</th>
            <?php if (!$create): ?><th scope="col">更新前</th><?php endif ?>
            <th scope="col"><?= $operation ?>後</th>
          </tr>
        </thead>
        <?php foreach ($v['plan'] as $line => $item):
          $number = $create ? $item['attributes']['management_no'] : $item['number'];
          $rows = [];
          if ($create) {
            foreach ($item['attributes'] as $key => $value) {
              if ($key === 'management_no') continue;
              $rows[] = [$fixed[$key], null, match ($key) {
                'status' => LEDGER_STATUSES[$value],
                'daily' => $value ? '対象' : '対象外',
                'area_sqm' => $value === '' ? '未入力' : groupDigits($value),
                default => $value === '' ? '未入力' : $value,
              }];
            }
            foreach ($item['classes'] as $key => $value) {
              $rows[] = [$fixed[$key], null, $value === null ? '未設定' : $value . ' ／ ' . $item['classLabels'][$key]];
            }
          }
          foreach ($item['changes'] as $id => $after) {
            $d = $v['definitions'][$id];
            $rows[] = [$d['label'] . '（項目ID ' . $id . '）', $display($item['before'][$id] ?? null, $d),
              $after === null ? '消去' : $display($after, $d)];
          }
          ?>
          <tbody>
            <tr>
              <th scope="rowgroup" rowspan="<?= max(1, count($rows)) ?>"><span><?= html($line) ?>行目</span></th>
              <td rowspan="<?= max(1, count($rows)) ?>">
                <div>
                <strong><?= html($item['name']) ?></strong><br>管理番号 <?= $number === '' ? '未入力' : html($number) ?>
                <?php if (!$create): ?>
                  <br>台帳ID <?= html($item['id']) ?> ／ 版 <?= html($item['version']) ?>
                  <?php if ($item['missing']): ?><p class="info">注意：必須項目が未入力のままです。<?= html(implode('、', $item['missing'])) ?>（更新は可能です）</p><?php endif ?>
                <?php endif ?>
                </div>
              </td>
              <?php if (!$rows): ?><td colspan="3">変更なし</td><?php endif ?>
              <?php foreach ($rows as $index => [$label, $before, $after]): ?>
                <?php if ($index): ?></tr><tr><?php endif ?>
                <th scope="row"><?= html($label) ?></th>
                <?php if (!$create): ?><td><?= html($before) ?></td><?php endif ?>
                <td><strong><?= html($after) ?></strong></td>
              <?php endforeach ?>
            </tr>
          </tbody>
        <?php endforeach ?>
      </table>
    </div>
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
      <a href="/?page=<?= $listPage ?>&amp;department_id=<?= html($unit['id']) ?>" target="_blank" rel="noopener">台帳を別タブで確認</a>
      <button type="submit" name="action" value="edit" class="secondary">入力を修正</button>
      <button type="submit" name="action" value="cancel" class="secondary">取り消す</button>
      <button type="submit" name="action" value="save"><?= $operation ?>を確定</button>
    </div>
  <?php else: ?>
    <?php if ($error): ?><p><?= $error->reason === 'IDEMPOTENCY_CONFLICT' ? '受付済みのため、新しく取り込まずに結果を確認してください。' :
      ($error->status >= 500 ? '保存結果を台帳で確認してください。' : ($error->status === 409 ? '競合のため保存していません。最新の内容と照合してください。' : '今回の入力は保存していません。')) ?><a href="/?page=<?= $listPage ?>&amp;department_id=<?= html($unit['id']) ?>" target="_blank" rel="noopener">最新の台帳を別タブで確認</a></p><?php endif ?>
    <div class="csv-grid">
      <div class="fields">
      <?php if ($domain === 'facility'): ?>
        <label for="import_type">今回<?= $create ? '登録' : '更新' ?>する施設種別</label>
        <select id="import_type" name="import_type"<?= $error?->field === 'import_type' ? ' aria-invalid="true"' : '' ?>>
          <?php if ($error?->field === 'import_type' && isset($v['importType'])): ?>
            <option value="<?= html($v['importType']) ?>" selected>利用できない種別（ID <?= html($v['importType']) ?>）</option>
          <?php endif ?>
          <option value="">未設定</option>
          <?php foreach ($v['importTypes'] as $id => $type): ?>
            <option value="<?= $id ?>"<?= $id === ($v['importType'] ?? null) ? ' selected' : '' ?>><?= html($type['name']) ?>（ID <?= $id ?>）</option>
          <?php endforeach ?>
        </select>
        <p>全行にこの種別を使います。<?= $create ? '施設種別IDの列がある場合は全行を選択と一致させてください。' : '台帳の施設種別と一致させてください。' ?>種別を変えたら見出しを読み直してください。</p>
        <?php if (isset($v['mapping'])): ?>
          <input type="hidden" name="mapping_type" value="<?= html($v['importType'] ?? '') ?>">
        <?php endif ?>
      <?php endif ?>
      <?php if ($create): ?>
        <p><?= html($unit['name']) ?>に新しい<?= html($labelDomain) ?>だけを登録します。<?= html($labelDomain) ?>名は必須です。台帳ID・版・所管の列は含めません。</p>
        <details><summary>空欄・入力形式と上限</summary>
        <p>空欄は未入力です。状態は active（供用中）・suspended（休止）・retired（廃止）、日常管理対象は 1（対象）・0（対象外）です。分類と選択項目はIDを入力してください。</p>
        <p>消去はできません。文字列の <code>__CLEAR__</code> を登録するときは <code>'__CLEAR__</code> と入力します。</p>
      <?php else: ?>
        <p><?= html($unit['name']) ?>の既存の<?= html($labelDomain) ?>が対象です。台帳ID、出力時の版、管理番号、<?= html($labelDomain) ?>名の4列で照合し、追加項目だけを変更します。</p>
        <details><summary>空欄・入力形式と上限</summary>
        <p>空欄は変更しません。消去は <code>__CLEAR__</code>、同じ文字列を値として入れるときは <code>'__CLEAR__</code> と入力します。選択項目は選択肢IDを使います。</p>
      <?php endif ?>
      <p><?= html($labelDomain) ?>種別ごとに、UTF-8のカンマ区切りで見出しと1～50件のデータを指定します。最大50列、256 KiBです。セル内の改行は使えません。管理番号の先頭のゼロを残してください。</p>
      </details>
      <?php if (!isset($v['mapping'])): ?>
        <label hidden>CSVファイルを読み込む <input id="csv-file" type="file" accept=".csv,text/csv" aria-describedby="csv-message"></label>
        <p id="csv-message" role="status"></p>
      <?php endif ?>
      <label class="field" for="csv"><?= isset($v['mapping']) ? 'CSVの内容を修正' : 'CSVの内容（直接入力可）' ?></label>
      <textarea name="csv" id="csv" rows="8" wrap="off" spellcheck="false"<?= $error?->field === 'csv' ? ' aria-invalid="true"' : '' ?>><?= html($v['csv'] ?? '') ?></textarea>
      <button name="action" value="columns"<?= isset($v['mapping']) ? ' class="secondary"' : '' ?>><?= isset($v['mapping']) ? '見出しを読み直す' : '列の対応を確認' ?></button>
      </div>
      <?php if ($mapped):
        $options = $fixed;
        foreach ($v['definitions'] as $id => $d) {
          $options["field_$id"] = $d['label'] . '（項目ID ' . $id . '・' . MASTER_FIELD_TYPES[$d['data_type']] . '）';
        } ?>
        <div class="fields">
        <h2 id="columns" tabindex="-1"<?= !$error ? ' autofocus' : '' ?>>列の対応（<?= html(groupDigits(count($v['mapping']))) ?>列）</h2>
        <?php if (!empty($v['mappingReloaded'])): ?>
          <p role="status">最新の列対応を読み込みました。取込先を確認し、上書きする場合は保存を選び直してください。</p>
        <?php endif ?>
        <p>見出しを変更したときは読み直してください。</p>
        <input type="hidden" name="revision" value="<?= html($v['revision']) ?>">
        <div class="csv-table" role="region" aria-labelledby="columns" tabindex="0">
          <table>
            <thead><tr><th scope="col">列</th><th scope="col">CSVの見出し</th><th scope="col">台帳の取込先</th></tr></thead>
            <tbody>
            <?php $index = 0;
            foreach ($v['mapping'] as $header => $selected):
              ++$index;
              $invalid = $error?->field === 'columns' && (!isset($options[$selected])
                || count(array_keys($v['mapping'], $selected, true)) > 1); ?>
              <tr>
                <td><?= $index ?></td>
                <th scope="row"><label for="column-<?= $index ?>"><?= html($header) ?></label></th>
                <td>
                  <select id="column-<?= $index ?>" name="column_<?= hash('sha256', (string) $header) ?>" aria-describedby="column-error-<?= $index ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?>>
                    <option value=""><?= $selected !== '' && !isset($options[$selected]) ? '利用できない項目です。選び直してください' : '取込先を選択' ?></option>
                    <?php foreach ($options as $key => $label): ?>
                      <option value="<?= html($key) ?>"<?= $selected === $key ? ' selected' : '' ?>><?= html($label) ?></option>
                    <?php endforeach ?>
                  </select>
                  <small class="invalid" id="column-error-<?= $index ?>"><?= $invalid ? '未選択または重複です。別の取込先を選んでください。' : '' ?></small>
                </td>
              </tr>
            <?php endforeach ?>
            </tbody>
          </table>
        </div>
        <label><input type="checkbox" name="remember" value="1"<?= $v['remember'] ? ' checked' : '' ?>> 確定時にこの部署で自分が使う<?= $domain === 'facility' ? '施設種別ごとの' : '' ?>列の対応を上書き保存する</label>
        <button name="action" value="preview"><?= $create ? '新規登録の内容を確認' : '変更前と変更後を確認' ?></button>
        </div>
      <?php endif ?>
    </div>
  <?php endif ?>
</form>
<?php endif ?>
