<?php
declare(strict_types=1);

$state = $v['settings'];
$roleLabels = ['none' => '権限なし', 'viewer' => '閲覧', 'staff' => '閲覧・登録・編集'];
function settingsFields(array $state, string $action, string $domain = '', int $department = 0): void
{
  csrfInput();
  ?>
  <input type="hidden" name="revision" value="<?= html($state['revision']) ?>">
  <input type="hidden" name="action" value="<?= html($action) ?>">
  <input type="hidden" name="domain" value="<?= html($domain) ?>">
  <input type="hidden" name="department_id" value="<?= html($department) ?>">
  <?php
}
?>
<?php if ($v['saved']): ?><p class="success" role="status">設定を保存しました。</p><?php endif ?>
<a href="/?page=domains">利用領域に戻る</a>
<p>標準設定を追加した後に、部署ごとに職員の権限を指定します。管理者自身の権限は変更できません。</p>
<details class="defaults">
  <summary>部署を追加</summary>
  <form method="post" class="fields" action="/?page=domain-settings">
    <?php settingsFields($state, 'department') ?>
    <div class="field"><label for="department">部署名（必須・100文字以内）</label><input id="department" name="department" required maxlength="100"></div>
    <label><input type="checkbox" name="confirm" value="1" required> 所属と権限を付けずに追加します</label>
    <button>部署を追加</button>
  </form>
</details>
<?php foreach (DOMAIN_NAMES as $code => $name): ?>
  <h2><?= html($name) ?>管理</h2>
  <details class="defaults">
    <summary>標準設定の差分を確認（<?= isset($state['applications'][$code]) ? '適用済みの版 ' . html($state['applications'][$code]) : '未適用' ?>）</summary>
    <p>共通と<?= html($name) ?>管理の不足分だけを追加します。既存の名称・順序・無効状態・移設の設定は維持します。</p>
    <?php foreach (['common', $code] as $part): ?>
      <h3><?= $part === 'common' ? '共通' : html($name) ?> ／ 配布版 <?= html($state['templates'][$part]['version']) ?></h3>
      <ul>
        <?php foreach ($state['preview'][$part] as $item): ?>
          <li><?= html($item['name']) ?>（<?= html($item['state']) ?>）</li>
        <?php endforeach ?>
      </ul>
    <?php endforeach ?>
    <form method="post" class="fields" action="/?page=domain-settings">
      <?php settingsFields($state, 'template', $code) ?>
      <label><input type="checkbox" name="confirm" value="1" required> 差分を確認しました。職員への権限付与は別に行います</label>
      <button><?= html($name) ?>の標準設定を適用</button>
    </form>
  </details>
  <?php if (!isset($state['applications'][$code])) continue ?>
  <p>無効にしても過去の記録は残ります。台帳を無効にすると、その領域の業務機能も利用できません。部署では自治体の制限を解除できません。</p>
  <?php foreach ([0 => '自治体全体'] + $state['departments'] as $unit => $unitName): ?>
    <details class="defaults">
      <summary><?= html($unitName) ?> ／ <?= html($name) ?>の機能<?= $unit ? 'と職員の権限' : '' ?></summary>
      <?php foreach (DOMAIN_FEATURES[$code] as $feature => $title):
        $limited = isset($state['limits'][$code][$unit][$feature]);
        ?>
        <form method="post" class="actions" action="/?page=domain-settings">
          <?php settingsFields($state, 'feature', $code, $unit) ?>
          <input type="hidden" name="feature" value="<?= html($feature) ?>">
          <input type="hidden" name="enabled" value="<?= $limited ? '1' : '0' ?>">
          <label><input type="checkbox" name="confirm" value="1" required> <?= html($title) ?>（現在<?= $v['enabled'][$code][$unit][$feature] ? '有効' : '無効' ?>）の変更対象を確認</label>
          <button class="secondary"><?= $limited ? '制限を解除' : '無効にする' ?></button>
        </form>
      <?php endforeach ?>
      <?php if ($unit): ?>
        <?php foreach ($state['users'] as $uid => $login):
        $current = $state['roles'][$code][$unit][$uid] ?? 'none';
        $suffix = "$code-$unit-$uid";
        ?>
        <details>
          <summary><?= html($login) ?> ／ <?= html($roleLabels[$current]) ?></summary>
          <form method="post" class="fields" action="/?page=domain-settings">
            <?php settingsFields($state, 'role', $code, $unit) ?>
            <input type="hidden" name="user_id" value="<?= html($uid) ?>">
            <div class="field">
              <label for="role-<?= html($suffix) ?>">変更後の権限（必須）</label>
              <select id="role-<?= html($suffix) ?>" name="role" required>
                <option value="">選択してください</option>
                <?php foreach ($roleLabels as $value => $label): ?>
                  <?php if ($current !== $value): ?><option value="<?= html($value) ?>"><?= html($label) ?></option><?php endif ?>
                <?php endforeach ?>
              </select>
            </div>
            <div class="field"><label for="reason-<?= html($suffix) ?>">変更理由（必須）</label>
              <input id="reason-<?= html($suffix) ?>" name="reason" maxlength="100" required></div>
            <div class="field"><label for="end-<?= html($suffix) ?>">終了条件（付与時は必須・自動解除なし）</label>
              <input id="end-<?= html($suffix) ?>" name="end_condition" maxlength="100"></div>
            <label><input type="checkbox" name="confirm" value="1" required>
              <?= html($login) ?> の所属と <?= html($unitName) ?> ／ <?= html($name) ?>の権限を確認しました。<?= $code === 'park' ? '編集を外すと移設許可も失効します' : '' ?></label>
            <button>権限を変更</button>
          </form>
        </details>
      <?php endforeach ?>
      <?php endif ?>
    </details>
  <?php endforeach ?>
<?php endforeach ?>
