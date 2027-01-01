<?php
declare(strict_types=1);

$s = $v['projects'];
$orders = [];
foreach ($s['orders'] as $order) $orders[$order['contract_id']][] = $order;
$priorities = ['high' => '高', 'normal' => '通常', 'low' => '低'];
$caseStates = ['open' => '未完了', 'completed' => '完了', 'cancelled' => '中止'];
$canLink = $s['staff'] && $s['change'] && $s['repair'];
$linkable = [];
if ($canLink) {
  foreach ($s['repairs'] as $repair) {
    if ($repair['can_correct']) $linkable[$repair['facility_id']][$repair['equipment_id'] ?? 0] = true;
  }
}
$projectDetails = static function (array $contract) use ($s, $orders, $priorities, $caseStates, $linkable): void {
  $cases = $orders[$contract['id']];
  $money = static fn(string $value): string => $value === '' ? '不明' : groupDigits($value) . '円';
  $amount = '配賦なし';
  if (count($cases) === 1) {
    $sum = '0';
    foreach ($contract['years'] as $row) $sum = utilityAdd($sum, $row['ordered']);
    $amount = $money($sum);
  }
  $targets = [];
  foreach ($contract['targets'] as $target) {
    $facilityId = $target['facility_id'];
    $equipmentId = $target['equipment_id'];
    $targets[$facilityId] ??= ['台帳 #' . $facilityId . ' ' . $s['facilities'][$facilityId]['name']];
    if ($equipmentId !== null) $targets[$facilityId][] = '設備 #' . $equipmentId . ' ' . $s['equipment'][$equipmentId]['name'];
  }
  ?>
  <h4>工事案件</h4>
  <?php if (count($cases) > 1): ?><p>一括契約のため、案件ごとの工事額は配賦なしです。</p><?php endif ?>
  <?php if (!$s['repair']): ?><p>工事完了の登録には修繕機能が必要です。</p><?php endif ?>
  <?php foreach ($cases as $case):
    $id = $case['id'];
    $open = $case['status'] === 'open' && $contract['status'] === 'ordered';
    $candidates = $linkable[$case['facility_id']] ?? [];
    $hasCandidate = isset($candidates[0]) || array_intersect_key($candidates, array_flip($case['equipment_ids'])); ?>
    <section class="project-case" data-order-id="<?= $id ?>" data-facility="<?= $case['facility_id'] ?>" data-target-ids="<?= implode(',', $case['equipment_ids']) ?>">
      <h5>#<?= $id ?> <?= html($case['management_no']) ?>　<?= html($case['title']) ?> ／ <?= $caseStates[$case['status']] ?></h5>
      <p><?= html(implode('、', $targets[$case['facility_id']])) ?></p>
      <p>優先度：<?= $priorities[$case['priority']] ?> ／ 期限：<?= html($case['due_on'] ?: '未定') ?> ／ 工期：<?= html($case['start_on'] ?: '未定') ?> ～ <?= html($case['end_on'] ?: '未定') ?></p>
      <p>概算：<?= $money($case['estimate']) ?> ／ 見積：<?= $money($case['quote']) ?></p>
      <?php if ($case['emergency'] !== ''): ?><p>応急措置：<?= html($case['emergency']) ?></p><?php endif ?>
      <?php foreach ($case['inspection_ids'] as $inspectionId): $row = $s['inspections'][$inspectionId] ?? null; ?>
        <p>点検指摘 #<?= $inspectionId ?><?php if ($row): ?> <?= html($row['date']) ?> <?= html($s['equipment'][$row['equipment_id']]['name'] ?? '全体') ?>　<?= html($row['finding']) ?><?php endif ?></p>
      <?php endforeach ?>
      <?php if ($case['inspection_unavailable']): ?><p>関連する点検指摘を利用できません。有効状態と利用設定を確認してください。</p><?php endif ?>
      <?php if ($case['repair_visible']): ?><p>関連する修繕 #<?= $case['repair_id'] ?></p><?php endif ?>
      <?php if ($case['status'] === 'completed'): ?>
        <p>完了日：<time><?= html($case['completed_on']) ?></time> ／ 工事額：<?= $amount ?></p>
        <p>作業内容：<span class="project-content"><?= html($case['content']) ?></span></p>
      <?php endif ?>
      <?php if ($s['staff'] && $s['repair']): ?>
        <div class="mn-bar">
          <?php if ($open && !$case['repair_id'] && $hasCandidate): ?><button type="button" class="secondary" data-action="link">既存修繕を関連付け</button><?php endif ?>
          <?php if ($open && !$case['inspection_unavailable']): ?><button type="button" data-action="complete">工事完了を登録</button><?php endif ?>
          <?php if ($case['status'] === 'completed' && $s['change'] && !$case['inspection_unavailable']): ?><button type="button" class="secondary" data-action="revise">完了内容を訂正</button><?php endif ?>
        </div>
      <?php endif ?>
    </section>
  <?php endforeach;
};

