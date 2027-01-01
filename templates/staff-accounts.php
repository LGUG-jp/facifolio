<?php
declare(strict_types=1);

$staff = $v['staff'] ?? null;
$q = $v['staffQuery'];
$listUrl = '/?page=staff-accounts&q=' . rawurlencode($q);
$retry = $input['action'] ?? '';
$invalid = static function (string $id) use ($error): void {
  if ($error?->field === $id) echo ' aria-invalid="true" aria-describedby="staff-error"';
};
?>
<nav class="actions" aria-label="職員管理の移動">
  <?php if ($staff): ?><a href="<?= html($listUrl) ?>">職員一覧に戻る</a><?php endif ?>
  <a href="/?page=domain-settings">領域・部署と権限の設定</a>
  <a href="/?page=domains">利用領域に戻る</a>
</nav>
<?php if (isset($v['issuedToken'])): ?>
  <p class="success" role="status"><?= $staff['reset_required'] ? '再設定' : '初回設定' ?>用の一時認証情報を発行しました。</p>
  <h2><?= html($staff['login']) ?>（利用者 ID <?= html($staff['id']) ?>）</h2>
  <p><code id="issued-token"><?= html($v['issuedToken']) ?></code></p>
  <p>この画面で一度だけ表示します。確認済みの本人に個別に渡し、発行から15分以内に「<?= $staff['reset_required'] ? 'パスワード再設定' : '初回パスワード設定' ?>」で使うよう伝えてください。</p>
  <p>受け渡せなかった場合は、本人を確認し直して再発行してください。</p>
  <a href="<?= html($listUrl) ?>&amp;user_id=<?= html($staff['id']) ?>">表示を終えて職員の状態を確認</a>
  <?php return; ?>
<?php endif ?>
<div id="setup-unknown" class="alert" role="alert" tabindex="-1" hidden>処理結果が分かりません。再送せず、職員一覧で利用状態を確認してください。一時認証情報を受け取れなかった場合は本人確認後に再発行してください。</div>
<?php if (!$staff): ?>
  <form method="get" action="/" class="fields">
    <input type="hidden" name="page" value="staff-accounts">
    <div class="field"><label for="q">ログイン名・利用者 ID・所属・利用状態で検索</label>
      <input id="q" type="search" name="q" maxlength="100" value="<?= html($q) ?>"></div>
    <div class="actions"><button>検索</button><a href="/?page=staff-accounts">条件を解除</a><a href="#create">職員の新規発行へ</a></div>
  </form>
  <h2>職員一覧（<?= html(groupDigits(count($v['staffList']))) ?>件）</h2>
  <?php if (!$v['staffList']): ?><p>該当する職員はいません。</p><?php else: ?>
    <ul>
    <?php foreach ($v['staffList'] as $row): ?>
      <li><a href="<?= html($listUrl) ?>&amp;user_id=<?= html($row['id']) ?>"><?= html($row['login']) ?>（利用者 ID <?= html($row['id']) ?>）</a>
        <?= html($row['status']) ?> ／ <?= html($row['units'] ?? '所属なし') ?></li>
    <?php endforeach ?>
    </ul>
  <?php endif ?>
<?php else: ?>
  <?php if ($v['saved']): ?><p class="success" role="status">職員の利用状態と所属を更新しました。</p><?php endif ?>
  <h2><?= html($staff['login']) ?>（利用者 ID <?= html($staff['id']) ?>）・<?= html($staff['status']) ?></h2>
  <?php if (!$staff['units']): ?><p>所属なし</p><?php endif ?>
  <?php foreach ($staff['units'] as $unit => $name): ?>
    <section>
      <h3><?= html($name) ?>（部署 ID <?= html($unit) ?>）</h3>
      <?php if (empty($staff['roles'][$unit])): ?><p>役割なし</p><?php endif ?>
      <?php foreach ($staff['roles'][$unit] ?? [] as $domain => $role): ?>
        <p><?= html(DOMAIN_NAMES[$domain]) ?>：<?= html(STAFF_ROLES[$role]) ?></p>
        <?php foreach ($staff['grants'][$domain][$unit][$staff['id']] ?? [] as $key => $grant): ?>
          <?php if ($grant['allowed']): ?><p>追加：<?= html(EQUIPMENT_GRANTS[$key]['label']) ?></p><?php endif ?>
        <?php endforeach ?>
        <?php foreach ($staff['exceptions'][$unit][$domain] ?? [] as $exception): ?>
          <p>個別許可：<?php if (isset($exception['operation'])): ?>
            <?= html(GRANT_OPERATIONS[$exception['operation']]) ?>（台帳 ID <?= html($exception['facility_id']) ?>・<?= html($exception['fiscal_year']) ?>年度）
          <?php else: ?>写真・図面の削除・復元<?php endif ?></p>
        <?php endforeach ?>
      <?php endforeach ?>
    </section>
  <?php endforeach ?>
