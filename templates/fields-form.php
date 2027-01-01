<?php
declare(strict_types=1);

$editing = isset($fieldForm['row']);
$classes = $fieldForm['choices'] ?? [];
$firstClass = true;
?>
<input type="hidden" name="fields_start" value="1">
<?php
foreach ($classes as $key => $items):
  $label = $key === 'type_master_id' ? $labelDomain . '種別' : PARK_CLASSIFICATIONS[$key][1];
  $value = (string) ($input[$key] ?? $fieldForm['park'][$key] ?? '');
  $invalid = $error?->field === $key;
  if (!$items && $value === '' && !$invalid) continue;
  if ($ledgerForm && $firstClass): ?>
    <h2>分類</h2>
  <?php $firstClass = false; endif;
  ?>
  <div class="field">
    <label for="<?= html($key) ?>"><?= html($label) ?><?php if ($ledgerForm): ?><small>任意</small><?php endif ?></label>
    <select name="<?= html($key) ?>" id="<?= html($key) ?>"<?= $invalid ? ' aria-invalid="true" aria-describedby="error-' . $key . '"' : '' ?>>
      <option value="">未設定</option>
      <?php if ($value !== '' && !isset($items[$value])): ?>
        <option value="<?= html($value) ?>" selected>利用できません（ID <?= html($value) ?>）</option>
      <?php endif ?>
      <?php foreach ($items as $id => $name): ?>
        <option value="<?= html($id) ?>"<?= $value === (string) $id ? ' selected' : '' ?>><?= html($name) ?>（ID <?= html($id) ?>）</option>
      <?php endforeach ?>
    </select>
    <?php if ($invalid): ?><strong class="invalid" id="error-<?= html($key) ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </div>
