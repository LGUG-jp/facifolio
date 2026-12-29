<?php
declare(strict_types=1);

$state = $v['settings'];
$retry = $input['action'] ?? '';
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
<a href="/?page=csv-settings">台帳のCSV新規登録・更新・出力権限</a>
<?php if ($state['utilitySettings']): ?>
<a href="/?page=utility-settings">光熱費の一括新規登録権限</a>
<?php endif ?>
<a href="/?page=repair-grants">修繕履歴の訂正・取消・原資料確認権限と光熱費の原資料確認権限</a>
<a href="/?page=attachment-settings">写真・図面の容量と削除・復元権限</a>
<?php if ($retry !== ''): ?>
  <p>送信内容は保存されていません。最新の設定と比べ、変更する場合はもう一度確認してください。対象がなくなった場合は再送できません。</p>
  <?php
  $unitId = $input['department_id'] ?? '';
  $personId = $input['user_id'] ?? '';
  $isRole = $retry === 'role';
  if (($isRole && !isset($state['users'][$personId], $state['departments'][$unitId]))
      || ($retry === 'feature' && $unitId !== '0' && !isset($state['departments'][$unitId]))):
    $code = $input['domain'] ?? '';
    ?>
    <p>対象が現在の設定一覧にないため、次の送信内容を控えてください。</p>
    <dl>
      <dt>領域</dt><dd><?= html(DOMAIN_NAMES[$code] ?? '不明') ?></dd>
      <dt>部署ID</dt><dd><?= html($unitId) ?></dd>
      <?php if ($isRole): ?>
        <dt>対象職員ID</dt><dd><?= html($personId) ?></dd>
        <dt>変更後の権限</dt><dd><?= html($roleLabels[$input['role'] ?? ''] ?? '未選択') ?></dd>
        <dt>変更理由</dt><dd><?= html($input['reason'] ?? '') ?></dd>
        <dt>終了条件</dt><dd><?= html($input['end_condition'] ?? '') ?></dd>
      <?php else: ?>
        <dt>対象機能</dt><dd><?= html(DOMAIN_FEATURES[$code][$input['feature'] ?? ''] ?? '不明') ?></dd>
        <dt>変更後の利用状態</dt><dd><?= html(['0' => '停止', '1' => '制限を解除'][$input['enabled'] ?? ''] ?? '未指定') ?></dd>
      <?php endif ?>
    </dl>
  <?php endif ?>
  <a href="/?page=domain-settings">送信内容を破棄して設定を開き直す</a>
<?php endif ?>
<p>標準設定を追加した後に、部署ごとに職員の権限を指定します。管理者自身の権限は変更できません。</p>
<details class="defaults"<?= $retry === 'department' ? ' open' : '' ?>>
  <summary>部署を追加</summary>
  <?php if ($retry === 'department'): ?>
    <p>現在の部署：<?= html(implode('、', $state['departments'])) ?> ／ 送信した部署名：<?= html($input['department'] ?? '') ?></p>
  <?php endif ?>
  <form method="post" class="fields" action="/?page=domain-settings">
    <?php settingsFields($state, 'department') ?>
    <div class="field"><label for="department">部署名（必須・100文字以内）</label><input id="department" name="department" value="<?= html($input['department'] ?? '') ?>" required maxlength="100"></div>
    <label><input type="checkbox" name="confirm" value="1" required> 所属と権限を付けずに追加します</label>
    <button>部署を追加</button>
  </form>
