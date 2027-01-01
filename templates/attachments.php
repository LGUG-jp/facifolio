<?php
declare(strict_types=1);

$state = $v['attachments'];
$facility = $state['facility'];
$subject = $state['subject'];
$area = DOMAIN_NAMES[$facility['domain']];
$actionUrl = '/?page=attachments' . ($facility['domain'] === 'facility' ? '&domain=facility' : '');
$url = '/?page=attachments' . ledgerSuffix($state['back']);
if (isset($v['plan'])) {
  require __DIR__ . '/plan-markers.php';
  return;
}
$deleted = $state['deleted'];
$fileSize = static function (int $bytes, bool $approximate = false): string {
  if ($bytes < 1000) return $bytes . ' B';
  [$scale, $unit, $digits] = $bytes >= 1000000 ? [1000000, 'MB', 6] : [1000, 'KB', 3];
  // 登録可否を判断する上限は、1バイト単位で正確に示す。
  $rounded = $approximate && $bytes % intdiv($scale, 10) !== 0;
  $value = number_format($bytes / $scale, $rounded ? 1 : $digits);
  return ($rounded ? '約' : '') . rtrim(rtrim($value, '0'), '.') . ' ' . $unit;
};
$fields = static function (string $action, ?array $row = null) use ($state): void {
  csrfInput();
  $values = $state['back'] + ['key' => newKey(), 'action' => $action];
  if ($state['subject']['target'] !== null) $values['target_version'] = $state['subject']['version'];
  if ($row) $values += ['attachment_id' => $row['id'], 'version' => $row['version']];
  foreach ($values as $name => $value): ?>
    <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <div class="alert" role="alert" tabindex="-1" hidden></div>
  <?php
};
?>
<div class="media-bar">
  <h2 id="media-park"><?= html($facility['department']) ?> ／ <?= html($area) ?> ID <?= html($facility['id']) ?>：<?= html($facility['name']) ?>
    <?php if ($subject['target'] !== null): ?><br><span id="media-subject"><?= html($subject['label']) ?></span><?php endif ?></h2>
  <a class="button secondary" href="<?= html('/?page=' . $state['detail']) ?>"><?= html($area) ?>台帳の詳細に戻る</a>
</div>
<?php if ($state['saved'] && ($state['saved']['facility'] ?? null) === $facility['id']
    && $state['saved']['type'] === $subject['type'] && $state['saved']['target'] === $subject['target']): ?>
  <p class="success" role="status">添付 ID <?= html($state['saved']['id']) ?> の<?= html(['create' => '登録', 'replace' => '差替え', 'delete' => '削除', 'restore' => '復元'][$state['saved']['action']]) ?>を受け付けました。</p>
<?php endif ?>
<template id="attachments-unknown">
  <span data-save-unknown>保存結果がわかりません。<a href="<?= html($url) ?>" target="_blank" rel="noopener">別のタブで一覧を確認</a>し、未反映の場合に限り 24 時間以内に同じ内容で再送してください。</span>
</template>
<?php if (!$state['write']): ?>
  <p>閲覧のみ。添付の登録・変更はできません。</p>
<?php elseif (!$deleted): ?>
  <section class="media-new">
    <h2>写真・図面を新規登録</h2>
    <form action="<?= html($actionUrl) ?>" method="post" enctype="multipart/form-data" class="media-form" data-attachment>
      <?php $fields('create') ?>
      <label class="field" for="attachment_kind">区分（必須）<select name="attachment_kind" id="attachment_kind">
        <?php foreach (ATTACHMENT_KINDS as $kind => $label): ?><option value="<?= html($kind) ?>" data-limit="<?= html($state['limits'][$kind . '_bytes']) ?>"><?= html($label) ?></option><?php endforeach ?>
      </select></label>
      <label class="field" for="file">ファイル（必須）<input type="file" name="file" id="file" accept=".jpg,.jpeg,.png,.pdf" aria-describedby="file-limits" required></label>
      <button>この<?= $subject['target'] === null ? html($area) : '対象' ?>に登録</button>
    </form>
    <p id="file-limits">
      <span id="photo-limit">写真：JPEG・PNG（<?= html($fileSize($state['limits']['photo_bytes'])) ?>まで）</span> ／
      <span id="drawing-limit">図面：PDF・JPEG・PNG（<?= html($fileSize($state['limits']['drawing_bytes'])) ?>まで）</span>
    </p>
  </section>
<?php endif ?>
<div class="media-bar">
<h2 id="attachments" tabindex="-1"><?= $deleted ? '削除済みの添付' : '登録済みの添付' ?>（<?= html(groupDigits(count($state['rows']))) ?>件）</h2>
<?php if ($state['remove']): ?>
  <a href="<?= html($url . ($deleted ? '' : '&deleted=1')) ?>"><?= $deleted ? '通常の一覧に戻る' : '削除済みの添付を確認・復元' ?></a>