<?php endforeach ?>
<?php if ($ledgerForm && $fieldForm['definitions']): ?><h2 class="additional">追加項目</h2><?php endif ?>
<?php foreach ($fieldForm['definitions'] as $id => $d):
  $key = "field_$id";
  $target = $d['target_type_id'];
  $old = $fieldForm['values'][$id] ?? [];
  $existing = $old['value_raw'] ?? (string) ($old['option_id'] ?? '');
  $value = $input[$key] ?? (isset($input["state_$id"]) ? '' : $existing);
  $state = $input["state_$id"] ?? ($old['value_state'] ?? 'entered');
  $warning = $editing && $d['is_required'] && !$old && ($target === null || $target === $fieldForm['row']['type_master_id']);
  $invalid = $error?->field === $key;
  // 他の入力エラーが先に出たときは、入力した数値と送信時の単位の版を一緒に残す。
  $submitted = isset($input[$key]) || isset($input["state_$id"]) || isset($input["revision_$id"]);
  $conflicting = $invalid && $error->reason === 'VERSION_CONFLICT';
  $revision = $submitted ? ($input["revision_$id"] ?? '') : (string) $d['version'];
  $datatype = $input["datatype_$id"] ?? ($revision === (string) $d['version'] ? $d['data_type'] : '');
  // 旧画面で型が不明な場合も、古い値を新しい型の選択肢IDなどに読み替えない。
  $differentType = $submitted && $datatype !== $d['data_type'];
  if ($conflicting) {
    $revision = $d['version'];
    $datatype = $d['data_type'];
    if ($differentType) $value = '';
  }
  $hint = match ($d['data_type']) {
    'integer' => '整数', 'number' => '数値（例 12.5）', 'text' => '500文字以内',
    'date' => '年月日（例 2026-04-01）', 'time' => '24時間表記（例 08:30）', default => '1つ選択',
  };
  $items = null;
  if ($d['data_type'] === 'boolean') $items = ['true' => 'はい', 'false' => 'いいえ'];
  if ($d['data_type'] === 'select') {
    $items = [];
    foreach ($d['options'] as $optionId => $option) {
      if ($option['active'] || ($old['option_id'] ?? null) === $optionId) {
        $items[$optionId] = $option['label'] . ($option['active'] ? '' : '（無効・現在値）');
      }
    }
  }
  $states = ['entered' => '値を入力'];
  if ($d['value_state_mode'] === 'extended') $states += ['unknown' => '不明', 'none' => 'なし'];
  if ($old && !$d['is_required']) $states['clear'] = '消去';
  if (!isset($states[$state])) {
    $states[$state] = (['unknown' => '不明', 'none' => 'なし', 'clear' => '消去'][$state] ?? $state) . '（現在は利用できません）';
  }
  ?>
  <div data-target-type="<?= html($target ?? '') ?>">
    <div class="field">
      <input type="hidden" name="revision_<?= html($id) ?>" value="<?= html($revision) ?>">
      <input type="hidden" name="datatype_<?= html($id) ?>" value="<?= html($datatype) ?>">
      <label for="<?= html($key) ?>"><?= html($d['label']) ?>
        <?php if ($d['is_required']): ?><span class="required">必須</span><?php elseif ($ledgerForm): ?><small>任意</small><?php endif ?>
      </label>
      <small id="hint-<?= html($key) ?>"><?= html($hint) ?> ／ 項目ID <?= html($id) ?>
        <?php if ($target): ?> ／ <?= html($fieldForm['types'][$target]) ?>用<?php endif ?>
        <?php if ($differentType && $conflicting): ?>
          <strong class="invalid">送信時の値：<?= html($input[$key] ?? '') ?>。新しい型で入力し直してください。</strong>
        <?php endif ?>
      </small>
      <?php if (count($states) > 1): ?>
        <label for="state_<?= html($id) ?>"><?= html($d['label']) ?>の状態</label>
        <select name="state_<?= html($id) ?>" id="state_<?= html($id) ?>" aria-controls="<?= html($key) ?>"<?= $invalid ? ' aria-invalid="true" aria-describedby="error-' . $key . '"' : '' ?>>
          <?php foreach ($states as $code => $caption): ?>
            <option value="<?= html($code) ?>"<?= $state === $code ? ' selected' : '' ?>><?= html($caption) ?></option>
          <?php endforeach ?>
        </select>
      <?php endif ?>
      <div class="field-value">
        <?php if ($differentType && !$conflicting): ?>
          <input type="text" readonly name="<?= html($key) ?>" id="<?= html($key) ?>" value="<?= html($value) ?>">
          <small>送信時の値です。ほかのエラーを修正して再送後、新しい設定を確認してください。</small>
        <?php else: ?>
        <?php if (is_array($items)): ?>
          <select
        <?php else: ?>
          <input type="text" value="<?= html($value) ?>"<?= $ledgerForm ? ' placeholder="未入力"' : '' ?>
        <?php endif ?>
          name="<?= html($key) ?>" id="<?= html($key) ?>" aria-describedby="hint-<?= html($key) ?><?= $d['unit'] !== '' ? ' unit-' . $key : '' ?><?= $invalid ? ' error-' . $key : '' ?><?= $warning ? ' warning-' . $key : '' ?>"
          <?= $invalid ? 'aria-invalid="true"' : '' ?>>
        <?php if (is_array($items)): ?>
            <option value="">未入力</option>
            <?php if ($value !== '' && !isset($items[$value])): ?><option value="<?= html($value) ?>" selected>利用できません（<?= html($value) ?>）</option><?php endif ?>
            <?php foreach ($items as $code => $caption): ?>
              <option value="<?= html($code) ?>"<?= (string) $code === $value ? ' selected' : '' ?>><?= html($caption) ?></option>
            <?php endforeach ?>
          </select>
        <?php endif ?>
        <?php if ($d['unit'] !== ''): ?><span id="unit-<?= html($key) ?>"><?= html($d['unit']) ?></span><?php endif ?>
        <?php endif ?>
      </div>
      <?php if ($invalid): ?><strong class="invalid" id="error-<?= html($key) ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
      <?php if ($warning): ?><small class="field-warning" id="warning-<?= html($key) ?>">注意：登録時は必須項目未入力。変更しない場合だけ空欄のまま保存できます。</small><?php endif ?>
    </div>
  </div>
<?php endforeach ?>
<input type="hidden" name="fields_end" value="1">
<?php if ($error): ?>
  <?php foreach (fieldInputLabels($input) as $key => $label): ?>
    <?php if (preg_match('/^(?:field|state)_([0-9]+)$/', $key, $m) && !isset($fieldForm['definitions'][$m[1]]) && $input[$key] !== ''): ?>
      <p class="alert"><?= html($label) ?>は現在利用できません。送信内容を控えてください。<?= html($input[$key]) ?></p>
    <?php endif ?>
  <?php endforeach ?>
<?php endif ?>