$projectFields = static function () use ($s, $canLink): void { ?>
  <fieldset data-for="complete revise">
    <legend>完了と修繕履歴</legend>
    <?php guideButton('project-completion-guide', '完了時の修繕履歴',
      '案件ごとに修繕履歴を1件残します。関連付けた修繕があれば、その履歴を更新します。予算実績には支払額だけを計上します。') ?>
    <input type="hidden" name="order_id">
    <label class="field">完了日（必須）<input type="date" name="completed_on" required></label>
    <label class="field">作業内容（必須）<textarea name="content" rows="4" maxlength="1000" required></textarea></label>
  </fieldset>
  <fieldset data-for="pay complete order create link" id="project-repairs">
    <legend>既存修繕の確認</legend>
    <p data-for="pay complete">同じ費用の修繕は支払・完了前に関連付けてください。完了後は関連付けできません。</p>
    <?php guideButton('project-link-guide', '修繕の重複計上防止',
      '同じ費用の修繕は、発注時または支払・完了の前に関連付けます。委託にも同じ費用を登録しないでください。') ?>
    <?php if (!$canLink): ?><p>関連付けには工事・修繕の訂正権限と修繕機能が必要です。</p><?php endif ?>
    <div id="project-links"></div>
    <div id="project-impact" role="status"></div>
    <label hidden><input type="checkbox" name="confirm_link" value="1" required disabled>単独修繕の実績を外し、工事の支払で計上することを確認しました（必須）</label>
  </fieldset>
<?php };

$projectTemplates = static function (string $facility) use ($s, $priorities, $canLink): void { ?>
  <template id="maintenance-target">
    <fieldset>
      <legend>工事案件</legend>
      <div class="mn-fields">
        <label class="field"><?= $facility ?>（必須）<select data-field="facility_id" required><option value="">選択してください</option>
          <?php foreach ($s['facilities'] as $id => $row): if ($row['status'] !== 'active') continue; ?><option value="<?= $id ?>"><?= html($row['name']) ?> #<?= $id ?></option><?php endforeach ?>
        </select></label>
        <button type="button" class="secondary">案件を外す</button>
      </div>
      <div class="mn-fields">
        <label class="field">管理番号（必須）<input data-field="management_no" maxlength="50" required></label>
        <label class="field">件名（必須）<input data-field="title" maxlength="100" required></label>
        <label class="field">優先度（必須）<select data-field="priority" required><?php foreach ($priorities as $code => $label): ?><option value="<?= $code ?>"<?= $code === 'normal' ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></label>
        <label class="field">期限<input type="date" data-field="due_on"></label>
      </div>
      <div class="project-options"></div>
      <label class="field">応急措置<textarea data-field="emergency" rows="2" maxlength="500"></textarea></label>
      <div class="mn-fields">
        <label class="field">概算額（円）<input data-field="estimate" inputmode="numeric" pattern="[0-9]{1,12}"></label>
        <label class="field">見積額（円）<input data-field="quote" inputmode="numeric" pattern="[0-9]{1,12}"></label>
        <label class="field">工期開始日<input type="date" data-field="start_on"></label>
        <label class="field">工期終了日<input type="date" data-field="end_on"></label>
      </div>
    </fieldset>
  </template>
  <template id="maintenance-equipment">
    <?php foreach ($s['equipment'] as $id => $row): if ($row['status'] !== 'active') continue; ?>
      <label data-facility="<?= $row['facility_id'] ?>"><input type="checkbox" data-equipment value="<?= $id ?>">設備：<?= html($row['name']) ?> #<?= $id ?></label>
    <?php endforeach ?>
    <?php if ($s['inspection']): foreach ($s['inspections'] as $id => $row):
      $equipment = $row['equipment_id'];
      if ($equipment && ($s['equipment'][$equipment]['status'] ?? '') !== 'active') continue; ?>
      <label data-facility="<?= $row['facility_id'] ?>"><input type="checkbox" data-inspection="<?= html($equipment ?? '') ?>" value="<?= $id ?>">指摘 #<?= $id ?> <?= html($row['date']) ?> ／ <?= $equipment ? html($s['equipment'][$equipment]['name']) . ' #' . $equipment : '全体' ?> ／ <?= html($row['finding']) ?></label>
    <?php endforeach; endif ?>
    <?php if ($canLink): foreach ($s['repairs'] as $id => $row): if (!$row['can_correct']) continue;
      $fy = repairYear($row['repaired_on']);
      $department = $row['department_id_at_event'];
      $source = $department === null ? '' : ($department === $s['unit'] ? '現在の所管' : '当時の所管')
        . '：' . ($row['department_name_at_event'] ?? '所管名不明') . ' #' . $department; ?>
      <option data-facility="<?= $row['facility_id'] ?>" data-version="<?= $row['version'] ?>" data-year="<?= $fy ?>" data-repair-equipment="<?= $row['equipment_id'] ?? '' ?>"
        data-source="<?= html($source) ?>" data-amount="<?= html($row['amount_yen']) ?>" value="<?= $id ?>">修繕 #<?= $id ?> <?= html($row['repaired_on']) ?> <?= html($row['target_name']) ?> <?= groupDigits($row['amount_yen']) ?>円 ／ <?= html($row['content']) ?> ／ <?= html($source ?: '集計外') ?></option>
    <?php endforeach; endif ?>
  </template>
<?php };
require __DIR__ . '/maintenance.php';
