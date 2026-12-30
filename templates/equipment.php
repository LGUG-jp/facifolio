<?php
declare(strict_types=1);

$equipment = $v['equipment'];
$park = $equipment['park'];
$source = $equipment['source'];
$move = $v['mode'] === 'move';
$incoming = $v['mode'] === 'incoming';
$hidden = [
  'department_id' => $park['department_id'], 'id' => $park['id'], 'mode' => $v['mode'],
  'key' => $v['key'], 'q' => $v['q'], 'layout' => $v['layout'],
] + $v['backFilters'];
$fields = [];
$options = [];
$required = ['name', 'type_master_id', 'quantity', 'destination_id', 'record_source', 'reason', 'confirm'];
$blocked = '';
if ($move) {
  $rule = $source['transfer_rule'];
  $hidden['equipment_id'] = $source['id'];
  // エラー後も、利用者が移設を始めた時点の版で照合する。
  $hidden['expected_version'] = $input ? ($input['expected_version'] ?? '') : $source['version'];
  $hidden['type_version'] = $input ? ($input['type_version'] ?? '') : $source['type_version'];
  $fields['destination_id'] = '移設先の公園';
  $options['destination_id'] = [];
  foreach ($equipment['destinations'] as $destination) {
    $options['destination_id'][$destination['id']] = '台帳ID ' . $destination['id'] . ' ／ ' . $destination['name'];
  }
  if ($rule === 'optional') {
    $fields['record_source'] = '移設元を記録するか選択';
    $options['record_source'] = [1 => '記録する', 0 => '記録しない'];
  } elseif ($rule === 'required' || $rule === 'none') {
    $hidden['record_source'] = $rule === 'required' ? '1' : '0';
  } else {
    $blocked = 'この種別は移設元の記録方法が未設定のため、移設できません。';
  }
  if ((string) $hidden['expected_version'] !== (string) $source['version']
      || (string) $hidden['type_version'] !== (string) $source['type_version']) {
    $blocked = '設備または種別の版が変わりました。入力内容を控え、公園詳細から移設をやり直してください。';
  } elseif (!$equipment['destinations']) {
    $blocked = '同じ所管部署に移設先として選べる公園がありません。';
  }
} else {
  $fields = ['name' => '設備名', 'type_master_id' => '設備種別', 'quantity' => '数量', 'installed_on' => '当初設置日'];
  $options['type_master_id'] = [];
  foreach ($equipment['types'] as $type) {
    $options['type_master_id'][$type['id']] = $type['name'] . ($incoming
      ? ($type['transfer_rule'] === 'optional' ? '（移設元の記録は任意）' : '（移設元の記録は不要）') : '');
  }
  if (!$options['type_master_id']) {
    $blocked = 'この登録方法で選べる設備種別がありません。';
  }
}
if ($park['status'] === 'retired') {
  $blocked = '登録先は廃止済みです。入力内容を控えて公園詳細に戻ってください。';
} elseif ($source !== null && $source['status'] === 'retired') {
  $blocked = 'すでに撤去済みのため保存できません。入力内容を控えて公園詳細に戻ってください。';
} elseif ($source !== null && !$source['type_active']) {
  $blocked = '無効な種別の設備は移設できません。';
} elseif ($error?->reason === 'IDEMPOTENCY_CONFLICT') {
  $blocked = '公園詳細で前回の保存結果を確認してください。';
}
if ($move || $incoming) $fields['transferred_on'] = '今回の移設日';
$fields['management_no'] = $move ? '移設先の管理番号' : '管理番号';
$fields['note'] = $move ? '移設先の備考' : '備考';
if ($move) {
  $fields['reason'] = '移設理由';
  $fields['confirm'] = '移設先を確認しました。移設元の設備を撤去扱いにして、移設先に登録します。';
}
?>
<?php if (!empty($v['continued'])): ?>
  <p class="success" role="status">設備を登録しました。続けて次の設備を入力できます。</p>
