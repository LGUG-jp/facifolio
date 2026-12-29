<?php
declare(strict_types=1);

$state = $v['attachmentSettings'];
?>
<a href="/?page=domain-settings">領域・部署と権限の設定に戻る</a>
<?php if ($v['saved']): ?><p class="success" role="status">設定を保存しました。</p><?php endif ?>
<h2>自治体共通の上限</h2>
<p>1 ファイル当たりの上限です。変更は新規登録と差替えに適用し、既存の版の閲覧・復元は制限しません。</p>
<form class="fields" method="post" action="/?page=attachment-settings">
  <?php csrfInput() ?>
  <input type="hidden" name="revision" value="<?= html($state['revision']) ?>">
  <input type="hidden" name="action" value="limits">
  <?php foreach (ATTACHMENT_KINDS as $kind => $label): $field = $kind . '_bytes'; ?>
    <label class="field"><?= html($label) ?>（バイト・必須）<input type="number" id="<?= html($field) ?>" name="<?= html($field) ?>" min="1" value="<?= html($input[$field] ?? $state['limits'][$field]) ?>" required></label>
  <?php endforeach ?>
  <label><input type="checkbox" name="confirm" value="1" required> 現在の上限（写真 <?= html($state['limits']['photo_bytes']) ?>、図面 <?= html($state['limits']['drawing_bytes']) ?> バイト）と変更内容を確認しました</label>
  <button>上限を保存</button>
</form>
<h2>公園の添付の削除・復元</h2>
<p>所管部署の公園で削除と復元を許可します。自分には設定できません。</p>
<?php if (!$state['targets']): ?><p class="empty">対象の職員がいません。</p><?php endif ?>
<?php foreach ($state['targets'] as $key => $row):
  $retry = ($input['target'] ?? '') === $key;
  $operation = $row['allowed'] ? '解除' : '許可'; ?>
  <details class="defaults"<?= $retry ? ' open' : '' ?>>
    <summary><?= html($row['name']) ?> ／ <?= html($row['login']) ?>：<?= $row['allowed'] ? '許可済み' : '未許可' ?></summary>
    <form class="fields" method="post" action="/?page=attachment-settings">
      <?php csrfInput() ?>
      <input type="hidden" name="revision" value="<?= html($state['revision']) ?>">
      <input type="hidden" name="action" value="grant">
      <input type="hidden" name="target" value="<?= html($key) ?>">
      <input type="hidden" name="allow" value="<?= 1 - $row['allowed'] ?>">
      <label class="field">変更理由（必須）<input id="reason-<?= html($key) ?>" name="reason" required maxlength="100" value="<?= html($retry ? ($input['reason'] ?? '') : '') ?>"></label>
      <?php if (!$row['allowed']): ?>
        <label class="field">終了条件（必須）<input id="end_condition-<?= html($key) ?>" name="end_condition" required maxlength="100" value="<?= html($retry ? ($input['end_condition'] ?? '') : '') ?>"></label>
      <?php endif ?>
      <label><input type="checkbox" name="confirm" value="1" required> 所管・職員と<?= html($operation) ?>内容を確認しました</label>
      <button>削除・復元の権限を<?= html($operation) ?></button>
    </form>
  </details>
<?php endforeach ?>
