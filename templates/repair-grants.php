<?php
declare(strict_types=1);

require __DIR__ . '/grant-controls.php';
$state = $v['grants'];
$matched = false;
?>
<a href="/?page=domain-settings">領域・部署と権限の設定に戻る</a>
<div class="heading">
  <h2>台帳・年度ごとの権限</h2>
  <?php guideButton('repair-grant-guide', '権限の付与と解除', '所管と職員を確認し、操作ごとに台帳IDと年度を指定します。解除するには許可済みの台帳・年度を開きます。') ?>
</div>
<?php if (!$state['operations']): ?><p class="empty">設定できる職員がいません。</p><?php endif ?>
<?php foreach ($state['operations'] as $code => $targets): ?>
  <h2><?= html(GRANT_OPERATIONS[$code]) ?></h2>
  <p><?= $code === 'utility_confirm' ? '検針日の年度を指定してください。' : '修繕日の年度を指定してください。年度をまたぐ訂正には両年度の権限が必要です。' ?></p>
  <?php foreach ($targets as $key => $enabled):
    $person = $state['targets'][$key];
    $scopes = $state['assigned'][$key][$code] ?? [];
    $hasGrants = (bool) $scopes;
    if ($enabled) $scopes[] = null;
    foreach ($scopes as $scope):
      $allow = $scope === null;
      $suffix = "$code-$key";
      $permission = DOMAIN_NAMES[$person['domain']] . 'の' . GRANT_OPERATIONS[$code];
      if (!$allow) {
        $scope['fiscal_year'] = sprintf('%04d', $scope['fiscal_year']);
        $suffix .= "-{$scope['facility_id']}-{$scope['fiscal_year']}";
        $permission .= " ／ 台帳ID {$scope['facility_id']} ／ {$scope['fiscal_year']}年度";
      }
      $submitted = ($input['target'] ?? '') === $key && ($input['operation'] ?? '') === $code
        && ($input['allow'] ?? '') === (string) (int) $allow && ($allow || (
          ($input['facility_id'] ?? '') === (string) $scope['facility_id'] && ($input['fiscal_year'] ?? '') === (string) $scope['fiscal_year']));
      if ($submitted) $matched = true;
      $change = $allow ? '付与' : '解除';
      ?>
      <details class="defaults"<?= $submitted ? ' open id="grant-review" tabindex="-1"' : '' ?>>
        <?php $grantSummary($person, $permission . ($allow ? '（新しい台帳・年度）' : ''), $allow && $hasGrants ? null : !$allow) ?>
        <form class="fields" method="post">
          <?php csrfInput() ?>
          <input type="hidden" name="revision" value="<?= html($state['revision']) ?>">
          <input type="hidden" name="operation" value="<?= html($code) ?>">
          <input type="hidden" name="target" value="<?= html($key) ?>">
          <input type="hidden" name="allow" value="<?= (int) $allow ?>">
          <?php foreach (['facility_id' => '台帳ID', 'fiscal_year' => '年度（西暦4桁）'] as $name => $label): ?>
            <?php if ($allow): $id = "$name-$suffix"; ?>
              <div class="field">
                <label for="<?= html($id) ?>"><?= html($label) ?><span class="required">必須</span></label>
                <input id="<?= html($id) ?>" name="<?= html($name) ?>" required inputmode="numeric" pattern="<?= $name === 'facility_id' ? '[1-9][0-9]*' : '[0-9]{4}' ?>" value="<?= html($submitted ? ($input[$name] ?? '') : '') ?>">
              </div>
            <?php else: ?>
              <input type="hidden" name="<?= html($name) ?>" value="<?= html($scope[$name]) ?>">
            <?php endif ?>
          <?php endforeach ?>
          <?php $grantReasons($submitted ? '' : $suffix, $submitted, $allow) ?>
          <?php $confirmation("confirm-$suffix", "所管・職員と台帳ID・年度、{$change}する操作を確認しました") ?>
          <div class="actions"><button<?= $allow ? '' : ' class="revoke"' ?>>部署ID <?= html($person['department_id']) ?> ／ <?= html($person['login']) ?>に対する<?= html($permission) ?>の権限を<?= html($change) ?></button></div>
        </form>
      </details>
    <?php endforeach ?>
  <?php endforeach ?>
<?php endforeach ?>
<?php if ($error && !$matched): ?>
  <div class="review" id="grant-review" tabindex="-1">
    <p>送信した対象は現在選択できません。送信内容を控えてください。</p>
    <p>職員ID-部署ID-領域：<?= html($input['target'] ?? '') ?> ／ 台帳ID <?= html($input['facility_id'] ?? '') ?> ／ <?= html($input['fiscal_year'] ?? '') ?>年度</p>
    <p>操作：<?= html(GRANT_OPERATIONS[$input['operation'] ?? ''] ?? ($input['operation'] ?? '')) ?> ／ 変更：<?= html(['1' => '付与', '0' => '解除'][$input['allow'] ?? ''] ?? ($input['allow'] ?? '')) ?></p>
    <p>変更理由：<?= html($input['reason'] ?? '') ?> ／ 終了条件：<?= html($input['end_condition'] ?? '') ?></p>
  </div>
<?php endif ?>
