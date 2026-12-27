<?php
declare(strict_types=1);

$edit = $v['edit'];
$latest = $error?->latest;
$invalid = $error?->field === 'name';
?>
<p>台帳ID <?= html($edit['id']) ?>　版 <?= html($edit['expected_version']) ?>
  <?php if (isset($v['department'])): ?> ／ <?= html($v['department']) ?><?php endif ?>
</p>
<?php if ($latest): ?>
  <section class="comparison" aria-label="<?= html($labelDomain) ?>名の比較">
    <div><h2>保存されている<?= html($labelDomain) ?>名</h2><p><?= html($latest['name']) ?></p></div>
    <div><h2>あなたの入力</h2><p><?= html($edit['name']) ?></p></div>
  </section>
  <p>先に保存された内容を確認してから、<?= html($labelDomain) ?>名を修正してください。</p>
<?php endif ?>
<div class="alert" role="alert" tabindex="-1" hidden id="unknown">
  <p>応答が届かず、保存結果がわかりません。先に<?= html($labelDomain) ?>詳細を確認してください。</p>
  <a href="/?page=<?= html($v['detail']) ?>#detail" target="_blank" rel="noopener">別のタブで保存結果を確認</a>
  <p>反映されていない場合に限り、24時間以内に同じ内容で再送してください。</p>
</div>
<form class="fields" method="post" action="/?page=<?= html($editPage) ?>">
  <?php csrfInput() ?>
  <?php foreach (['id', 'department_id', 'expected_version', 'key'] as $field): ?>
    <input type="hidden" name="<?= html($field) ?>" value="<?= html($edit[$field]) ?>">
  <?php endforeach ?>
  <input type="hidden" name="q" value="<?= html($v['q']) ?>">
  <input type="hidden" name="layout" value="<?= html($v['layout']) ?>">
  <div class="field">
    <label for="name"><?= html($labelDomain) ?>名<span class="required">必須</span></label>
    <input type="text" id="name" name="name" value="<?= html($edit['name']) ?>" required
      aria-describedby="hint-name<?= $invalid ? ' error-name' : '' ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?>>
    <small id="hint-name">100文字以内</small>
    <?php if ($invalid): ?><strong class="invalid" id="error-name"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </div>
  <?php if ($latest): ?>
    <div class="choice">
      <input type="checkbox" id="reviewed" required>
      <label for="reviewed">版 <?= html($latest['version']) ?> の<?= html($labelDomain) ?>名を確認し、入力した内容で置き換えます</label>
    </div>
  <?php endif ?>
  <div class="actions">
    <details class="discard">
      <summary><?= html($labelDomain) ?>詳細に戻る</summary>
      <p>保存していない変更は失われます。</p>
      <a href="/?page=<?= html($v['detail']) ?>#detail">変更を破棄して最新の詳細を開く</a>
    </details>
    <button><?= $error?->status === 503 ? '再試行' : '変更を保存' ?></button>
  </div>
</form>
