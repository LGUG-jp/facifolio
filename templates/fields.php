<?php
declare(strict_types=1);

$fieldForm = $v['fields'];
$park = $fieldForm['park'];
$row = $fieldForm['row'];
$equipment = $fieldForm['entity'] === 'equipment';
$back = '/?page=' . $v['detail'] . ($equipment ? '' : '#detail');
$conflict = $error?->reason === 'VERSION_CONFLICT';
$blocked = ($row['status'] ?? '') === 'retired' || $error?->reason === 'IDEMPOTENCY_CONFLICT';
$hidden = [
  'id' => $park['id'], 'department_id' => $park['department_id'], 'q' => $v['q'], 'layout' => $v['layout'],
  'key' => $v['key'], 'expected_version' => $conflict ? $row['version'] : ($input['expected_version'] ?? $row['version']),
] + $v['backFilters'];
if ($equipment) $hidden['equipment_id'] = $row['id'];
?>
<p class="form-target"><?= html($park['department']) ?> ／ <?= html($park['name']) ?>（台帳ID <?= html($park['id']) ?>）</p>
<?php if ($equipment): ?>
  <p><?= html($row['name']) ?>（設備ID <?= html($row['id']) ?>） ／ <?= html($row['type_name']) ?></p>
<?php else: ?>
  <p>管理番号 <?= html(($park['management_no'] ?? '') === '' ? '未設定' : $park['management_no']) ?> ／ 所在地 <?= html(($park['address'] ?? '') === '' ? '未設定' : $park['address']) ?></p>
  <p>種別を変更しても、旧種別の項目に記録した値は詳細に残ります。</p>
<?php endif ?>
<?php foreach ($fieldForm['definitions'] as $id => $d): ?>
  <?php if ($d['is_required'] && !isset($fieldForm['values'][$id]) && ($d['target_type_id'] === null || $d['target_type_id'] === $row['type_master_id'])): ?>
    <p class="field-warning">注意：必須項目に未入力があります。変更しない項目は空欄のまま保存できます。</p>
    <?php break ?>
  <?php endif ?>
<?php endforeach ?>
<?php if ($conflict && !$equipment): ?>
  <section class="comparison" aria-label="現在の版と送信内容">
    <table>
      <thead><tr><th scope="col">項目</th><th scope="col">保存済み（版 <?= html($row['version']) ?>）</th><th scope="col">あなたの入力</th></tr></thead>
      <tbody>
        <?php foreach ($fieldForm['choices'] as $key => $items): ?>
          <?php if (!$items && ($input[$key] ?? $row[$key] ?? '') === '') continue ?>
          <tr>
            <th scope="row"><a href="#<?= html($key) ?>"><?= html(PARK_CLASSIFICATIONS[$key][1]) ?></a></th>
            <?php foreach ([$row, $input] as $source):
              $value = $source[$key] ?? '';
              $empty = array_key_exists($key, $source) ? '未設定' : '送信なし';
              ?>
              <td><?= $value === '' ? $empty : html(($items[$value] ?? '利用できません') . '（ID ' . $value . '）') ?></td>
            <?php endforeach ?>
          </tr>
        <?php endforeach ?>
        <?php foreach ($fieldForm['definitions'] as $id => $d):
          $old = $fieldForm['values'][$id] ?? [];
          $sent = $input["field_$id"] ?? null;
          if ($sent === null && !$old && !isset($input["state_$id"])) continue;
          $states = ['none' => 'なし', 'unknown' => '不明', 'clear' => '消去'];
          $saved = $old['value_raw'] ?? $d['options'][$old['option_id'] ?? '']['label'] ?? $states[$old['value_state'] ?? ''] ?? '未入力';
          if (isset($old['value_raw']) && in_array($d['data_type'], ['number', 'integer'], true)) $saved = groupDigits($saved);
          $submitted = $sent ?? '送信なし';
          if ($sent === '' || ($sent === null && isset($input["state_$id"]))) {
            $submitted = $states[$input["state_$id"] ?? ''] ?? '未入力';
          } elseif ($sent !== null && in_array($input["datatype_$id"] ?? '', ['number', 'integer'], true)) {
            $submitted = groupDigits($sent);
          } elseif ($sent !== null && ($input["datatype_$id"] ?? '') === 'select' && $d['data_type'] === 'select') {
            $submitted = ($d['options'][$sent]['label'] ?? '利用できません') . '（ID ' . $sent . '）';
          }
          ?>
          <tr>
            <th scope="row">
              <a data-field="field_<?= html($id) ?>" href="#field_<?= html($id) ?>"><?= html($d['label']) ?></a>
              （項目ID <?= html($id) ?>）
            </th>
            <td><?= html($saved) ?></td><td><?= html($submitted) ?></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
    <details>
      <summary>送信時の値・状態・版・型を確認する</summary>
      <?php foreach (fieldInputLabels($input) as $key => $label): ?>
        <p><?= html($label) ?>　<?= html($input[$key] === '' ? '未入力' : $input[$key]) ?></p>
      <?php endforeach ?>
    </details>
  </section>