<?php endif ?>
</div>
<?php if ($state['remove']): ?>
  <p id="media-unavailable">確認画面を読み込めない場合は、削除・復元はできません。</p>
  <dialog class="sheet" id="media-confirm" aria-labelledby="media-question" aria-describedby="media-target media-impact">
    <h2 id="media-question"><?= $deleted ? '添付を復元しますか' : '添付を削除しますか' ?></h2>
    <p id="media-target"></p>
    <p id="media-impact"><?= $deleted ? '添付一覧に現行版を再表示し、原本をダウンロードできるようにします。' : '添付一覧から非表示になり、原本も取得できなくなります。削除済みの一覧から復元できます。' ?></p>
    <form method="dialog" class="actions">
      <button class="secondary" value="cancel" autofocus>キャンセル</button>
      <button class="<?= $deleted ? '' : 'media-danger' ?>" value="confirm"><?= $deleted ? '復元する' : '削除済みに移す' ?></button>
    </form>
  </dialog>
<?php endif ?>
<?php if (!$state['rows']): ?><p class="empty">該当する添付はありません。</p><?php endif ?>
<?php foreach ($state['rows'] as $row):
  $id = $row['id'];
  $file = $url . '&attachment_id=' . $id . '&revision=' . $row['current_revision'];
  ?>
  <section class="media-item" id="attachment-<?= html($id) ?>" tabindex="-1">
    <?php if (!$deleted && $row['mime_type'] !== 'application/pdf'): ?>
      <img loading="lazy" src="<?= html($file . '&file=thumbnail') ?>" alt="<?= html($row['original_filename']) ?> の縮小画像">
    <?php endif ?>
    <div class="media-info">
      <h3><span><?= html(ATTACHMENT_KINDS[$row['attachment_kind']]) ?> ／ 添付 ID <?= html($id) ?> ／ 第 <?= html($row['current_revision']) ?> 版</span> <?= html($row['original_filename']) ?></h3>
      <p><strong><?= $deleted ? '削除済み' : '利用中' ?></strong> ／ <?= html($fileSize($row['size_bytes'], true)) ?> ／ <?= html($row['created_at']) ?></p>
    </div>
    <?php if ($deleted): ?>
      <p>削除日時：<?= html($row['deleted_at']) ?> ／ 理由：<?= html($row['delete_reason']) ?></p>
      <form action="<?= html($actionUrl) ?>" method="post" class="media-form" data-attachment>
        <?php $fields('restore', $row) ?>
        <button aria-haspopup="dialog" disabled>添付 ID <?= html($id) ?> の復元を確認</button>
      </form>
    <?php else: ?>
      <?php if ($state['plans'] && $row['attachment_kind'] === 'drawing' && $row['mime_type'] !== 'application/pdf'): ?>
        <a class="button secondary" href="<?= html($url . '&plan=' . $id . '&revision=' . $row['current_revision']) ?>">設備の位置を開く</a>
      <?php endif ?>
      <a href="<?= html($file . '&file=original') ?>" download aria-label="添付 ID <?= html($id) ?> の原本をダウンロード">原本をダウンロード</a>
      <?php if ($row['current_revision'] > 1): ?>
        <details>
          <summary>添付 ID <?= html($id) ?> の旧版を確認</summary>
          <ul>
          <?php for ($revision = $row['current_revision'] - 1; $revision > 0; $revision--): ?>
            <li><a href="<?= html($url . '&attachment_id=' . $id . '&file=previous&revision=' . $revision) ?>" download>第 <?= html($revision) ?> 版の原本</a></li>
          <?php endfor ?>
          </ul>
        </details>
      <?php endif ?>
      <?php if ($state['write']): ?>
        <a href="<?= html($file . '&file=export') ?>" download aria-label="添付 ID <?= html($id) ?> の現行版を対象ID付きで持ち出す">対象ID付きで持ち出す</a>
        <details>
          <summary aria-label="添付 ID <?= html($id) ?> を差し替える">差し替える</summary>
          <?php $limit = $state['limits'][$row['attachment_kind'] . '_bytes']; ?>
          <form action="<?= html($actionUrl) ?>" method="post" enctype="multipart/form-data" class="media-form" data-attachment>
            <?php $fields('replace', $row) ?>
            <label class="field" for="file-<?= html($id) ?>">差替えファイル（必須）<input type="file" name="file" id="file-<?= html($id) ?>" data-limit="<?= html($limit) ?>" aria-describedby="<?= html($row['attachment_kind']) ?>-limit" required accept=".jpg,.jpeg,.png<?= $row['attachment_kind'] === 'drawing' ? ',.pdf' : '' ?>"></label>
            <button>旧版を残して差し替える</button>
          </form>
        </details>
      <?php endif ?>
      <?php if ($state['remove']): ?>
        <details>
          <summary aria-label="添付 ID <?= html($id) ?> を削除する">削除する</summary>
          <form action="<?= html($actionUrl) ?>" method="post" class="media-form" data-attachment>
            <?php $fields('delete', $row) ?>
            <label class="field" for="reason-<?= html($id) ?>">削除理由（必須）<input name="reason" id="reason-<?= html($id) ?>" type="text" maxlength="200" required></label>
            <button class="secondary" aria-haspopup="dialog" disabled>削除を確認</button>
          </form>
        </details>
      <?php endif ?>
    <?php endif ?>
  </section>
<?php endforeach ?>
