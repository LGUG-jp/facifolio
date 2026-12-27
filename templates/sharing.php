<?php
declare(strict_types=1);
?>
<a href="/?page=master-settings">分類と追加項目の設定へ戻る</a>
<?php if ($v['shareSaved']): ?>
  <p class="success" role="status"><?= html($v['shareSaved']) ?> 件の設定を取り込みました。</p>
<?php endif ?>
<p>公園と共通の有効な分類・項目定義を JSON で受け渡せます。人物、委託先、部署独自の設定、台帳の内容は含みません。</p>
<p>1 ファイルにつき 400 件、512 KiB までです。種別ごとの項目は対象種別も、地域は親地域も選んでください。</p>
<form class="fields" action="/?page=sharing" method="post" enctype="multipart/form-data">
  <?php csrfInput() ?>
  <div class="field">
    <label for="share_file">取り込む設定ファイル<span class="required">必須</span></label>
    <input type="file" accept=".json" name="package" id="share_file" required
      <?php if ($error): ?>aria-invalid="true" aria-describedby="share-error"<?php endif ?>>
    <?php if ($error): ?><strong class="invalid" id="share-error"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </div>
  <button name="action" value="preview">取り込む前に差分を確認</button>
</form>
<form class="fields" method="post" action="/?page=sharing">
  <?php csrfInput() ?>
  <h2>書き出す設定</h2>
  <p>名称や選択肢に個人名などが入っていないことを確認してください。</p>
  <?php foreach ($v['shareItems'] as $i => $row): ?>
    <div class="choice">
      <input id="item-<?= $i ?>" name="include_<?= hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)) ?>" type="checkbox">
      <label for="item-<?= $i ?>"><?= html(MASTER_SETTING_KINDS[$row['kind']] . ' ／ ' . $row['name']) ?>
        <small><?= html($row['key']) ?></small>
        <?php if (!empty($row['options'])): ?>（<?= html(implode('、', $row['options'])) ?>）<?php endif ?>
      </label>
    </div>
  <?php endforeach ?>
  <button name="action" value="export">選んだ設定を書き出す</button>
</form>
<?php if (isset($v['preview'])): ?>
  <dialog open class="sheet" aria-labelledby="diff">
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
      <p>選ばなかった設定と既存値は変わりません。新規の必須項目は対象台帳の未入力一覧に反映します。</p>
      <?php foreach ($v['preview']['plan'] as $i => $entry):
        $row = $entry['row']; ?>
        <div class="choice">
          <input id="take-<?= $i ?>" type="checkbox" name="take_<?= $i ?>" <?= isset($v['selection']["take_$i"]) ? 'checked' : '' ?> <?= $entry['action'] === 'skip' ? 'disabled' : '' ?>>
          <label for="take-<?= $i ?>"><?= html(MASTER_SETTING_KINDS[$row['kind']]) ?> ／
            <?php if ($entry['previous'] !== null): ?><?= html($entry['previous']) ?> → <?php endif ?>
            <?= html($row['name']) ?>（<?= html($entry['reason']) ?>）
            <small><?= html($row['key']) ?></small>
            <?php if ($row['kind'] === 'field'): ?>
              <?= $row['target_entity'] === 'facility' ? '公園' : '設備' ?> ／ <?= html($entry['reference_name'] ?? $row['target'] ?? '全種別') ?>
              ／ <?= html(MASTER_FIELD_TYPES[$row['data_type']] . ' ' . $row['unit']) ?>
              <?php if ($row['value_state_mode'] === 'extended'): ?>（不明・なしも使用）<?php endif ?>
              ／ <?= $row['is_required'] ? '必須' : '任意' ?> <?= html(implode('、', $row['options'])) ?>
              <?php if ($entry['action'] === 'add' && $row['is_required']): ?>
                <?= $entry['departments'] ? '閲覧範囲の未入力 ' . $entry['impact']['うち未入力'] . ' 件' : '台帳の閲覧権限がないため件数は非表示です。' ?>
              <?php endif ?>
            <?php elseif ($row['kind'] === 'equipment_type'): ?>
              移設元の記録は<?= html(EQUIPMENT_RULE_LABELS[$row['transfer_rule']] ?? '未設定') ?>
            <?php elseif (isset($row['parent'])): ?>
              親地域 <?= html($row['parent']) ?>
            <?php endif ?>
          </label>
        </div>
      <?php endforeach ?>
      <p class="alert" id="busy" tabindex="-1" hidden>処理中です。少し待ってから再試行してください。</p>
      <p class="alert" id="unknown" tabindex="-1" hidden>応答がありません。設定を確認してからファイルを選び直してください。</p>
      <div class="actions">
        <button name="action" value="revise" class="secondary">取り込まずに戻る</button>
        <button name="action" value="apply">選んだ設定を取り込む</button>
      </div>
    </form>
  </dialog>
<?php endif ?>
