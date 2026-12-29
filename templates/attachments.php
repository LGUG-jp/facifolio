<?php
declare(strict_types=1);

$state = $v['attachments'];
$park = $state['park'];
$url = '/?page=attachments' . ledgerSuffix($state['back']);
$deleted = $state['deleted'];
$fields = static function (string $action, ?array $row = null) use ($state): void {
  csrfInput();
  $values = $state['back'] + ['key' => newKey(), 'action' => $action];
  if ($row) $values += ['attachment_id' => $row['id'], 'version' => $row['version']];
  foreach ($values as $name => $value): ?>
    <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <div class="alert" role="alert" tabindex="-1" hidden></div>
  <?php
};
?>
<p><?= html($park['department']) ?> ／ 公園 ID <?= html($park['id']) ?>：<strong><?= html($park['name']) ?></strong></p>
<a href="<?= html('/?page=' . $state['detail']) ?>">公園台帳の詳細に戻る</a>
<?php if ($state['saved'] && $state['saved']['park'] === $park['id']): ?>
  <p class="success" role="status">添付 ID <?= html($state['saved']['id']) ?> の<?= html(['create' => '登録', 'replace' => '差替え', 'delete' => '削除', 'restore' => '復元'][$state['saved']['action']]) ?>を受け付けました。</p>
<?php endif ?>
<template id="attachments-unknown">
  保存結果がわかりません。<a href="<?= html($url) ?>" target="_blank" rel="noopener">別のタブで一覧を確認</a>し、未反映の場合に限り 24 時間以内に同じ内容で再送してください。
</template>
<?php if (!$state['write']): ?>
  <p>閲覧のみ。添付の登録・変更はできません。</p>
<?php elseif (!$deleted): ?>
  <h2>写真・図面を登録</h2>
  <p>写真は JPEG・PNG（<?= html(number_format($state['limits']['photo_bytes'])) ?> バイトまで）、図面は PDF・JPEG・PNG（<?= html(number_format($state['limits']['drawing_bytes'])) ?> バイトまで）。</p>
  <form action="/?page=attachments" method="post" enctype="multipart/form-data" class="fields" data-attachment>
    <?php $fields('create') ?>
    <label class="field">区分（必須）<select name="attachment_kind" id="attachment_kind">
      <?php foreach (ATTACHMENT_KINDS as $kind => $label): ?><option value="<?= html($kind) ?>" data-limit="<?= html($state['limits'][$kind . '_bytes']) ?>"><?= html($label) ?></option><?php endforeach ?>
    </select></label>
    <label class="field">ファイル（必須）<input type="file" name="file" id="file" accept=".jpg,.jpeg,.png,.pdf" required></label>
    <button>この公園に登録</button>
  </form>
<?php endif ?>
<h2 id="attachments"><?= $deleted ? '削除済みの添付' : '登録済みの添付' ?></h2>
<?php if ($state['remove']): ?>
  <a href="<?= html($url . ($deleted ? '' : '&deleted=1')) ?>"><?= $deleted ? '通常の一覧に戻る' : '削除済みの添付を確認・復元' ?></a>
<?php endif ?>
<?php if (!$state['rows']): ?><p class="empty">該当する添付はありません。</p><?php endif ?>
<?php foreach ($state['rows'] as $row):
  $id = $row['id'];
  $file = $url . '&attachment_id=' . $id . '&revision=' . $row['current_revision'];
  ?>
  <section class="defaults" id="attachment-<?= html($id) ?>">
    <h3><?= html(ATTACHMENT_KINDS[$row['attachment_kind']]) ?> ID <?= html($id) ?>：<?= html($row['original_filename']) ?></h3>
    <p>第 <?= html($row['current_revision']) ?> 版 ／ <?= html(number_format($row['size_bytes'])) ?> バイト ／ <?= html($row['created_at']) ?></p>
    <?php if ($deleted): ?>
      <p>削除日時：<?= html($row['deleted_at']) ?> ／ 理由：<?= html($row['delete_reason']) ?></p>
      <form action="/?page=attachments" method="post" class="fields" data-attachment>
        <?php $fields('restore', $row) ?>
        <button>添付 ID <?= html($id) ?> を復元</button>
      </form>
    <?php else: ?>
      <?php if ($row['mime_type'] !== 'application/pdf'): ?>
        <img class="attachment-preview" loading="lazy" src="<?= html($file . '&file=thumbnail') ?>" alt="<?= html($row['original_filename']) ?> の縮小画像">
      <?php endif ?>
      <p><a href="<?= html($file . '&file=original') ?>">添付 ID <?= html($id) ?> の原本をダウンロード</a></p>
      <?php if ($state['write']): ?>
        <details>
          <summary>添付 ID <?= html($id) ?> を差し替える</summary>
          <form action="/?page=attachments" method="post" enctype="multipart/form-data" class="fields" data-attachment>
            <?php $fields('replace', $row) ?>
            <label class="field">差替えファイル（必須）<input type="file" name="file" id="file-<?= html($id) ?>" data-limit="<?= html($state['limits'][$row['attachment_kind'] . '_bytes']) ?>" required accept=".jpg,.jpeg,.png<?= $row['attachment_kind'] === 'drawing' ? ',.pdf' : '' ?>"></label>
            <button>旧版を残して差し替える</button>
          </form>
        </details>
      <?php endif ?>
      <?php if ($state['remove']): ?>
        <details>
          <summary>添付 ID <?= html($id) ?> を削除する</summary>
          <form action="/?page=attachments" method="post" class="fields" data-attachment>
            <?php $fields('delete', $row) ?>
            <label class="field">削除理由（必須）<input name="reason" id="reason-<?= html($id) ?>" type="text" maxlength="200" required></label>
            <button class="secondary">削除済みに移す</button>
          </form>
        </details>
      <?php endif ?>
    <?php endif ?>
  </section>
<?php endforeach ?>