</details>
<?php foreach (DOMAIN_NAMES as $code => $name): ?>
  <h2><?= html($name) ?>管理</h2>
  <?php $templateRetry = $retry === 'template' && ($input['domain'] ?? '') === $code ?>
  <details class="defaults"<?= $templateRetry ? ' open' : '' ?>>
    <summary>標準設定の差分を確認（<?= isset($state['applications'][$code]) ? '適用済みの版 ' . html($state['applications'][$code]) : '未適用' ?>）</summary>
    <p>共通と<?= html($name) ?>管理の不足分だけを追加します。既存の名称・順序・無効状態・移設の設定は維持します。</p>
    <form method="post" class="fields" action="/?page=domain-settings">
      <?php settingsFields($state, 'template', $code) ?>
      <?php foreach (['common', $code] as $part): ?>
        <h3><?= $part === 'common' ? '共通' : html($name) ?> ／ 配布版 <?= html($state['templates'][$part]['version']) ?></h3>
        <ul>
          <?php foreach ($state['preview'][$part] as $key => $item):
            $field = 'add_' . bin2hex($key);
            $selected = ($input[$field] ?? '') === '1';
            ?>
            <li>
              <?php if ($templateRetry): ?>送信時：<?= $selected ? '追加' : '選択なし' ?> ／ 現在：<?php endif ?>
              <?php if ($item['state'] === '追加'): ?>
                <label><input type="checkbox" name="<?= html($field) ?>" value="1"<?= !$templateRetry || $selected ? ' checked' : '' ?>> <?= html($item['name']) ?>を追加</label>
              <?php else: ?>
                <?= html($item['name']) ?>（<?= html($item['state']) ?>）
              <?php endif ?>
            </li>
          <?php endforeach ?>
        </ul>
      <?php endforeach ?>
      <label><input type="checkbox" name="confirm" value="1" required> 差分を確認しました。職員への権限付与は別に行います</label>
      <button><?= html($name) ?>の標準設定を適用</button>
    </form>
  </details>
  <?php if (!isset($state['applications'][$code])) continue ?>
  <p>無効にしても過去の記録は残ります。台帳を無効にすると、その領域の業務機能も利用できません。部署では自治体の制限を解除できません。</p>
  <?php foreach ([0 => '自治体全体'] + $state['departments'] as $unit => $unitName): ?>
    <?php $reopen = in_array($retry, ['feature', 'role'], true) && ($input['domain'] ?? '') === $code && ($input['department_id'] ?? '') === (string) $unit ?>
    <details class="defaults"<?= $reopen ? ' open' : '' ?>>
      <summary><?= html($unitName) ?> ／ <?= html($name) ?>の機能<?= $unit ? 'と職員の権限' : '' ?></summary>
      <?php foreach (DOMAIN_FEATURES[$code] as $feature => $title):
        $limited = isset($state['limits'][$code][$unit][$feature]);
        ?>
        <?php $featureRetry = $reopen && $retry === 'feature' && ($input['feature'] ?? '') === $feature ?>
        <?php if ($featureRetry): ?>
          <p><?= html($title) ?> ／ 現在の設定：<?= $limited ? '停止' : '制限なし' ?> ／ 送信内容：<?= ['0' => '停止', '1' => '制限を解除'][$input['enabled'] ?? ''] ?? '未指定' ?></p>
          <?php if (($input['enabled'] ?? '') !== ($limited ? '1' : '0')): ?>
            <p>現在の設定では同じ変更を再送できません。別の変更をする場合は設定を開き直してください。</p>
            <?php continue ?>
          <?php endif ?>
        <?php endif ?>
        <?php if (!$unit && !$limited && $feature === 'ledger' && $v['lastDomain'][$code]): ?>
          <p><?= html($title) ?>は有効です。自治体で最後の利用領域は無効にできません。</p>
        <?php elseif ($unit && !$v['enabled'][$code][0][$feature]): ?>
          <p><?= html($title) ?>は自治体で無効です。部署の設定は維持します。</p>
        <?php else: ?>
          <details class="feature"<?= $featureRetry ? ' open' : '' ?>>
            <summary><?= html($title) ?>（現在<?= $v['enabled'][$code][$unit][$feature] ? '有効' : '無効' ?>）を変更</summary>
            <form method="post" class="fields" action="/?page=domain-settings">
              <?php settingsFields($state, 'feature', $code, $unit) ?>
              <input type="hidden" name="feature" value="<?= html($feature) ?>">
              <input type="hidden" name="enabled" value="<?= $limited ? '1' : '0' ?>">
              <p><?= html($unitName) ?> ／ <?= html($title) ?>を<?= $limited ? '上位設定に従って再開します。' : '停止します。記録は削除せず、表示・保存・再送を停止します。' ?></p>
              <?php if (!$limited): ?>
                <?php $impact = $state['impact'][$code][$unit][$feature] ?? [] ?>
                <p>影響件数（閲覧可能な範囲のみ）
                  <?php if (!$impact): ?>集計対象外または閲覧権限なし<?php endif ?>
                  <?php foreach ($impact as $kind => $count): ?><?= html($kind) ?> <?= html($count) ?>件　<?php endforeach ?>
                </p>
              <?php endif ?>
              <label><input type="checkbox" name="confirm" value="1" required> 変更対象と影響を確認しました</label>
              <div class="actions"><button><?= $limited ? '制限を解除' : '無効にする' ?></button></div>
            </form>
          </details>
        <?php endif ?>
      <?php endforeach ?>
      <?php if ($unit): ?>
      <?php foreach ($state['users'] as $uid => $login):
        $current = $state['roles'][$code][$unit][$uid] ?? 'none';
        $suffix = "$code-$unit-$uid";
        $values = $reopen && $retry === 'role' && ($input['user_id'] ?? '') === (string) $uid ? $input : [];
        ?>
        <details<?= $values ? ' open' : '' ?>>
          <summary><?= html($login) ?> ／ <?= html($roleLabels[$current]) ?></summary>
          <form method="post" class="fields" action="/?page=domain-settings">
            <?php settingsFields($state, 'role', $code, $unit) ?>
            <input type="hidden" name="user_id" value="<?= html($uid) ?>">
            <?php if ($values): ?>
              <p>現在の権限：<?= html($roleLabels[$current]) ?> ／ 送信した権限：<?= html($roleLabels[$values['role'] ?? ''] ?? '未選択') ?></p>
              <?php if (($values['role'] ?? '') === $current): ?><p>送信した権限は既に設定されています。別の変更が必要な場合だけ選び直してください。</p><?php endif ?>
            <?php endif ?>
            <?php if ($current !== 'none'): ?>
              <?php foreach ($state['grants'][$code][$unit][$uid] ?? [] as $action => $grant): ?>
                <?php if ($grant['allowed']): ?><p><?= $current === 'viewer' ? '閲覧権限を変更すると' : '編集を外すと' ?><?= html(EQUIPMENT_GRANTS[$action]['label']) ?>が失効します。</p><?php endif ?>
              <?php endforeach ?>
            <?php endif ?>
            <div class="field">
              <label for="role-<?= html($suffix) ?>">変更後の権限（必須）</label>
              <select id="role-<?= html($suffix) ?>" name="role" required>
                <option value="">選択してください</option>
                <?php foreach ($roleLabels as $value => $label): ?>
                  <?php if ($current !== $value): ?><option value="<?= html($value) ?>"<?= ($values['role'] ?? '') === $value ? ' selected' : '' ?>><?= html($label) ?></option><?php endif ?>
                <?php endforeach ?>
              </select>
            </div>
            <?php foreach (['reason' => '変更理由（必須）', 'end_condition' => '終了条件（付与時は必須・自動解除なし）'] as $field => $caption):
              $control = "$field-$suffix";
              $invalid = $error?->field === $control;
              ?>
              <div class="field">
                <label for="<?= html($control) ?>"><?= html($caption) ?></label>
                <input id="<?= html($control) ?>" name="<?= html($field) ?>" maxlength="100" value="<?= html($values[$field] ?? '') ?>"
                  <?= $field === 'reason' ? 'required' : '' ?>
                  <?php if ($invalid): ?>aria-invalid="true" aria-describedby="error-<?= html($control) ?>"<?php endif ?>>
                <?php if ($invalid): ?><strong class="invalid" id="error-<?= html($control) ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
              </div>
            <?php endforeach ?>
            <label><input type="checkbox" name="confirm" value="1" required>
              <?= html($login) ?> の所属と <?= html($unitName) ?> ／ <?= html($name) ?>の権限と変更の影響を確認しました。</label>
            <button>権限を変更</button>
          </form>
        </details>
      <?php endforeach ?>
      <?php endif ?>
    </details>
  <?php endforeach ?>
<?php endforeach ?>
