<?php
declare(strict_types=1);
$state = $v['grants'];
?>
<a href="/?page=domain-settings">領域・部署と権限の設定に戻る</a>
<p>他の職員に、台帳IDと年度を指定して操作ごとに権限を付与します。光熱費は検針日の年度、修繕履歴は修繕日の年度を指定してください。年度をまたぐ修繕の訂正には両年度の権限が必要です。</p>
<h2>設定済みの権限</h2>
<ul>
  <?php foreach ($state['grants'] as $grant):
    $person = $state['targets'][$grant['user_id'] . '-' . $grant['department_id'] . '-' . $grant['domain']] ?? null;
    if (!$person) continue; ?>
    <li><?= html($person['login'] . ' ／ ' . $person['name'] . ' ／ ' . DOMAIN_NAMES[$grant['domain']]) ?>
      台帳ID <?= html($grant['facility_id']) ?> ／ <?= html($grant['fiscal_year']) ?>年度 ／ <?= html(GRANT_OPERATIONS[$grant['operation']]) ?></li>
  <?php endforeach ?>
</ul>
<?php if ($state['targets']): ?>
<form class="fields" method="post">
  <?php csrfInput() ?>
  <input type="hidden" name="revision" value="<?= html($state['revision']) ?>">
  <label class="field">職員・部署・領域<select name="target" required>
    <option value="">選択してください</option>
    <?php foreach ($state['targets'] as $key => $person): ?>
      <option value="<?= html($key) ?>"><?= html($person['login'] . ' ／ ' . $person['name'] . ' ／ ' . DOMAIN_NAMES[$person['domain']]) ?></option>
    <?php endforeach ?>
  </select></label>
  <label class="field">台帳ID<input name="facility_id" required inputmode="numeric" pattern="[1-9][0-9]*"></label>
  <label class="field">年度（西暦）<input name="fiscal_year" required inputmode="numeric" pattern="[0-9]{4}"></label>
  <label class="field">操作<select name="operation" required>
    <option value="">選択してください</option>
    <?php foreach (GRANT_OPERATIONS as $code => $name): ?>
      <option value="<?= html($code) ?>"><?= html($name) ?></option>
    <?php endforeach ?>
  </select></label>
  <label class="field">変更<select name="allow" required>
    <option value="">選択してください</option><option value="1">付与</option><option value="0">解除</option>
  </select></label>
  <label class="field">変更理由<input name="reason" required maxlength="100"></label>
  <label class="field">終了条件（付与時は必須）<input name="end_condition" maxlength="100"></label>
  <label><input type="checkbox" name="confirm" value="1" required> 対象と権限を確認しました</label>
  <button>設定を保存</button>
</form>
<?php else: ?><p>設定できる職員がいません。</p><?php endif ?>