<?php endif ?>
<div class="equipment-entry">
  <aside class="equipment-context">
    <h2><?= $move ? '移設元' : ($incoming ? '移設先' : '新設先') ?></h2>
    <p><strong>台帳ID <?= html($park['id']) ?> ／ <?= html($park['name']) ?></strong><br><?= html($park['department']) ?></p>
    <?php if ($move): ?>
      <dl>
        <dt>設備名</dt><dd><?= html($source['name']) ?>（設備ID <?= html($source['id']) ?>）</dd>
        <dt>管理番号</dt><dd><?= html($source['management_no'] ?? '未登録') ?></dd>
        <dt>設備種別</dt><dd><?= html($source['type_name']) ?></dd>
        <dt>数量</dt><dd><?= html($source['quantity']) ?></dd>
        <dt>当初設置日</dt><dd><?= html($source['installed_on'] ?? '不明') ?></dd>
        <?php if ($error?->status === 409): ?>
          <dt>設備の版</dt><dd>送信時 <?= html($hidden['expected_version']) ?> ／ 現在 <?= html($source['version']) ?></dd>
          <dt>種別の版</dt><dd>送信時 <?= html($hidden['type_version']) ?> ／ 現在 <?= html($source['type_version']) ?></dd>
          <dt>送信時の移設元</dt><dd><?= ($input['record_source'] ?? '') === '1' ? '記録する' : '記録しない' ?></dd>
        <?php endif ?>
      </dl>
      <p>設備名・種別・数量・当初設置日は移設先に引き継ぎます。過去の履歴は移設元の公園に残ります。</p>
      <?php if (isset($hidden['record_source'])): ?>
        <p id="record_source" tabindex="-1"><?= $rule === 'required' ? 'この種別は移設元を必ず記録します。' : 'この種別は移設元の記録が不要です。移設先から過去の設備はたどれません。' ?></p>
      <?php endif ?>
    <?php elseif ($incoming): ?>
      <p>移設元を記録せずに登録します。過去の設備はたどれません。登録済みの設備を移す場合は、移設元の公園詳細から移設してください。</p>
    <?php else: ?>
      <p>新しい設備を1件ずつ登録します。「保存して続ける」で同じ公園の次の設備を入力できます。設備名や管理番号は引き継ぎません。</p>
    <?php endif ?>
  </aside>
  <div class="equipment-input">
    <?php if ($blocked !== ''): ?><p class="alert"><?= html($blocked) ?></p><?php endif ?>
    <div class="alert" role="alert" tabindex="-1" hidden id="unknown">
      <p>応答が届かず、保存結果がわかりません。入力内容はこの画面に残っています。再送する前に反映状況を確認してください。</p>
      <a href="/?page=<?= html($v['equipmentResult']) ?>#detail" target="_blank" rel="noopener">別のタブで公園詳細を確認</a>
    </div>
    <form class="fields" action="/?page=equipment" method="post">
      <?php csrfInput() ?>
      <?php foreach ($hidden as $name => $value): ?>
        <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
      <?php endforeach ?>
      <div class="heading">
        <h2><?= $move ? '移設先と移設内容' : '登録する設備' ?></h2>
        <strong role="status" id="entry-dirty"<?= $error && !$error->unchanged && $error->status !== 500 && $error->reason !== 'IDEMPOTENCY_CONFLICT' ? '' : ' hidden' ?>>未保存</strong>
      </div>
      <?php foreach ($fields as $name => $label):
        $value = $input[$name] ?? (!$input && $name === 'quantity' ? '1' : '');
        $invalid = $error?->field === $name;
        $choice = $name === 'confirm';
        $mandatory = in_array($name, $required, true);
        $hint = match ($name) {
          'installed_on' => '初めて設置した日（例：2022-04-01）。不明なら空欄',
          'transferred_on' => '今回移した日（例：2026-04-01）。不明なら空欄',
          'quantity' => '1以上の整数',
          'record_source' => 'この種別の記録は任意です。記録しない場合、移設先から過去の設備はたどれません。',
          'destination_id', 'type_master_id', 'confirm' => '',
          default => '100文字以内',
        };
        $description = trim(($hint ? "hint-$name" : '') . ($invalid ? " error-$name" : ''));
        ?>
        <div class="<?= $choice ? 'choice' : 'field' ?>">
          <label for="<?= html($name) ?>"><?= html($label) ?><?php if ($mandatory): ?><span class="required">必須</span><?php endif ?></label>
          <?php if (isset($options[$name])): ?>
            <select
          <?php elseif ($choice): ?>
            <input type="checkbox" value="1"<?= $value === '1' && isset($options['destination_id'][$input['destination_id'] ?? '']) ? ' checked' : '' ?>
          <?php else: ?>
            <input type="text" value="<?= html($value) ?>"<?= $name === 'quantity' ? ' inputmode="numeric"' : '' ?>
          <?php endif ?>
            id="<?= html($name) ?>" name="<?= html($name) ?>"<?= $mandatory ? ' required' : '' ?>
            <?php if ($invalid): ?>aria-invalid="true"<?php endif ?>
            <?php if ($description !== ''): ?>aria-describedby="<?= html($description) ?>"<?php endif ?>>
          <?php if (isset($options[$name])): ?>
              <option value="">選択してください</option>
              <?php if ($value !== '' && !isset($options[$name][$value]) && preg_match('/^[0-9]+$/D', (string) $value)): ?>
                <option disabled selected value="">現在選択できません（ID <?= html($value) ?>）</option>
              <?php endif ?>
              <?php foreach ($options[$name] as $id => $text): ?>
                <option value="<?= html($id) ?>"<?= (string) $id === $value ? ' selected' : '' ?>><?= html($text) ?></option>
              <?php endforeach ?>
            </select>
          <?php endif ?>
          <?php if ($name === 'destination_id'): ?>
            <strong id="chosen-park" role="status"><?= html($options[$name][$value] ?? '') ?></strong>
          <?php endif ?>
          <?php if ($hint !== ''): ?><small id="hint-<?= html($name) ?>"><?= html($hint) ?></small><?php endif ?>
          <?php if ($invalid): ?><strong class="invalid" id="error-<?= html($name) ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
        </div>
      <?php endforeach ?>
      <?php $fieldForm = $equipment['fieldForm']; require __DIR__ . '/fields-form.php' ?>
      <div class="actions">
        <details class="discard">
          <summary>公園詳細に戻る</summary>
          <p>保存していない入力は失われます。</p>
          <a href="/?page=<?= html($v['detail']) ?>#detail">入力を破棄して公園詳細に戻る</a>
        </details>
        <?php if ($blocked === ''): ?>
          <button type="submit"><?= $error?->status === 503 ? '再試行して完了' : ($move ? '移設する' : '保存して完了') ?></button>
          <?php if ($v['mode'] === 'new'): ?>
            <button class="secondary" type="submit" name="continue" value="1">保存して続ける</button>
          <?php endif ?>
        <?php endif ?>
      </div>
    </form>
  </div>
</div>
