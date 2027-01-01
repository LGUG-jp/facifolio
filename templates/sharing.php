<?php
declare(strict_types=1);
?>
<a href="/?page=master-settings">分類と追加項目の設定へ戻る</a>
<?php if ($v['shareSaved']): ?>
  <p class="success" role="status"><?= html(groupDigits($v['shareSaved'])) ?> 件の設定を取り込みました。</p>
<?php endif ?>
<div class="sharing">
<p>名称や選択肢にも個人名や秘密情報を含めないでください。</p>
<details>
  <summary>書式ガイド（JSON・共有範囲）</summary>
  <p>1ファイル400件、512 KiBまで。公園・共通の有効な分類と公園の追加項目を共有できます。</p>
  <p>人物、委託先、部署独自の設定、台帳、履歴、アカウント、権限、添付、秘密情報は対象外です。</p>
</details>
<?php $fileError = $error && ($_POST['action'] ?? '') === 'preview'; ?>
<form class="fields" action="/?page=sharing" method="post" enctype="multipart/form-data">
  <h2>受け取った設定を取り込む</h2>
  <?php csrfInput() ?>
  <div class="field">
    <label for="share_file">取り込む設定ファイル<span class="required">必須</span></label>
    <input type="file" accept=".json" name="package" id="share_file" required
      <?php if ($fileError): ?>aria-invalid="true" aria-describedby="share-error"<?php endif ?>>
    <?php if ($fileError): ?><strong class="invalid" id="share-error"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </div>
  <button name="action" value="preview">取り込む前に差分を確認</button>
</form>
<form class="fields" method="post" action="/?page=sharing">
  <?php csrfInput() ?>
  <h2>手元の設定を書き出す</h2>
  <?php if (!$v['shareItems']): ?>
    <p>書き出せる設定はありません。</p>
  <?php else: ?>
  <p>種別ごとの項目は対象種別も、地域は親地域も選んでください。</p>
  <div class="share-list" tabindex="0" role="region" aria-label="書き出す設定">
  <?php foreach ($v['shareItems'] as $i => $row):
    $name = 'include_' . hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)); ?>
    <div class="choice">
      <input id="item-<?= $i ?>" name="<?= $name ?>" type="checkbox" <?= isset($_POST[$name]) ? 'checked' : '' ?>>
      <label for="item-<?= $i ?>"><?= html(MASTER_SETTING_KINDS[$row['kind']] . ' ／ ' . $row['name']) ?>
        <small><?= html($row['key']) ?></small>
        <small><?= html(shareDetails($row)) ?></small>
      </label>
    </div>
  <?php endforeach ?>
  </div>
  <div class="actions">
    <output></output>
    <button name="action" value="export">選んだ設定を書き出す</button>
  </div>
  <?php endif ?>
</form>
</div>
<?php if (isset($v['preview'])): ?>
  <dialog open class="sheet share-diff" aria-labelledby="diff">
    <h2 id="diff">取り込む設定を選択</h2>
    <form class="fields" method="post" action="/?page=sharing" data-page="sharing" data-success="/?page=sharing">
      <?php csrfInput() ?>
      <input type="hidden" name="nonce" value="<?= html($v['preview']['nonce']) ?>">
      <?php if ($error): ?>
        <p class="alert" tabindex="-1" role="alert" autofocus>
          <?php if ($error->status === 500): ?>
            <?= html($error->getMessage()) ?> 保存結果を確認し、解決しない場合は管理者に障害識別子 <code><?= html(requestId()) ?></code> をお知らせください。
          <?php elseif (str_starts_with($error->field, 'take-')): ?>
            <a href="#<?= html($error->field) ?>"><?= html($error->getMessage()) ?></a>
          <?php else: ?>
            <?= html($error->getMessage()) ?>
          <?php endif ?>
        </p>
      <?php endif ?>
      <p>選んだ行だけを取り込みます。新しい親地域や対象種別も先に選んでください。新規の必須項目は台帳の未入力一覧に反映します。</p>
      <div class="share-list" data-share-choices tabindex="0" role="region" aria-label="取込前の差分">
        <table>
          <thead><tr><th scope="col">対象・キー</th><th scope="col">現在の設定</th><th scope="col">取込候補（ファイル）</th><th scope="col">取り込む内容</th></tr></thead>
          <tbody>
          <?php foreach ($v['preview']['plan'] as $i => $entry):
            $row = $entry['row'];
            $invalid = $error?->field === "take-$i"; ?>
            <tr>
              <th scope="row"><?= html(MASTER_SETTING_KINDS[$row['kind']]) ?><small><?= html($row['key']) ?></small></th>
              <td><?= html($entry['previous'] ?? '該当なし') ?>
                <?php if ($entry['retained'] !== null): ?><small>現在の設定を維持　<?= html($entry['retained']) ?></small><?php endif ?>
              </td>
              <td id="candidate-<?= $i ?>"><?= html($row['name']) ?><small><?= html(shareDetails($row)) ?></small>
                <?php if (isset($entry['reference_name'])): ?><small>参照先の名称　<?= html($entry['reference_name']) ?></small><?php endif ?>
                <?php if ($row['kind'] === 'field' && $entry['action'] === 'add' && $row['is_required']): ?>
                  <?= $entry['departments'] ? '閲覧範囲の未入力 ' . html(groupDigits($entry['impact']['うち未入力'])) . ' 件' : '台帳の閲覧権限がないため件数は非表示です。' ?>
                <?php endif ?>
              </td>
              <td>
                <?php if ($entry['action'] === 'skip'): ?>
                  <strong>変更しない</strong><small><?= html($entry['reason']) ?></small>
                <?php else: ?>
                  <div class="choice">
                    <input id="take-<?= $i ?>" type="checkbox" name="take_<?= $i ?>" <?= isset($v['selection']["take_$i"]) ? 'checked' : '' ?>
                      aria-describedby="candidate-<?= $i ?><?= $invalid ? ' take-error' : '' ?>" <?= $invalid ? 'aria-invalid="true"' : '' ?>>
                    <label for="take-<?= $i ?>"><?= html($entry['reason']) ?></label>
                    <?php if ($invalid): ?><strong class="invalid" id="take-error"><?= html($error->getMessage()) ?></strong><?php endif ?>
                  </div>
                <?php endif ?>
              </td>
            </tr>
          <?php endforeach ?>
          </tbody>
        </table>
      </div>
      <p class="alert" id="busy" tabindex="-1" hidden>処理中です。少し待ってから再試行してください。</p>
      <p class="alert" id="unknown" tabindex="-1" hidden>応答がありません。設定を確認してからファイルを選び直してください。</p>
      <div class="actions">
        <output></output>
        <button name="action" value="revise" class="secondary" <?= !$error ? 'autofocus' : '' ?>>取り込まずに戻る</button>
        <button name="action" value="apply">選んだ設定を取り込む</button>
      </div>
    </form>
  </dialog>
<?php endif ?>