<?php endif ?>
<?php if ($retry !== ''): ?><p>変更は保存されていません。最新の状態と見比べ、対象と影響を再確認してください。</p><?php endif ?>
<?php foreach ($staff ? staffActions($staff) : ['create' => '職員の新規発行'] as $action => $label):
  $values = $retry === $action ? $input : [];
  $assign = in_array($action, STAFF_ASSIGN, true);
  $issue = in_array($action, STAFF_ISSUE, true);
  ?>
  <details id="<?= html($action) ?>"<?= $values ? ' open' : '' ?>>
    <summary><?= html($label) ?></summary>
    <?php if ($assign && !$v['staffUnits']): ?>
      <p>追加できる部署がありません。「領域・部署と権限の設定」で部署を確認してください。</p>
    <?php else: ?>
    <form class="fields" method="post" action="/?page=staff-accounts" autocomplete="off" data-credential>
      <?php csrfInput(); ?>
      <input type="hidden" name="action" value="<?= html($action) ?>">
      <input type="hidden" name="q" value="<?= html($q) ?>">
      <?php if ($staff): ?>
        <input type="hidden" name="user_id" value="<?= html($staff['id']) ?>">
        <input type="hidden" name="version" value="<?= html($staff['version']) ?>">
        <p>対象：<?= html($staff['login']) ?>（利用者 ID <?= html($staff['id']) ?>）</p>
      <?php endif ?>
      <p><?= html(match ($action) {
        'create' => '人事通知と所属責任者の依頼を照合し、停止中や兼務の職員と重複しないことを確認してください。氏名や職員番号は入力しないでください。',
        'reactivate' => '同一人物に限ります。旧パスワードや以前の所属・権限は戻りません。新たに所属と役割を指定します。',
        'reset' => '旧パスワードと全端末のログイン、前の一時認証情報を無効にします。本人の再設定が終わるまで利用できません。',
        'reissue' => '前の初回設定用の一時認証情報を無効にします。',
        'stop' => '全端末のログイン、パスワード、一時認証情報を無効にし、すべての所属と権限を終了します。',
        'add' => '現在の所属と権限は残ります。追加先には指定した役割だけを付与します。',
        'transfer', 'end' => '選択した部署の全領域の役割・追加権限・個別許可を直ちに終了します。他の兼務先は残ります。',
      }) ?></p>
      <?php if ($action === 'create'): ?>
        <div class="field"><label for="login">ログイン名（必須・半角英数字と . _ - の3～50文字）</label>
          <input id="login" name="login" minlength="3" maxlength="50" value="<?= html($values['login'] ?? '') ?>" required<?php $invalid('login'); ?>></div>
      <?php endif ?>
      <?php $choices = [];
      if ($action === 'transfer' || $action === 'end') $choices['old_department_id'] = ['終了する所属', $staff['units']];
      if ($assign) $choices += ['department_id' => ['新しい所属', $v['staffUnits']], 'domain' => ['領域', DOMAIN_NAMES], 'role' => ['役割', STAFF_ROLES]];
      foreach ($choices as $field => [$caption, $options]): ?>
        <div class="field"><label for="<?= html($field . '-' . $action) ?>"><?= html($caption) ?>（必須）</label>
          <select id="<?= html($field . '-' . $action) ?>" name="<?= html($field) ?>" required<?php $invalid($field . '-' . $action); ?>>
            <option value="">選んでください</option>
            <?php foreach ($options as $key => $option): ?>
              <option value="<?= html($key) ?>"<?= ($values[$field] ?? '') === (string) $key ? ' selected' : '' ?>><?= html($option) ?><?= is_int($key) ? '（部署 ID ' . $key . '）' : '' ?></option>
            <?php endforeach ?>
          </select></div>
      <?php endforeach ?>
      <?php foreach (['reason' => '変更理由（認証情報や個人情報は記入しないでください）', 'end_condition' => '終了条件（自動解除なし）'] as $field => $caption):
        if ($field === 'end_condition' && !$assign) continue; ?>
        <div class="field"><label for="<?= html($field . '-' . $action) ?>"><?= html($caption) ?>（必須）</label>
          <input id="<?= html($field . '-' . $action) ?>" name="<?= html($field) ?>" maxlength="100" value="<?= html($values[$field] ?? '') ?>" required<?php $invalid($field . '-' . $action); ?>></div>
      <?php endforeach ?>
      <?php if ($issue): ?>
        <label><input id="verified-<?= html($action) ?>" type="checkbox" name="verified" value="1" required<?php $invalid('verified-' . $action); ?>> 対面または登録済みの庁内連絡先への折り返しで本人を確認しました（必須）</label>
      <?php endif ?>
      <label><input id="confirm-<?= html($action) ?>" type="checkbox" name="confirm" value="1" required<?php $invalid('confirm-' . $action); ?>> 対象と「<?= html($label) ?>」の影響を確認しました（必須）</label>
      <?php if ($values && $error?->field): ?><strong id="staff-error" class="invalid"><?= html($error->getMessage()) ?></strong><?php endif ?>
      <div class="actions"><button><?= html($label) ?>を確定</button></div>
    </form>
    <?php endif ?>
  </details>
<?php endforeach ?>
