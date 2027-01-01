<?php
declare(strict_types=1);

require __DIR__ . '/grant-controls.php';
$state = $v['attachmentSettings'];
?>
<a href="/?page=domain-settings">領域・部署と権限の設定に戻る</a>
<div class="heading">
  <h2>自治体共通の上限（1ファイル当たり）</h2>
  <?php guideButton('attachment-limit-guide', '上限の適用範囲', '変更後の上限は新規登録と差替えに適用します。既存の版の閲覧・復元は制限しません。') ?>
</div>
<form class="fields" method="post" action="/?page=attachment-settings"<?= ($input['action'] ?? '') === 'limits' ? ' id="grant-review" tabindex="-1"' : '' ?>>
  <?php csrfInput() ?>
  <input type="hidden" name="revision" value="<?= html($state['revision']) ?>">
  <input type="hidden" name="action" value="limits">
  <?php foreach (ATTACHMENT_KINDS as $kind => $label): $field = $kind . '_bytes'; ?>
    <div class="field">
      <label for="<?= html($field) ?>"><?= html($label) ?>（バイト）<span class="required">必須</span></label>
      <small>現在：<?= html(number_format($state['limits'][$field])) ?> バイト</small>
      <input type="text" inputmode="numeric" id="<?= html($field) ?>" name="<?= html($field) ?>" value="<?= html($input[$field] ?? $state['limits'][$field]) ?>" required<?php $invalid($field) ?>>
      <?php $message($field) ?>
    </div>
  <?php endforeach ?>
  <?php $confirmation('confirm-limits', '写真と図面の現在の上限と変更内容を確認しました') ?>
  <div class="actions"><button>上限を保存</button></div>
</form>
<h2>職員ごとの添付の削除・復元</h2>
<p>所管部署ごとに、公園と施設を分けて許可します。自分には設定できません。</p>
<?php if (!$state['targets']): ?><p class="empty">対象の職員がいません。</p><?php endif ?>
<?php foreach ($state['targets'] as $key => $row):
  $retry = ($input['action'] ?? '') === 'grant' && ($input['target'] ?? '') === $key;
  $operation = $row['allowed'] ? '解除' : '許可'; ?>
  <details class="defaults"<?= $retry ? ' open id="grant-review" tabindex="-1"' : '' ?>>
    <?php $grantSummary($row, DOMAIN_NAMES[$row['domain']] . 'の添付の削除・復元', (bool) $row['allowed']) ?>
    <form class="fields" method="post" action="/?page=attachment-settings">
      <?php csrfInput() ?>
      <input type="hidden" name="revision" value="<?= html($state['revision']) ?>">
      <input type="hidden" name="action" value="grant">
      <input type="hidden" name="target" value="<?= html($key) ?>">
      <input type="hidden" name="allow" value="<?= 1 - $row['allowed'] ?>">
      <?php if ($retry && $error?->status === 409): ?>
        <p class="review">送信時の操作：<?= ($input['allow'] ?? '') === '1' ? '許可' : '解除' ?>。現在の操作：<?= html($operation) ?></p>
        <?php if ($row['allowed'] && isset($input['end_condition'])): ?><p>送信時の終了条件：<?= html($input['end_condition']) ?></p><?php endif ?>
      <?php endif ?>
      <?php $grantReasons($key, $retry, true, !$row['allowed']) ?>
      <?php $confirmation("confirm-$key", "領域・所管・職員と{$operation}内容を確認しました") ?>
      <div class="actions"><button<?= $row['allowed'] ? ' class="revoke"' : '' ?>><?= html(DOMAIN_NAMES[$row['domain']]) ?> ／ 部署ID <?= html($row['department_id']) ?> ／ <?= html($row['login']) ?>の削除・復元の権限を<?= html($operation) ?></button></div>
    </form>
  </details>
<?php endforeach ?>
<?php if ($error && ($input['action'] ?? '') === 'grant' && !isset($state['targets'][$input['target'] ?? ''])): ?>
  <p class="review" id="grant-review" tabindex="-1">送信した対象は現在選択できません。変更理由：<?= html($input['reason'] ?? '') ?> ／ 終了条件：<?= html($input['end_condition'] ?? '') ?></p>
<?php endif ?>
