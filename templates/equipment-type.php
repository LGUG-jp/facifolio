<?php
declare(strict_types=1);

$type = $v['typeState']['type'];
$usage = $v['typeState']['usage'];
$preview = $v['preview'] ?? null;
$values = $input + ($type ?? []) + ['name' => '', 'sort_order' => 0, 'active' => 1];
$stateName = static fn(int $status): string => $status ? '有効' : '無効';
?>
<h2>自治体共通｜公園の全所管</h2>
<?php if ($type !== null): ?>
  <p>現在：<?= html($type['name']) ?>（<?= html($stateName($type['active'])) ?>、表示順 <?= html($type['sort_order']) ?>、版 <?= html($type['version']) ?>）</p>
  <?php if ($error?->status === 409): ?><a href="/?page=equipment-type&amp;type_master_id=<?= html($type['id']) ?>">入力を破棄して最新の設定を開く</a><?php endif ?>
  <?php if ($type['semantic_role'] === 'playground_target'): ?><p>名前を変更しても遊具として扱います。</p><?php endif ?>
<?php else: ?>
  <p>公園の全所管で使う一般設備の種別を追加します。移設元の記録方法は追加後に設定してください。</p>
<?php endif ?>
<?php if ($preview === null): ?>
<form class="fields" method="post" action="/?page=equipment-type">
  <?php csrfInput() ?>
  <input type="hidden" name="action" value="preview">
  <?php if ($type !== null): ?>
    <input type="hidden" name="type_master_id" value="<?= html($type['id']) ?>">
    <input type="hidden" name="expected_version" value="<?= html($type['version']) ?>">
  <?php else: ?>
    <input type="hidden" name="active" value="1">
  <?php endif ?>
  <?php foreach (['name' => '設備種別名', 'sort_order' => '表示順', 'active' => '利用状態'] as $field => $label): ?>
    <?php
    if ($field === 'active' && $type === null) continue;
    $message = $error?->fieldErrors[$field] ?? ($error?->field === $field ? $error->getMessage() : null);
    ?>
    <div class="field">
      <label for="<?= html($field) ?>"><?= html($label) ?><span class="required">必須</span></label>
      <?php if ($field === 'active'): ?>
        <select
      <?php else: ?>
        <input type="text" value="<?= html($values[$field]) ?>"<?= $field === 'sort_order' ? ' inputmode="numeric"' : '' ?>
      <?php endif ?>
        id="<?= html($field) ?>" name="<?= html($field) ?>" required
        <?php if ($message !== null): ?>aria-invalid="true" aria-describedby="error-<?= html($field) ?>"<?php endif ?>>
      <?php if ($field === 'active'): ?>
          <?php foreach ([1, 0] as $status): ?>
            <option value="<?= $status ?>"<?= (string) $status === (string) $values[$field] ? ' selected' : '' ?>><?= html($stateName($status)) ?></option>
          <?php endforeach ?>
        </select>
      <?php else: ?>
        <small><?= $field === 'name' ? '100文字以内。無効な種別を含め同名は使えません。' : '0以上の整数。小さい順に表示し、同じ場合は登録順です。' ?></small>
      <?php endif ?>
      <?php if ($message !== null): ?><strong class="invalid" id="error-<?= html($field) ?>"><?= html($message) ?></strong><?php endif ?>
    </div>
  <?php endforeach ?>
  <div class="actions">
    <a href="/?page=equipment-settings">保存せず設備設定に戻る</a>
    <button>変更内容を確認</button>
  </div>
</form>
<?php else:
  $after = $preview['values'];
  ?>
  <dialog open aria-labelledby="confirmation" class="sheet">
    <h2 id="confirmation">公園の全所管に適用しますか</h2>
    <div class="fields">
      <dl>
        <dt>変更前</dt><dd><?= $type === null ? '新規追加' : html($type['name'] . ' ／ ' . $stateName($type['active']) . ' ／ 表示順 ' . $type['sort_order']) ?></dd>
        <dt>変更後</dt><dd><?= html($after['name'] . ' ／ ' . $stateName($after['active']) . ' ／ 表示順 ' . $after['sort_order']) ?></dd>
        <?php if ($type !== null): ?>
          <dt>登録済み設備</dt>
          <dd><?= $usage === null ? '業務の閲覧権限がないため非表示' : html('閲覧できる所管で ' . groupDigits($usage['total']) . ' 件（うち撤去済み ' . groupDigits($usage['retired']) . ' 件）') ?></dd>
          <?php foreach ($v['typeState']['impact'] as $caption => $count): ?>
            <dt><?= html($caption) ?></dt><dd><?= html(groupDigits($count)) ?> 件</dd>
          <?php endforeach ?>
        <?php endif ?>
      </dl>
      <p><?= $after['active'] ? '非表示の部署を除き、新規登録の候補に表示します。' : '新規登録の候補から外れ、この種別の設備は移設できなくなります。' ?>既存の設備は変更後の名称で表示し、移設元・先の参照は残します。</p>
      <p class="alert" role="alert" id="busy" tabindex="-1" hidden>ほかの処理が続いています。少し待ってから同じ操作をもう一度行ってください。</p>
      <div class="alert" role="alert" id="unknown" tabindex="-1" hidden>
        <p>応答が届きませんでした。確定したかどうかを設備設定で確認してください。入力内容はこの画面に残っています。</p>
        <a href="/?page=equipment-settings" target="_blank" rel="noopener">別のタブで設備設定を確認</a>
      </div>
      <form class="actions" method="post" action="/?page=equipment-type">
        <?php csrfInput() ?>
        <input type="hidden" name="nonce" value="<?= html($preview['nonce']) ?>">
        <?php if ($type !== null): ?><input type="hidden" name="type_master_id" value="<?= html($type['id']) ?>"><?php endif ?>
        <?php foreach ($after as $field => $value): ?>
          <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
        <?php endforeach ?>
        <button name="action" value="revise" class="secondary" autofocus>入力に戻る</button>
        <button name="action" value="apply">この内容で確定</button>
      </form>
    </div>
  </dialog>
<?php endif ?>
