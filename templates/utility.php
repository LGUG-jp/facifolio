<?php
declare(strict_types=1);

$utility = $v['utility'];
$facility = $utility['facility'];
$params = $utility['params'];
$month = $params['billing_ym'];
$type = UTILITY_TYPES[$params['utility_type']];
$unit = $params['utility_type'] === 'electricity' ? 'kWh' : 'm³';
$sources = ['historical' => '当時の履歴', 'confirmed' => '原資料確認', 'unknown' => '所管または種別が不明', 'estimated' => '最古の履歴から推定'];
$describe = static fn(array $snapshot): string => ($snapshot['department_name_at_event'] ?? '所管不明') . ' ／ '
  . ($snapshot['type_unset_at_event'] ? '種別未設定' : ($snapshot['type_name_at_event'] ?? '種別不明'));
$write = $utility['role'] === 'staff' && $facility['status'] !== 'retired';
$path = '/?page=utility&domain=' . $domain;
$search = $path . ledgerSuffix($params);
$record = static function (array $row) use ($describe, $sources, $unit): void { ?>
  <p class="recorded">登録済み：<?= html(UTILITY_STATES[$row['usage_state']]) ?>
    <?php if ($row['usage_amount'] !== null): ?><?= html(groupDigits($row['usage_amount']) . ' ' . $unit) ?><?php endif ?>
    <?php if ($row['usage_state'] !== 'no_bill'): ?> ／ 料金：<?= $row['amount_yen'] === null ? '未入力' : html(groupDigits($row['amount_yen'])) . ' 円' ?><?php endif ?>
  </p>
  <p>検針日当時：<?= html($describe($row)) ?>（<?= html($sources[$row['snapshot_source']]) ?>）</p>
<?php };
$hidden = static function (array $fields): void {
  foreach ($fields as $name => $value): ?>
    <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
  <?php endforeach;
};
?>
<div class="heading"><p><?= html($facility['department']) ?> ／ <?= html($labelDomain) ?> ID <?= html($facility['id']) ?>：<strong><?= html($facility['name']) ?></strong></p>
<a href="<?= html('/?page=' . $utility['detail']) ?>">台帳の詳細に戻る</a></div>
<form method="get" action="/" class="search defaults utility-period" role="search">
  <?php $hidden(['page' => 'utility', 'domain' => $domain] + array_diff_key($params, ['billing_ym' => true, 'utility_type' => true])) ?>
  <label class="field">対象年月（必須）<input type="month" name="billing_ym" value="<?= html($month) ?>" required></label>
  <label class="field">料金種別<select name="utility_type">
    <?php foreach (UTILITY_TYPES as $code => $label): ?>
      <option value="<?= html($code) ?>"<?= $params['utility_type'] === $code ? ' selected' : '' ?>><?= html($label) ?></option>
    <?php endforeach ?>
  </select></label>
  <button class="find">再検索</button>
</form>
<div class="utility-layout">
<div class="contract-list">
<h2><?= html($month) ?> の<?= html($type) ?>契約（<?= groupDigits(count($utility['contracts'])) ?>件）</h2>
<?php if (!$write): ?><p>閲覧のみ。登録と検針日の変更はできません。</p><?php endif ?>
<?php if (!$utility['eligible']): ?><p class="empty">選択できる契約はありません。</p><?php endif ?>
<template id="utility-unknown">
  保存結果がわかりません。入力は残っています。<a href="<?= html($search) ?>" target="_blank" rel="noopener">別のタブで登録状況を確認</a>し、未反映の場合に限り 24 時間以内に同じ内容で再送してください。
