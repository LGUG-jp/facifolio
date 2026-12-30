<?php
declare(strict_types=1);

$invalid = static function (string $id) use ($error): void {
  if ($error?->field === $id) {
    echo ' aria-invalid="true" aria-describedby="error-' . html($id) . '"';
  }
};
$message = static function (string $id) use ($error): void {
  if ($error?->field === $id) {
    ?>
    <span class="invalid" id="error-<?= html($id) ?>"><?= html($error->getMessage()) ?></span>
    <?php
  }
};
$confirmation = static function (string $id, string $label) use ($invalid, $message): void {
  ?>
  <div class="choice">
    <label for="<?= html($id) ?>"><?= html($label) ?><span class="required">必須</span></label>
    <input type="checkbox" name="confirm" value="1" id="<?= html($id) ?>" required<?php $invalid($id) ?>>
    <?php $message($id) ?>
  </div>
  <?php
};
$grantSummary = static function (array $row, string $permission, ?bool $allowed): void {
  ?>
  <summary><span class="grant-row">
    <span>所管：<?= html($row['department'] ?? $row['name']) ?><small>部署ID <?= html($row['department_id']) ?></small></span>
    <span>ログイン名：<?= html($row['login']) ?></span>
    <span><?= html($permission) ?></span>
    <strong class="grant-state<?= $allowed ? ' allowed' : '' ?>"><?= $allowed === null ? '追加付与' : ($allowed ? '許可済み' : '未許可') ?></strong>
  </span></summary>
  <?php
};
$grantReasons = static function (string $suffix, bool $submitted, bool $requireEnd, bool $showEnd = true) use ($input, $invalid, $message): void {
  foreach (['reason' => '変更理由', 'end_condition' => '終了条件'] as $name => $label):
    if ($name === 'end_condition' && !$showEnd) continue;
    $field = $suffix === '' ? $name : "$name-$suffix";
    $required = $name === 'reason' || $requireEnd;
    ?>
    <div class="field">
      <label for="<?= html($field) ?>"><?= html($label) ?>（100文字以内）<?= $required ? '<span class="required">必須</span>' : '任意' ?></label>
      <input id="<?= html($field) ?>" name="<?= html($name) ?>" value="<?= html($submitted ? ($input[$name] ?? '') : '') ?>"<?= $required ? ' required' : '' ?><?php $invalid($field) ?>>
      <?php $message($field) ?>
    </div>
  <?php endforeach;
};
?>
<?php if ($error?->status === 409): ?>
  <p class="review">未保存です。現在の設定と送信内容を照合し、対象と操作を確認し直してください。<a href="#grant-review">送信した内容を確認</a> ／ <a href="/?page=<?= html($page) ?>">入力を破棄して最新の設定を開く</a></p>
<?php endif ?>
<?php if ($v['saved'] ?? false): ?><p class="success" role="status">設定を保存しました。</p><?php endif ?>