<?php elseif ($conflict): ?>
  <section class="comparison" aria-label="現在の版と送信内容">
    <div><h2>保存済み（版 <?= html($row['version']) ?>）</h2>
      <?php foreach ($fieldForm['choices'] ?? [] as $key => $items): ?>
        <p><?= html(PARK_CLASSIFICATIONS[$key][1]) ?>　<?= html($items[$row[$key]] ?? '未設定') ?>（ID <?= html($row[$key] ?? 'なし') ?>）</p>
      <?php endforeach ?>
      <?php foreach ($fieldForm['definitions'] as $id => $d):
        $old = $fieldForm['values'][$id] ?? [];
        ?>
        <p><?= html($d['label']) ?>（項目ID <?= html($id) ?>）　
          <?= html(isset($old['value_raw']) && in_array($d['data_type'], ['number', 'integer'], true)
            ? groupDigits($old['value_raw'])
            : ($old['value_raw'] ?? $d['options'][$old['option_id'] ?? '']['label'] ?? ['unknown' => '不明', 'none' => 'なし'][$old['value_state'] ?? ''] ?? '未入力')) ?>
        </p>
      <?php endforeach ?>
    </div>
    <div><h2>あなたの入力</h2>
      <?php foreach (fieldInputLabels($input) as $key => $label): ?>
        <p><?= html($label) ?>　<?= html($input[$key] === '' ? '未入力' : $input[$key]) ?></p>
      <?php endforeach ?>
    </div>
  </section>
<?php endif ?>
<div class="alert" id="unknown" role="alert" hidden tabindex="-1">
  <p>保存結果がわかりません。再送前に反映状況を確認してください。</p>
  <a href="<?= html($back) ?>" target="_blank" rel="noopener">別のタブで公園詳細を確認</a>
</div>
<form method="post" action="/?page=fields" class="fields">
  <?php csrfInput() ?>
  <?php foreach ($hidden as $key => $value): ?>
    <input type="hidden" name="<?= html($key) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <?php require __DIR__ . '/fields-form.php' ?>
  <?php if ($conflict): ?>
    <div class="choice">
      <input type="checkbox" id="reviewed" required>
      <label for="reviewed">現在の版と設定を確認し、入力した内容で更新します</label>
    </div>
  <?php endif ?>
  <div class="actions">
    <details class="discard">
      <summary>公園詳細に戻る</summary>
      <?php if (!$equipment): ?><p>分類・追加項目の変更を破棄し、元の検索条件で台帳ID <?= html($park['id']) ?> に戻ります。</p><?php endif ?>
      <a href="<?= html($back) ?>">編集を破棄して最新の詳細を開く</a>
    </details>
    <?php if ($blocked): ?><p>この内容では保存できません。</p>
    <?php else: ?><button><?= $error?->status === 503 ? '再試行' : ($equipment ? '変更を保存' : '分類・追加項目の変更を保存') ?></button><?php endif ?>
  </div>
</form>
