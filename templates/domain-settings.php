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
<nav class="settings-links" aria-label="設定の移動">
  <a href="/?page=domains">利用領域に戻る</a>
  <?php foreach (DOMAIN_NAMES as $code => $name): ?>
    <a href="#settings-<?= html($code) ?>"><?= html($name) ?>管理</a>
  <?php endforeach ?>
</nav>
<details class="settings-panel">
<summary>業務別の追加権限・容量設定</summary>
<nav class="settings-links" aria-label="業務別の設定">
<a href="/?page=csv-settings">台帳のCSV新規登録・更新・出力権限</a>
<?php if ($state['utilitySettings']): ?>
<a href="/?page=utility-settings">光熱費の一括新規登録権限</a>
<?php endif ?>
<a href="/?page=repair-grants">修繕履歴の訂正・取消・原資料確認権限と光熱費の原資料確認権限</a>
<a href="/?page=attachment-settings">写真・図面の容量と削除・復元権限</a>
</nav>
</details>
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
  <?php else: ?>
    <a href="#settings-comparison">現在の設定と送信内容を比較する</a>
  <?php endif ?>
  <a href="/?page=domain-settings">送信内容を破棄して設定を開き直す</a>
<?php endif ?>
<details class="settings-panel"<?= $retry === 'department' ? ' open' : '' ?>>
  <summary>部署を追加</summary>
  <?php if ($retry === 'department'): ?>
    <p class="info" id="settings-comparison" tabindex="-1">現在の部署：<?= html(implode('、', $state['departments'])) ?> ／ 送信した部署名：<?= html($input['department'] ?? '') ?></p>
  <?php endif ?>
  <form method="post" class="fields" action="/?page=domain-settings">
    <?php settingsFields($state, 'department') ?>
    <div class="field">
      <label for="department">部署名（必須）</label>
      <input id="department" name="department" value="<?= html($input['department'] ?? '') ?>" required maxlength="100"
        <?php if ($error?->field === 'department'): ?>aria-invalid="true" aria-describedby="error-department"<?php endif ?>>
      <?php if ($error?->field === 'department'): ?><strong class="invalid" id="error-department"><?= html($error->getMessage()) ?></strong><?php endif ?>
    </div>
    <label><input type="checkbox" name="confirm" value="1" required> 所属と権限を付けずに追加します（必須）</label>
    <div class="actions"><button>部署を追加</button></div>
  </form>
