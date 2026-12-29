<?php
declare(strict_types=1);

$utility = $v['utility'];
$facility = $utility['facility'];
$params = $utility['params'];
$month = $params['billing_ym'];
$type = UTILITY_TYPES[$params['utility_type']];
$write = $utility['role'] === 'staff' && $facility['status'] !== 'retired';
$path = '/?page=utility&domain=' . $domain;
$search = $path . ledgerSuffix($params);
$hidden = static function (array $fields): void {
  foreach ($fields as $name => $value): ?>
    <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
  <?php endforeach;
};
?>
<p><?= html($facility['department']) ?> ／ <?= html($labelDomain) ?> ID <?= html($facility['id']) ?>：<strong><?= html($facility['name']) ?></strong></p>
<a href="<?= html('/?page=' . $utility['detail']) ?>">台帳の詳細に戻る</a>
<form method="get" action="/" class="fields">
  <?php $hidden(['page' => 'utility', 'domain' => $domain] + array_diff_key($params, ['billing_ym' => true, 'utility_type' => true])) ?>
  <label class="field">対象年月<input type="month" name="billing_ym" value="<?= html($month) ?>" required></label>
  <label class="field">料金種別<select name="utility_type">
    <?php foreach (UTILITY_TYPES as $code => $label): ?>
      <option value="<?= html($code) ?>"<?= $params['utility_type'] === $code ? ' selected' : '' ?>><?= html($label) ?></option>
    <?php endforeach ?>
  </select></label>
  <button>再検索</button>
</form>
<h2><?= html($month) ?> の<?= html($type) ?>契約</h2>
<?php if (!$write): ?><p>閲覧のみ。登録と検針日の変更はできません。</p><?php endif ?>
<?php if (!$utility['eligible']): ?><p class="empty">選択できる契約はありません。</p><?php endif ?>
<template id="utility-unknown">
  保存結果がわかりません。入力は残っています。<a href="<?= html($search) ?>" target="_blank" rel="noopener">別のタブで登録状況を確認</a>し、未反映の場合に限り 24 時間以内に同じ内容で再送してください。
</template>
<?php foreach ($utility['contracts'] as $id => $row): ?>
  <section class="defaults" id="contract-<?= html($id) ?>">
    <?php if ($utility['saved'] === $id): ?><p class="success" role="status">契約 ID <?= html($id) ?> を保存しました。</p><?php endif ?>
    <h3>契約 ID <?= html($id) ?> ／ 管理主体：<?= html($row['manager']) ?></h3>
    <p>開始日 <?= html($row['effective_from']) ?> ／ <?= $row['effective_to'] ? '終了日 ' . html($row['effective_to']) . '（当日を含まない）' : '終了日なし' ?></p>
    <p>検針日：<?= html($row['reading_date'] ?? '要確認') ?></p>
    <?php if (($utility['selected']['contract_key'] ?? null) === $row['contract_key']): ?>
      <p class="success" role="status">選択中：<?= html($facility['name']) ?> ／ <?= html($type) ?> ／ <?= html($month) ?> ／ 契約 ID <?= html($id) ?> ／ <?= html($row['manager']) ?></p>
      <a href="<?= html($search) ?>">選択を解除</a>
    <?php elseif (isset($utility['eligible'][$id])): ?>
      <a class="button" href="<?= html($search . '&contract_key=' . $id . '#contract-' . $id) ?>">契約 ID <?= html($id) ?> を選択</a>
    <?php endif ?>
    <?php if ($write): ?>
      <form method="post" action="<?= html($path) ?>" class="fields" data-utility>
        <?php csrfInput(); $hidden($params + ['action' => 'reading', 'key' => newKey(), 'contract_key' => $id, 'version' => $row['version']]) ?>
        <div class="alert" role="alert" tabindex="-1" hidden></div>
        <label class="field">契約 ID <?= html($id) ?> の検針日（必須）
          <input id="reading-<?= html($id) ?>" type="date" name="reading_date" required value="<?= html($row['reading_date'] ?? '') ?>">
        </label>
        <button class="secondary">検針日を保存</button>
      </form>
    <?php endif ?>
  </section>
<?php endforeach ?>
<?php if ($write): ?>
  <h2><?= html($type) ?>の契約を登録</h2>
  <p>同じ管理主体でも契約ごとに登録します。<?= html($month) ?> の検針日が不明なら空欄にし、確認後に保存してください。</p>
  <form method="post" action="<?= html($path) ?>" class="fields" data-utility>
    <?php csrfInput(); $hidden($params + ['action' => 'create', 'key' => newKey()]) ?>
    <div class="alert" role="alert" tabindex="-1" hidden></div>
    <label class="field">管理主体（必須）<input type="text" id="manager" name="manager" required maxlength="100"></label>
    <label class="field">開始日（必須）<input type="date" id="effective_from" name="effective_from" required></label>
    <label class="field">終了日（当日を含まない）<input type="date" id="effective_to" name="effective_to"></label>
    <label class="field"><?= html($month) ?> の検針日<input type="date" id="reading_date" name="reading_date"></label>
    <button>契約を登録</button>
  </form>
<?php endif ?>
