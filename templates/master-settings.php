<?php
declare(strict_types=1);

if (isset($v['migrationScopes'])) {
  require __DIR__ . '/ledger-migration.php';
  return;
}

$state = $v['masterState'];
$kind = $state['kind'];
$label = MASTER_SETTING_KINDS[$kind];
$old = $state['record'];
$parent = $state['parent'];
$preview = $v['preview'] ?? null;
$list = '/?page=' . masterSettingsReturn($state);
$defaults = [
  'name' => $old['label'] ?? $old['name'] ?? '', 'active' => $old['is_active'] ?? $old['active'] ?? 1,
  'person_type' => $old['kind'] ?? 'internal', 'sort_order' => $old['sort_order'] ?? 0,
] + ($old ?? []);
$values = $input + $defaults;
$yesNo = [1 => 'はい', 0 => 'いいえ'];
$activeLabels = [1 => '有効', 0 => '無効'];
$entities = ['facility' => '公園', 'equipment' => '設備'];
$types = ['' => 'すべての種別'];
foreach ($state['types'] as $type) {
  if ($type['active'] || $type['id'] === ($old['target_type_id'] ?? null)) {
    $types[$type['id']] = MASTER_CATEGORIES[$type['category']] . ' ／ ' . $type['name'] . '（ID ' . $type['id'] . '）';
  }
}
$areas = ['' => '上位の地域なし'];
if ($kind === 'area') {
  foreach ($state['rows'] as $area) {
    if ($area['active'] || $area['id'] === ($old['parent_id'] ?? null)) {
      $areas[$area['id']] = $area['name'] . '（ID ' . $area['id'] . '）';
    }
  }
}
$choices = [
  'active' => $activeLabels, 'target_entity' => $entities, 'target_type_id' => $types, 'parent_id' => $areas,
  'department_id' => ['' => $kind === 'work_type' ? '全庁共通' : '所属なし'] + $state['departments'],
  'person_type' => ['internal' => '内部職員', 'external' => '外部作業者'],
  'can_work' => $yesNo, 'can_inspect' => $yesNo, 'data_type' => MASTER_FIELD_TYPES,
  'value_state_mode' => ['standard' => '通常', 'extended' => '「不明」「なし」も使用'],
  'is_required' => [0 => '任意', 1 => '必須'],
  'scope_department' => ['' => '変更しない'] + $state['departments'], 'hidden' => [1 => '非表示', 0 => '表示'],
];
$detailsFor = static function (array $row, array $hidden) use ($kind, $choices, $state): array {
  $details = [];
  foreach (SETTING_INPUT_LABELS as $key => $caption) {
    $column = match ($key) {
      'name' => isset($row['label']) ? 'label' : 'name',
      'active' => isset($row['is_active']) ? 'is_active' : 'active',
      'person_type' => 'kind',
      default => $key,
    };
    if ($key === 'parent_id' && $kind !== 'area') continue;
    if ($key === 'department_id' && !in_array($kind, ['person', 'work_type'], true)) continue;
    if (array_key_exists($column, $row)) {
      $value = $row[$column] ?? '';
      $details[$key] = $choices[$key][$value] ?? ($value === '' ? 'なし' : (string) $value);
    }
  }
  if ($state['scope']) {
    $details['hidden'] = $hidden
      ? '非表示：' . implode('、', array_intersect_key($state['departments'], array_flip($hidden)))
      : '非表示の部署なし';
  }
  return $details;
};
$current = $old ? $detailsFor($old, $state['hidden']) : [];
$compare = static function (array $next, string $title) use ($current): void {
  ?>
  <table class="master-comparison">
    <thead><tr><th scope="col">項目</th><th scope="col">現在の設定</th><th scope="col"><?= html($title) ?></th></tr></thead>
    <tbody>
      <?php foreach ($next as $key => $value): ?>
        <tr<?= ($current[$key] ?? null) !== $value ? ' class="master-difference"' : '' ?>>
          <th scope="row"><?= html(SETTING_INPUT_LABELS[$key]) ?></th>
          <td><?= html($current[$key] ?? '—') ?></td>
          <td><?= html($value) ?></td>
        </tr>
      <?php endforeach ?>
    </tbody>
  </table>
  <?php
};
$control = static function (string $key, bool $required = true, string $hint = '') use ($choices, $values, $error): void {
  $invalid = $error?->field === $key;
  $description = trim(($hint ? "hint-$key" : '') . ($invalid ? " error-$key" : ''));
  $value = $values[$key] ?? '';
  ?>
  <div class="field">
    <label for="<?= html($key) ?>"><?= html(SETTING_INPUT_LABELS[$key]) ?><?php if ($required): ?><span class="required">必須</span><?php endif ?></label>
    <?php if (isset($choices[$key])): ?>
      <select
    <?php elseif ($key === 'options'): ?>
      <textarea rows="4"
    <?php else: ?>
      <input type="text" value="<?= html($value) ?>"<?= $key === 'sort_order' ? ' inputmode="numeric"' : '' ?>
    <?php endif ?>
      id="<?= html($key) ?>" name="<?= html($key) ?>"<?= $required ? ' required' : '' ?>
      <?php if ($invalid): ?>aria-invalid="true"<?php endif ?>
      <?php if ($description): ?>aria-describedby="<?= html($description) ?>"<?php endif ?>><?php if ($key === 'options'): ?><?= html($value) ?></textarea><?php endif ?>
    <?php if (isset($choices[$key])): ?>
        <?php if ($value !== '' && !isset($choices[$key][$value])): ?>
          <option value="<?= html($value) ?>" selected>利用不可（<?= in_array($key, ['target_type_id', 'parent_id', 'department_id', 'scope_department'], true) ? 'ID ' : '' ?><?= html($value) ?>）</option>
        <?php endif ?>
        <?php foreach ($choices[$key] as $id => $name): ?>
          <option value="<?= html($id) ?>"<?= (string) $value === (string) $id ? ' selected' : '' ?>><?= html($name) ?></option>
        <?php endforeach ?>
      </select>
    <?php endif ?>
    <?php if ($hint): ?><small id="hint-<?= html($key) ?>"><?= html($hint) ?></small><?php endif ?>
    <?php if ($invalid): ?><strong class="invalid" id="error-<?= html($key) ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </div>
  <?php
};
?>
<div class="heading">
  <a href="/?page=domains">利用領域に戻る</a>
  <a href="/?page=sharing">設定の共有</a>
  <?php if (!empty($v['migrationAvailable'])): ?><a href="/?page=master-settings&amp;migration=1">台帳値の移行</a><?php endif ?>