</template>
<?php foreach ($utility['contracts'] as $id => $row): ?>
  <section class="contract" tabindex="-1"<?= ($utility['selected']['contract_key'] ?? null) === $row['contract_key'] ? ' aria-current="true"' : '' ?> id="contract-<?= html($id) ?>">
    <?php if ($utility['saved'] === $id): ?><p class="success" role="status">契約 ID <?= html($id) ?><?= $utility['recordSaved'] ? ' の明細' : '' ?> を保存しました。</p><?php endif ?>
    <div class="heading">
    <h3>契約 ID <?= html($id) ?> ／ 管理主体：<?= html($row['manager']) ?></h3>
    <?php if (($utility['selected']['contract_key'] ?? null) === $row['contract_key']): ?>
      <strong>選択中</strong>
      <a href="<?= html($search . '#contract-' . $id) ?>">選択を解除</a>
    <?php elseif (isset($utility['eligible'][$id])): ?>
      <a class="button" href="<?= html($search . '&contract_key=' . $id . '#billing') ?>">契約 ID <?= html($id) ?> を選択</a>
    <?php endif ?>
    </div>
    <p class="term">開始日 <?= html($row['effective_from']) ?> ／ <?= $row['effective_to'] ? '終了日 ' . html($row['effective_to']) . '（当日を含まない）' : '終了日なし' ?></p>
    <?php if (($utility['selected']['contract_key'] ?? null) !== $row['contract_key']): ?>
    <p class="reading">検針日：<span data-reading><?= html($row['reading_date'] ?? '要確認') ?></span></p>
    <?php endif ?>
    <?php if ($row['usage_state'] !== null): ?>
      <?php $record($row) ?>
    <?php else: ?><p class="not-billed">明細：未入力<?= $row['reading_date'] === null ? '（検針日を確認してください）' : '' ?></p><?php endif ?>
    <?php if ($write && !$utility['selected'] && $row['usage_state'] === null): ?>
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
</div>
<?php if ($utility['selected']):
  $id = (int) $utility['selected']['contract_key'];
  $row = $utility['contracts'][$id]; ?>
  <section id="billing" class="utility-editor" tabindex="-1">
    <h2><?= $write && $row['usage_state'] === null ? '月別明細を登録' : '月別明細の確認' ?></h2>
    <p>検針日：<strong data-reading><?= html($row['reading_date']) ?></strong></p>
      <p class="info" role="status">選択中：台帳ID <?= html($facility['id']) ?> ／ <?= html($facility['name']) ?> ／ <?= html($type) ?> ／ <?= html($month) ?> ／ 契約 ID <?= html($id) ?> ／ <?= html($row['manager']) ?></p>
      <?php if ($row['usage_state'] !== null): ?>
        <?php $record($row) ?>
      <?php elseif ($write): ?>
        <?php $history = $utility['history'] ?>
        <form method="post" action="<?= html($path) ?>" class="fields" data-utility data-billing>
          <?php csrfInput(); $hidden($params + ['action' => 'record', 'key' => newKey(), 'contract_key' => $id]) ?>
          <div class="alert" role="alert" tabindex="-1" hidden></div>
          <div data-history>
          <?php $hidden(['version' => $row['version'], 'reading_date' => $row['reading_date'], 'estimate_revision' => $history['revision']]) ?>
          <p>検針日当時：<?= html($describe($history['snapshot'])) ?></p>
          <?php if ($history['missing']): ?>
            <fieldset class="fields">
              <legend>当時情報が不足しています。根拠を選んでください（必須）</legend>
              <label><input type="radio" name="source" value="unknown" required> 当時情報不明</label>
              <?php if ($history['estimate']): ?>
                <label><input type="radio" name="source" value="estimated"> 最古の履歴から推定：<?= html($describe($history['estimate'] + $history['snapshot'])) ?></label>
              <?php endif ?>
              <?php if ($utility['grant']): ?>
                <?php $hidden(['grant_revision' => $utility['grant']]) ?>
                <label><input type="radio" name="source" value="confirmed"> 原資料確認（以下の項目が必須）</label>
                <label class="field">参照番号<input type="text" name="confirmation_reference" id="confirmation_reference"></label>
                <?php foreach ($history['missing'] as $key => $label): ?>
                  <label class="field"><?= html($label) ?><input type="text" name="<?= html($key) ?>_name_at_event" id="<?= html($key) ?>_name_at_event"></label>
                <?php endforeach ?>
              <?php else: ?>
                <p>原資料確認にはこの台帳・年度の光熱費の確認資格が必要です。</p>
              <?php endif ?>
            </fieldset>
          <?php else: ?>
            <?php $hidden(['source' => 'historical']) ?>
          <?php endif ?>
          </div>
          <label class="field">使用量の状態（必須）
            <select name="usage_state" id="usage_state" required>
              <option value="">選択してください</option>
              <?php foreach (UTILITY_STATES as $code => $label): ?>
                <option value="<?= html($code) ?>"><?= html($label) ?></option>
              <?php endforeach ?>
            </select>
          </label>
          <label class="field">使用量（<?= html($unit) ?>、実測時のみ必須、小数可）
            <input type="text" inputmode="decimal" id="usage_amount" name="usage_amount">
          </label>
          <label class="field">料金（円、整数。未入力は空欄）
            <input type="text" inputmode="numeric" id="amount_yen" name="amount_yen">
          </label>
          <p>請求なしの場合は両方を空欄にします。実測がゼロの場合は 0 と入力してください。</p>
          <p>登録後は検針日と明細を変更できません。対象と入力内容を確認してください。</p>
          <button>契約 ID <?= html($id) ?> の明細を登録</button>
        </form>
      <?php else: ?><p>明細：未入力（閲覧のみ）</p><?php endif ?>
    <a href="<?= html($search . '#contract-' . $id) ?>">契約一覧に戻る</a>
  </section>
<?php elseif ($write): ?>
<section class="utility-editor">
  <h2><?= html($type) ?>の新規契約を登録</h2>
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
</section>
<?php endif ?>
</div>
