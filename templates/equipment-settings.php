<?php
declare(strict_types=1);

require __DIR__ . '/grant-controls.php';
$settings = $v['settings'];
?>
<a href="/?page=domains">利用領域に戻る</a>
<?php if ($v['settingsSaved'] ?? false): ?>
  <p class="success" role="status"><?= match ($page) {
    'work-settings' => '作業日誌の権限',
    'csv-settings' => '台帳のCSV新規登録・更新・出力権限',
    'utility-settings' => '光熱費の一括新規登録権限',
    'budget-settings' => '予算の権限',
    'maintenance-settings' => '維持管理の訂正・取消権限',
    'projects-settings' => '工事の訂正・取消権限',
    default => '設備設定',
  } ?>を保存しました。</p>
<?php endif ?>
<p>変更する項目を開いて保存します。他の欄の入力は保存されません。</p>
<?php if (isset($settings['targets']['grant'])): ?>
<div class="heading">
  <h2>自治体共通｜設備種別と移設元の記録</h2>
  <a class="button" href="/?page=equipment-type">設備種別を追加</a>
</div>
<p>未設定の種別は新設のみ登録できます。「任意」で移設元を省略した場合や「不要」の場合、過去の個体とのつながりはたどれません。</p>
<p>設定は全所管の今後の移設登録に適用します。既存の設備や移設元の参照、履歴は変更しません。</p>
<?php if ($settings['usage'] === null): ?>
  <p>台帳の閲覧権限がないため、登録件数は表示しません。</p>
<?php else: ?>
  <p>件数は閲覧できる所管のみで、撤去済みを含みます。</p>
<?php endif ?>
<?php if (!$settings['types']): ?><p>設定できる設備種別はありません。</p><?php endif ?>
<?php foreach ($settings['types'] as $type):
  $id = $type['id'];
  $field = "rule-$id";
  $submitted = ($input['action'] ?? '') === 'rule' && ($input['type_master_id'] ?? '') === (string) $id;
  $usage = $settings['usage'][$id] ?? null;
  ?>
  <details class="defaults"<?= $submitted ? ' open id="grant-review" tabindex="-1"' : '' ?>>
    <summary><?= html($type['name']) ?> ／ <?= $type['active'] ? '移設元の記録：' . html(EQUIPMENT_RULE_LABELS[$type['transfer_rule']] ?? '未設定') : '無効' ?></summary>
    <p><a href="/?page=equipment-type&amp;type_master_id=<?= html($id) ?>">名称・表示順・利用状態を編集</a></p>
    <?php if (!$type['active'] && $submitted): ?>
      <p class="review">送信した設定：<?= html(EQUIPMENT_RULE_LABELS[$input['transfer_rule'] ?? ''] ?? '未選択') ?>。無効な種別には設定できません。</p>
    <?php endif ?>
    <?php if ($type['active']): ?>
    <form method="post" action="/?page=<?= html($page) ?>" class="fields">
      <?php csrfInput() ?>
      <input type="hidden" name="action" value="rule">
      <input type="hidden" name="type_master_id" value="<?= html($id) ?>">
      <input type="hidden" name="expected_version" value="<?= html($type['version']) ?>">
      <?php if ($submitted && $error?->status === 409): ?>
        <p class="review">送信した設定：<?= html(EQUIPMENT_RULE_LABELS[$input['transfer_rule'] ?? ''] ?? '未選択') ?>。現在：<?= html(EQUIPMENT_RULE_LABELS[$type['transfer_rule']] ?? '未設定') ?></p>
      <?php endif ?>
      <?php if ($settings['usage'] !== null): ?>
        <p>登録済み設備：<?= html(groupDigits($usage['total'] ?? 0)) ?>件（うち移設元の記録がない移設：<?= html(groupDigits($usage['missing'] ?? 0)) ?>件）</p>
      <?php endif ?>
      <div class="field">
        <label for="<?= html($field) ?>"><?= html($type['name']) ?>の移設元の記録<span class="required">必須</span></label>
        <select id="<?= html($field) ?>" name="transfer_rule" required<?php $invalid($field) ?>>
          <option value="">変更後の設定を選択</option>
          <?php foreach (EQUIPMENT_RULE_LABELS as $value => $label): ?>
            <option value="<?= html($value) ?>"<?= $submitted && $error?->status !== 409 && ($input['transfer_rule'] ?? '') === $value ? ' selected' : '' ?>><?= html($label) ?></option>
          <?php endforeach ?>
        </select>
        <?php $message($field) ?>
      </div>
      <?php $confirmation("confirm-$field", '全所管の今後の移設登録に適用することを確認しました') ?>
      <div class="actions"><button><?= html($type['name']) ?>の設定を保存</button></div>
    </form>
    <?php endif ?>
  </details>