</div>
<?php if (!empty($v['masterSaved'])): ?><p role="status" class="success">設定を保存しました。</p><?php endif ?>
<nav aria-label="設定の種類" class="master-kinds">
  <?php foreach (MASTER_SETTING_KINDS as $key => $caption): ?>
    <?php if ($key === 'option') continue; ?>
    <a href="/?page=master-settings&amp;kind=<?= html($key) ?>"<?= $key === ($parent ? 'field' : $kind) ? ' aria-current="true"' : '' ?>><?= html($caption) ?></a>
  <?php endforeach ?>
</nav>
<?php if ($parent): ?>
  <a href="/?page=master-settings&amp;kind=field&amp;id=<?= html($parent['id']) ?>#add">親項目「<?= html($parent['label']) ?>」（ID <?= html($parent['id']) ?>・<?= html($activeLabels[$parent['is_active']]) ?>）の編集に戻る</a>
<?php endif ?>
<?php if ($kind === 'equipment_type' && !empty($v['equipmentSettings'])): ?>
  <a href="/?page=equipment-settings">設備種別の追加・編集と移設の設定へ</a>
<?php endif ?>
<?php if ($preview):
  $change = $preview['change'];
  $after = $change['values'] + ($old ?? []);
  ?>
  <dialog open aria-labelledby="confirmation" class="sheet master-confirm">
    <h2 id="confirmation"><?= html($label) ?>の変更を確定しますか</h2>
    <div class="fields master-content" tabindex="0" role="region" aria-label="設定の比較と影響">
      <strong><?= $old ? html('ID ' . $old['id']) : '新規追加' ?> ／ <?= html($after['label'] ?? $after['name']) ?></strong>
      <?php if ($parent): ?><p>対象項目：<?= html($parent['label']) ?>（ID <?= html($parent['id']) ?>・<?= html($activeLabels[$parent['is_active']]) ?>）／ <?= html($entities[$parent['target_entity']]) ?>・<?= $parent['target_type_id'] ? html('種別 ID ' . $parent['target_type_id']) : 'すべての種別' ?></p><?php endif ?>
      <?php $compare($detailsFor($after, $change['hidden']), '変更後') ?>
      <h3>適用先と影響</h3>
      <dl>
        <?php if ($change['options']): ?><dt>初期選択肢</dt><dd><?= html(implode('、', $change['options'])) ?></dd><?php endif ?>
        <?php foreach ($preview['impact'] as $key => $count): ?><dt><?= html($key) ?></dt><dd><?= html(groupDigits($count)) ?> 件</dd><?php endforeach ?>
      </dl>
      <p><?= $preview['departments'] ? '業務の件数は閲覧できる所管のみです。' : '業務の閲覧権限がないため、台帳と履歴の件数は非表示です。' ?></p>
      <?php if ($old && $current['name'] !== ($after['label'] ?? $after['name'])): ?>
        <p>同じ ID の名称を変更します。登録済みの参照と過去の履歴は残ります。</p>
      <?php endif ?>
      <?php if (!($after['is_active'] ?? $after['active'])): ?>
        <p>新しい入力の候補から外します。既存の参照・値と履歴は残ります。</p>
      <?php elseif ($parent && !$parent['is_active']): ?>
        <p>親項目が無効のため、新しい入力には使えません。</p>
      <?php elseif ($kind === 'field' && $after['is_required']): ?>
        <p>新規登録では入力が必要です。既存の未入力は変更しない場合だけ残せます。入力済みの値は消せません。</p>
      <?php else: ?>
        <p>有効な設定を対象部署の新規入力に使います。登録済みの参照は残ります。</p>
      <?php endif ?>
      <?php if ($state['hidden'] !== $change['hidden']): ?><p>非表示の部署では新しく選べません。上位の地域を隠すと下位の地域も候補から外れます。</p><?php endif ?>
    </div>
    <div class="fields">
      <p class="alert" role="alert" id="busy" tabindex="-1" hidden>保存処理が集中しています。少し待ってからもう一度お試しください。</p>
      <div class="alert" role="alert" id="unknown" tabindex="-1" hidden>
        <p>応答が届きませんでした。再登録の前に保存結果を確認してください。</p>
        <a href="<?= html($list) ?>" target="_blank" rel="noopener">別のタブで設定を確認</a>
      </div>
      <form class="actions" method="post" action="/?page=master-settings" data-page="master-settings" data-success="<?= html($list) ?>">
        <?php csrfInput() ?>
        <input type="hidden" name="nonce" value="<?= html($preview['nonce']) ?>">
        <?php foreach ($preview['input'] as $key => $value): ?>
          <input type="hidden" name="<?= html($key) ?>" value="<?= html($value) ?>">
        <?php endforeach ?>
        <button name="action" value="revise" class="secondary" autofocus>入力に戻る</button>
        <button name="action" value="apply">この内容で確定</button>
      </form>
    </div>
  </dialog>