</details>
<?php foreach (DOMAIN_NAMES as $code => $name): ?>
<section class="settings-domain">
  <div class="actions">
    <h2 id="settings-<?= html($code) ?>" tabindex="-1"><?= html($name) ?>管理</h2>
    <?php guideButton("settings-guide-$code", "{$name}管理の権限設定",
      '標準設定を追加した後に、部署ごとに職員の権限を指定します。管理者自身の権限は変更できません。') ?>
  </div>
  <?php $templateRetry = $retry === 'template' && ($input['domain'] ?? '') === $code ?>
  <details class="settings-panel"<?= $templateRetry ? ' open' : '' ?>>
    <summary<?= $templateRetry ? ' id="settings-comparison"' : '' ?>><?= html($name) ?>の標準設定の差分を確認（<?= isset($state['applications'][$code]) ? '適用済みの版 ' . html($state['applications'][$code]) : '未適用' ?>）</summary>
    <p>共通と<?= html($name) ?>管理の不足分だけを追加します。既存の名称・順序・無効状態・移設の設定は維持します。</p>
    <form method="post" class="fields" action="/?page=domain-settings">
      <?php settingsFields($state, 'template', $code) ?>
      <?php foreach (['common', $code] as $part): ?>
        <h3><?= $part === 'common' ? '共通' : html($name) ?> ／ 配布版 <?= html($state['templates'][$part]['version']) ?>
          ／ 追加候補 <?= html(groupDigits(array_count_values(array_column($state['preview'][$part], 'state'))['追加'] ?? 0)) ?>件</h3>
        <ul class="settings-diff">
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
      <label><input type="checkbox" name="confirm" value="1" required> 差分を確認しました。職員への権限付与は別に行います（必須）</label>
      <div class="actions"><button><?= html($name) ?>の標準設定を適用</button></div>
    </form>
  </details>
  <?php if (isset($state['applications'][$code])): ?>
  <?php if ($v['enabled'][$code][0]['maintenance']): ?>
    <nav class="settings-links" aria-label="<?= html($name) ?>の維持管理設定">
      <a href="/?page=maintenance-settings">維持管理の訂正・取消権限</a>
    </nav>
  <?php endif ?>
  <?php if ($v['enabled'][$code][0]['projects']): ?>
    <nav class="settings-links" aria-label="<?= html($name) ?>の工事設定">
      <a href="/?page=projects-settings">工事の訂正・取消権限</a>
    </nav>
  <?php endif ?>
  <?php if ($v['enabled'][$code][0]['budget']): ?>
    <nav class="settings-links" aria-label="<?= html($name) ?>の予算設定">
      <a href="/?page=budget-config&amp;domain=<?= html($code) ?>"><?= html($name) ?>の予算管理方式・年度費目</a>
      <a href="/?page=budget-settings">予算の一括登録・取消権限</a>
    </nav>
  <?php endif ?>
  <?php foreach ([0 => '自治体全体'] + $state['departments'] as $unit => $unitName): ?>
    <?php $reopen = in_array($retry, ['feature', 'role'], true) && ($input['domain'] ?? '') === $code && ($input['department_id'] ?? '') === (string) $unit ?>
    <?php $enabled = $v['enabled'][$code][$unit] ?>
    <details class="settings-panel"<?= $reopen ? ' open' : '' ?>>
      <summary><?= $unit ? '部署：' : '' ?><?= html($unitName) ?> ／ <?= html($name) ?>の機能<?= $unit ? 'と職員の権限' : '' ?>
        <span>有効 <?= html(groupDigits(count(array_filter($enabled)))) ?> / <?= html(groupDigits(count($enabled))) ?></span>
      </summary>
      <h3><?= html($name) ?>管理 ／ <?= html($unitName) ?>の機能</h3>
      <?php foreach (DOMAIN_FEATURES[$code] as $feature => $title):
        $limited = isset($state['limits'][$code][$unit][$feature]);
        $blocked = $unit && !$v['enabled'][$code][0][$feature];
        $featureRetry = $reopen && $retry === 'feature' && ($input['feature'] ?? '') === $feature;
        $cannotRetry = $featureRetry && ($input['enabled'] ?? '') !== ($limited ? '1' : '0');
        ?>
        <div class="settings-feature">
          <strong><?= html($title) ?></strong>
          <span><?= $enabled[$feature] ? '有効' : '無効' ?></span>
          <span>
            <?= $unit ? '自治体：' . ($blocked ? '無効' : '有効') . ' ／ 部署' : '自治体' ?>：<?= $limited ? '停止' : '制限なし' ?>
            <?php if ($feature !== 'ledger' && !$enabled['ledger']): ?>（台帳停止中）<?php endif ?>
          </span>
        <?php if ($featureRetry): ?>
          <p class="info" id="settings-comparison" tabindex="-1"><?= html($title) ?> ／ 現在の設定：<?= $limited ? '停止' : '制限なし' ?> ／ 送信内容：<?= ['0' => '停止', '1' => '制限を解除'][$input['enabled'] ?? ''] ?? '未指定' ?></p>
        <?php endif ?>
        <?php if ($cannotRetry): ?>
          <p>現在の設定では同じ変更を再送できません。別の変更をする場合は設定を開き直してください。</p>
        <?php elseif (!$unit && !$limited && $feature === 'ledger' && $v['lastDomain'][$code]): ?>
          <p>自治体で最後の利用領域は無効にできません。</p>
        <?php elseif ($blocked): ?>
          <p>自治体で無効のため、部署の設定は維持します。</p>
        <?php else: ?>
          <details class="feature"<?= $featureRetry ? ' open' : '' ?>>
            <summary aria-label="<?= html("$name ／ $unitName ／ $title") ?>を<?= $limited ? '制限解除' : '停止' ?>"><?= $limited ? '制限解除' : '停止' ?></summary>
            <form method="post" class="fields" action="/?page=domain-settings">
              <?php settingsFields($state, 'feature', $code, $unit) ?>
              <input type="hidden" name="feature" value="<?= html($feature) ?>">
              <input type="hidden" name="enabled" value="<?= $limited ? '1' : '0' ?>">
              <strong><?= html($name) ?>管理 ／ <?= $unit ? 'この部署のみ' : 'すべての部署' ?></strong>
              <p><?= html($unitName) ?> ／ <?= html($title) ?>を<?= $limited ? '制限解除します。ほかの制限は残ります。' : '停止します。記録は削除せず、表示・保存・再送を停止します。' ?></p>
              <?php if (!$unit && !$limited): ?><p>部署では自治体の制限を解除できません。</p><?php endif ?>
              <?php if ($feature === 'ledger' && !$limited): ?><p>この領域の業務機能もすべて停止します。</p><?php endif ?>
              <?php if (in_array($feature, ['utility', 'repair'], true) && !$limited): ?><p>停止中は対応する予算の実績残・執行率・警告を確認できません。</p><?php endif ?>
              <?php if ($feature !== 'ledger' && !$enabled['ledger']): ?><p>台帳の停止中は利用できません。この変更は台帳の再開後に反映されます。</p><?php endif ?>
              <?php if (!$limited): ?>
                <?php $impact = $state['impact'][$code][$unit][$feature] ?? [] ?>
                <p>影響件数（閲覧可能な範囲のみ）
                  <?php if (!$impact): ?>集計対象外または閲覧権限なし<?php endif ?>
                  <?php foreach ($impact as $kind => $count): ?><?= html($kind) ?> <?= html(groupDigits($count)) ?>件　<?php endforeach ?>
                </p>
              <?php endif ?>
              <label><input type="checkbox" name="confirm" value="1" required> 変更対象と影響を確認しました（必須）</label>
              <div class="actions"><button><?= $limited ? '制限を解除' : '無効にする' ?></button></div>
            </form>
          </details>
        <?php endif ?>
        </div>
      <?php endforeach ?>
      <?php if ($unit): ?>
      <h3><?= html($name) ?>管理 ／ <?= html($unitName) ?>の職員別権限</h3>
      <p>権限変更は停止中の機能にも適用されます。兼務先の権限は変わりません。</p>
      <?php if (!$state['users']): ?><p>変更できる職員はいません。</p><?php endif ?>
      <?php foreach ($state['users'] as $uid => $login):
        $current = $state['roles'][$code][$unit][$uid] ?? 'none';
        $suffix = "$code-$unit-$uid";
        $values = $reopen && $retry === 'role' && ($input['user_id'] ?? '') === (string) $uid ? $input : [];
        ?>
        <details<?= $values ? ' open' : '' ?>>
          <summary><?= html($login) ?> ／ <?= html($roleLabels[$current]) ?><?= !$enabled['ledger'] ? '（台帳停止中）' : '' ?>を変更</summary>
          <form method="post" class="fields" action="/?page=domain-settings">
            <?php settingsFields($state, 'role', $code, $unit) ?>
            <input type="hidden" name="user_id" value="<?= html($uid) ?>">
            <?php if ($values): ?>
              <p class="info" id="settings-comparison" tabindex="-1"><?= html("$name ／ $unitName ／ $login") ?><br>現在の権限：<?= html($roleLabels[$current]) ?> ／ 送信した権限：<?= html($roleLabels[$values['role'] ?? ''] ?? '未選択') ?></p>
              <?php if (($values['role'] ?? '') === $current): ?><p>送信した権限は既に設定されています。別の変更が必要な場合だけ選び直してください。</p><?php endif ?>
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
            <?php if ($current !== 'none'): ?>
              <?php foreach ($state['grants'][$code][$unit][$uid] ?? [] as $action => $grant): ?>
                <?php if ($grant['allowed']): ?><p class="field-warning">注意：<?= $current === 'viewer' ? '閲覧権限を変更すると' : '編集を外すと' ?><?= html(EQUIPMENT_GRANTS[$action]['label']) ?>が失効します。</p><?php endif ?>
              <?php endforeach ?>
              <?php foreach ($state['revocations'][$code][$unit][$uid] ?? [] as $grant): ?>
                <p class="field-warning">注意：編集を外すと<?php if (isset($grant['operation'])): ?>台帳ID <?= html($grant['facility_id']) ?>・<?= html($grant['fiscal_year']) ?>年度の<?= html(GRANT_OPERATIONS[$grant['operation']]) ?><?php else: ?>写真・図面の削除・復元権限<?php endif ?>が失効します。</p>
              <?php endforeach ?>
            <?php endif ?>
            <label><input type="checkbox" name="confirm" value="1" required>
              <?= html($login) ?> の所属と <?= html($unitName) ?> ／ <?= html($name) ?>の権限と変更の影響を確認しました（必須）。</label>
            <div class="actions"><button>権限を変更</button></div>
          </form>
        </details>
      <?php endforeach ?>
      <?php endif ?>
    </details>
  <?php endforeach ?>
  <?php endif ?>
</section>
<?php endforeach ?>