<?php endforeach ?>
<?php endif ?>
<?php foreach ($settings['targets'] as $action => $targets):
  $permission = EQUIPMENT_GRANTS[$action]['label'];
  ?>
<h2>職員ごとの<?= html($permission) ?></h2>
<?php if ($action === 'grant'): ?>
<p>表示した部署が所管する公園間での設備移設（移設元の撤去を含む）を許可または解除します。保存後すぐに反映します。</p>
<?php elseif ($action === 'work-confirmation-grant'): ?>
<p>履歴から分からない当時の所管や設備種別を、原資料の参照番号とともに登録できます。日誌の訂正には別に訂正資格が必要です。</p>
<?php elseif (EQUIPMENT_GRANTS[$action]['table'] === 'history_import_grants'): ?>
<p>この部署と業務の履歴移行だけを許可します。原資料の確認、一括登録、訂正や取消に必要な資格は別に設定してください。</p>
<?php elseif ($action === 'facility-csv-grant'): ?>
<p>表示した部署の既存施設について、追加項目のCSV更新だけを許可します。</p>
<?php elseif ($action === 'equipment-import-grant'): ?>
<p>表示した部署で設備をCSVから新設できます。別途、公園のCSV新規登録権限と設備の編集権限が必要です。</p>
<?php elseif ($action === 'facility-import-grant'): ?>
<p>表示した部署への施設のCSV新規登録だけを許可します。公園の取込や施設の帳票出力とは別に設定します。</p>
<?php elseif ($action === 'park-import-grant'): ?>
<p>表示した部署への公園のCSV新規登録だけを許可します。既存の公園を更新する許可とは別です。</p>
<?php elseif ($action === 'park-csv-grant'): ?>
<p>表示した部署の既存の公園について、追加項目のCSV更新を許可します。新規登録や施設の更新は対象外です。</p>
<?php elseif (in_array($action, ['park-report-grant', 'facility-report-grant'], true)): ?>
<p>閲覧者に、表示した部署の<?= html(DOMAIN_NAMES[EQUIPMENT_GRANTS[$action]['domain'] ?? 'park']) ?>台帳からの帳票用CSV出力を許可します。編集できる職員は追加の許可なしで出力できます。</p>
<?php elseif (EQUIPMENT_GRANTS[$action]['feature'] === 'budget'): ?>
<p>表示した部署で<?= str_ends_with($action, '-cancel') ? '予算の取消' : '複数行の一括登録' ?>を許可します。複数行をまとめて取り消すには、両方の権限が必要です。</p>
<?php elseif (EQUIPMENT_GRANTS[$action]['feature'] === 'projects'): ?>
<p>表示した部署で、工事の中止、契約額の変更、完了記録の訂正、既存の修繕との関連付け、支払の訂正・取消を許可します。操作ごとに理由が必要です。修繕の訂正や関連付けには、修繕の訂正権限も必要です。</p>
<?php elseif (EQUIPMENT_GRANTS[$action]['feature'] === 'maintenance'): ?>
<p>表示した部署で、維持管理の予定の中止、契約額の変更、契約の取消、支払の訂正・取消を許可します。操作ごとに理由の記入が必要です。</p>
<?php elseif (EQUIPMENT_GRANTS[$action]['feature'] === 'utility'): ?>
<p>表示した部署が所管する<?= html(DOMAIN_NAMES[EQUIPMENT_GRANTS[$action]['domain'] ?? 'park']) ?>の光熱費を月ごとに表から一括登録できます。個別入力の権限や原資料確認の資格は変わりません。</p>
<?php elseif ($action === 'work-batch-grant'): ?>
<p>表示した部署の公園で日誌の表入力と複数セルの貼り付けを許可します。</p>
<?php elseif ($action === 'work-correction-grant'): ?>
<p>指定した公園・年度の日誌の訂正と取消を許可します。対象を変更するには一度解除してください。</p>
<?php else: ?>
<p>表示した部署が所管する公園の過去の点検を登録するとき、原資料で確認した当時の情報を「確認済み」として登録する資格です。移設権限とは別に設定し、保存後すぐに反映します。</p>
<?php endif ?>
<p>終了条件を記入しても自動では解除されません。担当終了や期限到来時に付与責任者が解除してください。理由と終了条件は監査記録に残るため、個人名や秘密情報は記入しないでください。</p>
<?php if (!$targets): ?><p>権限を変更できる職員はいません。</p><?php endif ?>
<?php foreach ($targets as $target):
  $userId = $target['user_id'];
  $department = $target['department_id'];
  $suffix = "$action-$userId-$department";
  $operation = $target['allowed'] ? '解除' : '許可';
  $submitted = ($input['action'] ?? '') === $action && ($input['user_id'] ?? '') === (string) $userId
    && ($input['department_id'] ?? '') === (string) $department;
  ?>
  <details class="defaults"<?= $submitted ? ' open id="grant-review" tabindex="-1"' : '' ?>>
    <?php $grantSummary($target, $permission, (bool) $target['allowed']) ?>
    <form method="post" action="/?page=<?= html($page) ?>" class="fields">
      <?php csrfInput() ?>
      <input type="hidden" name="action" value="<?= html($action) ?>">
      <input type="hidden" name="user_id" value="<?= html($userId) ?>">
      <input type="hidden" name="department_id" value="<?= html($department) ?>">
      <input type="hidden" name="allow" value="<?= $target['allowed'] ? '0' : '1' ?>">
      <input type="hidden" name="revision" value="<?= html($target['revision']) ?>">
      <?php if ($submitted && ($input['revision'] ?? '') !== $target['revision']): ?>
        <p class="alert">送信時の操作：<?= ($input['allow'] ?? '') === '1' ? '許可' : '解除' ?>。現在の操作は「<?= html($operation) ?>」です。対象と理由を再確認してください。</p>
      <?php endif ?>
      <?php if ($action === 'work-correction-grant'): ?>
        <?php if ($target['allowed']): ?>
          <p>対象の台帳ID <?= html($target['facility_id']) ?> ／ <?= html($target['fiscal_year']) ?>年度</p>
          <?php if ($submitted && isset($input['facility_id'], $input['fiscal_year'])): ?>
            <p>送信時の台帳ID <?= html($input['facility_id']) ?> ／ <?= html($input['fiscal_year']) ?>年度</p>
          <?php endif ?>
        <?php else: ?>
          <?php foreach (['facility_id' => '公園の台帳ID', 'fiscal_year' => '作業年度（西暦4桁）'] as $name => $label):
            $field = $submitted ? $name : "$name-$suffix"; ?>
            <div class="field">
              <label for="<?= html($field) ?>"><?= html($label) ?><span class="required">必須</span></label>
              <input id="<?= html($field) ?>" name="<?= html($name) ?>" inputmode="numeric" value="<?= html($submitted ? ($input[$name] ?? '') : '') ?>" required<?php $invalid($field) ?>>
              <?php $message($field) ?>
            </div>
          <?php endforeach ?>
        <?php endif ?>
      <?php endif ?>
      <?php $grantReasons($submitted ? '' : $suffix, $submitted, true) ?>
      <?php $confirmation("confirm-$suffix", "申請者と対象職員の本人確認を行い、{$operation}の範囲と終了条件を確認しました") ?>
      <div class="actions"><button<?= $target['allowed'] ? ' class="revoke"' : '' ?>>部署ID <?= html($department) ?> ／ <?= html($target['login']) ?>の<?= html($permission) ?>を<?= html($operation) ?>する</button></div>
    </form>
  </details>
<?php endforeach ?>
<?php endforeach ?>