<?php else: ?>
  <div class="master-columns">
  <section class="fields">
    <div class="heading">
      <h2><?= html($label) ?>の一覧（<?= html(groupDigits(count($state['rows']))) ?> 件）</h2>
      <?php if ($kind !== 'equipment_type'): ?><a href="<?= $old ? html($list) : '' ?>#add"><?= html($label) ?>を追加</a><?php endif ?>
      <?php if ($old): ?><a href="#add">編集中の設定へ</a><?php endif ?>
    </div>
    <?php if (!$state['rows']): ?><p>まだ登録されていません。</p><?php else: ?>
    <div class="master-list" role="region" aria-label="<?= html($label) ?>の一覧" tabindex="0">
      <?php foreach ($state['rows'] as $row):
        $item = $detailsFor($row, []);
        $selected = $state['id'] === $row['id'];
        ?>
        <div class="master-row">
          <a href="<?= html($list) ?>&amp;id=<?= html($row['id']) ?>#add"<?= $selected ? ' aria-current="true"' : '' ?>>
            <?= $selected ? '編集中：' : '' ?><?= html($item['name']) ?>（ID <?= html($row['id']) ?>）<?= $kind === 'equipment_type' ? 'の部署別表示' : 'を編集' ?>
          </a>
          <strong><?= html($item['active']) ?></strong>
          <?php unset($item['name'], $item['active'], $item['hidden']); ?>
          <small><?php foreach ($item as $key => $value): ?><span><?= html(SETTING_INPUT_LABELS[$key] . ' ' . $value) ?></span> <?php endforeach ?></small>
          <?php if (($row['data_type'] ?? '') === 'select'): ?>
            <a href="/?page=master-settings&amp;kind=option&amp;field_id=<?= html($row['id']) ?>"><?= html($row['label']) ?>の選択肢を管理</a>
          <?php endif ?>
        </div>
      <?php endforeach ?>
    </div>
    <?php endif ?>
  </section>
  <?php if ($old || $kind !== 'equipment_type'): ?>
  <section class="fields">
    <h2 id="add" tabindex="-1"><?= html($label) ?>の<?= $old ? html('編集：' . $current['name'] . '（' . $current['active'] . '）') : '追加（有効）' ?></h2>
    <?php if ($old): ?>
      <section class="defaults">
        <h3>現在の設定（ID <?= html($old['id']) ?>、<?= $parent ? '親項目の' : '' ?>版 <?= html($state['version']) ?>）</h3>
        <?php if ($error):
          $submitted = [];
          foreach ($current as $key => $value) {
            if ($key === 'hidden') {
              $unit = $input['scope_department'] ?? '';
              $submitted[$key] = $value;
              if ($unit !== '') {
                $submitted[$key] = ($choices['scope_department'][$unit] ?? $unit) . '：' . ($choices['hidden'][$input['hidden'] ?? ''] ?? '未選択');
              }
            } elseif (array_key_exists($key, $input)) {
              $submitted[$key] = $choices[$key][$input[$key]] ?? ($input[$key] === '' ? 'なし' : $input[$key]);
            }
          }
          $compare($submitted, '自分の入力（未保存）');
          ?>
          <a href="<?= html($list) ?>&amp;id=<?= html($old['id']) ?>#add">入力を破棄して最新の設定を開く</a>
        <?php else: ?>
          <p><?php foreach ($current as $key => $value): ?><span><?= html(SETTING_INPUT_LABELS[$key] . ' ' . $value) ?></span> <?php endforeach ?></p>
        <?php endif ?>
        <?php if (($old['data_type'] ?? '') === 'select'): ?>
          <a href="/?page=master-settings&amp;kind=option&amp;field_id=<?= html($old['id']) ?>">選択肢を管理</a>
        <?php endif ?>
      </section>
    <?php endif ?>
    <?php if ($kind === 'person'): ?><p>業務を担当する人を登録します。ログイン権限は付与しません。点検者と作業員の兼務が可能です。</p><?php endif ?>
    <?php if ($input): ?><h3>自分の入力（未保存）</h3><?php endif ?>
    <form class="fields master-form" method="post" action="/?page=master-settings">
      <?php csrfInput() ?>
      <input type="hidden" name="kind" value="<?= html($kind) ?>">
      <?php if ($old): ?><input type="hidden" name="id" value="<?= html($old['id']) ?>"><?php endif ?>
      <?php if ($parent): ?><input type="hidden" name="field_id" value="<?= html($parent['id']) ?>"><?php endif ?>
      <?php if ($state['version']): ?><input type="hidden" name="expected_version" value="<?= html($state['version']) ?>"><?php endif ?>
      <?php if ($kind !== 'equipment_type'): ?>
        <?php $control('name', true, in_array($kind, ['field', 'option'], true) ? '60文字以内' : '100文字以内') ?>
        <?php if ($kind === 'person'): ?>
          <?php $control('person_type'); $control('can_inspect'); $control('can_work'); $control('department_id', false); $control('note', false, '同姓同名を見分ける情報などを100文字以内で入力') ?>
        <?php elseif ($kind === 'work_type'): ?>
          <?php $control('department_id', false, '独自の作業種別は利用する部署を指定します。登録後は変更できません。') ?>
        <?php elseif ($kind === 'area'): ?>
          <?php $control('parent_id', false, '地域は3階層までです。登録後に親地域は変更できません。') ?>
        <?php elseif ($kind === 'field'): ?>
          <?php $control('target_entity'); $control('target_type_id', false, '対象台帳に合う種別を選びます。対象は登録後に変更できません。') ?>
          <?php $control('data_type', true, '使用済みの型を変更するには、旧項目を無効にして新しい項目を追加します。') ?>
          <?php $control('unit', false, '数値と整数だけ、20文字以内') ?>
          <?php if (($old['data_type'] ?? '') !== 'select'): ?>
            <?php $control('options', false, '選択型では必須。1行に1件、各60文字以内で入力します。') ?>
          <?php endif ?>
          <?php $control('value_state_mode'); $control('is_required') ?>
        <?php endif ?>
        <?php $control('sort_order', true, '0以上の整数。小さい順に表示します。') ?>
        <?php if ($old): ?><?php $control('active') ?><?php else: ?><input type="hidden" name="active" value="1"><?php endif ?>
      <?php endif ?>
      <?php if ($state['scope']): ?>
        <h2>部署別の候補表示</h2>
        <?php $control('scope_department', false, '1回に1部署ずつ変更できます。無効な分類はどの部署でも選べません。'); $control('hidden') ?>
      <?php endif ?>
      <div class="actions">
        <a href="<?= html($list) ?>">入力を破棄して一覧へ</a>
        <button name="action" value="preview">変更内容を確認</button>
      </div>
    </form>
  </section>
  <?php endif ?>
  </div>
<?php endif ?>
