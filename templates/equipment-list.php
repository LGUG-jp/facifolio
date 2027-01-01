<?php
declare(strict_types=1);

$equipmentScope = '&department_id=' . $v['departmentId'] . '&id=' . $selected['id'] . '&q=' . rawurlencode($v['q']) . $v['filterSuffix'];
$equipmentUrl = '/?page=equipment' . $equipmentScope . '&mode=';
$today = substr(nowJst(), 0, 10);
?>
<h2>設備（<?= html(groupDigits(count($v['equipmentRows']))) ?>件）</h2>
<?php if ($v['canCreate'] && $selected['status'] !== 'retired'): ?>
  <div class="actions">
    <a class="button secondary" href="<?= html($equipmentUrl . 'incoming') ?>">移設元を記録せずに登録</a>
    <a class="button secondary" href="<?= html('/?page=equipment-batch' . $equipmentScope) ?>">設備を一括登録</a>
    <a class="button" href="<?= html($equipmentUrl . 'new') ?>">設備を新設</a>
  </div>
<?php endif ?>
<?php if ($v['equipmentRows']): ?>
  <?php if ($v['inspectionRole']): ?>
    <p class="equipment-caption">稼働中の設備ごとに、全期間の最新の点検判定を表示します。</p>
    <?php if ($counts['active'] > 5): ?>
      <section class="equipment-matrix" aria-label="稼働中の設備の最新判定" hidden></section>
    <?php endif ?>
  <?php endif ?>
  <div class="equipment-filter" hidden>
    <?php if (count($v['equipmentRows']) > 15): ?>
      <label>設備を絞る <input type="search" maxlength="32" id="equipment-search" placeholder="設備名・ID・管理番号"></label>
    <?php endif ?>
    <strong></strong>
    <output></output>
    <button type="button" class="secondary">全設備を表示</button>
  </div>
<?php endif ?>
<?php if (!$v['equipmentRows']): ?><p class="empty">登録された設備はありません。</p><?php endif ?>
<?php foreach ($v['equipmentRows'] as $row):
  $retired = $row['status'] === 'retired';
  $years = equipmentYears($row['installed_on'], $retired ? $row['retired_on'] : $today);
  ?>
  <article class="equipment" id="equipment-<?= html($row['id']) ?>" data-status="<?= html($row['status']) ?>"
    <?php if ($v['inspectionRole']): ?>data-result="<?= html($row['latest_result'] ?? 'missing') ?>"<?php endif ?>>
    <details>
    <summary>
      <span class="equipment-name"><?= html($row['name']) ?></span>
      <span class="equipment-status">台帳：<?= $retired ? '撤去済み' : '稼働中' ?></span>
      <?php if ($v['inspectionRole'] && !$retired): ?>
        <span>最新点検：<span class="equipment-result"><?= html(INSPECTION_RESULTS[$row['latest_result']] ?? '未点検') ?></span>
          <?php if ($row['latest_result'] !== null): ?><time datetime="<?= html($row['latest_inspected_on']) ?>"><?= html($row['latest_inspected_on']) ?></time><?php endif ?>
        </span>
      <?php endif ?>
      <small><?= html($row['type_name']) ?><?= $row['active'] ? '' : '（種別無効）' ?> ／ 設備ID <?= html($row['id']) ?> ／ 管理番号 <?php if ($row['management_no'] === null): ?>未登録<?php else: ?><span class="equipment-number"><?= html($row['management_no']) ?></span><?php endif ?></small>
    </summary>
    <div class="equipment-body">
    <?php if (isset($v['planReturn'][$row['id']])): ?>
      <a class="button secondary" href="<?= html($v['planReturn'][$row['id']]) ?>">元の図面に戻る</a>
    <?php endif ?>
    <dl>
      <dt>数量</dt><dd><?= html(groupDigits($row['quantity'])) ?></dd>
      <dt>備考</dt><dd><?= html($row['note'] !== '' ? $row['note'] : 'なし') ?></dd>
      <dt>当初設置日</dt><dd><?= html($row['installed_on'] ?? '不明') ?></dd>
      <dt>通算使用年数</dt>
      <dd><?= $years === null ? '算定できません' : html($years) . '年' ?>（当初設置日から<?= $retired ? '撤去日' : '今日' ?>まで。休止期間を含む）</dd>
      <dt>登録区分</dt><dd><?= $row['registration_kind'] === 'new' ? '新設' : '移設' ?></dd>
      <?php if ($row['registration_kind'] === 'transfer'): ?>
        <dt>移設日</dt><dd><?= html($row['transferred_on'] ?? '不明') ?></dd>
      <?php endif ?>
      <?php if ($retired): ?>
        <dt>撤去日</dt><dd><?= html($row['retired_on'] ?? '不明') ?></dd>
      <?php endif ?>
      <?php foreach (['origin' => '移設元', 'target' => '移設先'] as $side => $label): ?>
        <?php if (isset($row[$side . '_id'])): ?>
          <dt><?= html($label) ?></dt>
          <dd><a href="<?= html($listUrl . '&id=' . $row[$side . '_id'] . '#equipment-' . $row[$side . '_equipment']) ?>"><?= html($row[$side . '_name']) ?>（設備ID <?= html($row[$side . '_equipment']) ?>）</a></dd>
        <?php endif ?>
      <?php endforeach ?>
      <?php $entity = 'equipment'; require __DIR__ . '/fields-detail.php' ?>
    </dl>
    <?php if ($v['canViewAttachments'] && !isset($row['target_equipment'])): ?>
      <a class="button secondary" href="<?= html('/?page=attachments' . $equipmentScope . '&domain=park&target_type=equipment&target_id=' . $row['id']) ?>">設備ID <?= html($row['id']) ?>の写真・図面</a>
    <?php endif ?>
    <?php if ($v['inspectionRole']): ?>
      <a class="button secondary" href="<?= html('/?page=inspection-history' . $inspectionScope . '&target=' . $row['id']) ?>">この設備の点検履歴</a>
    <?php endif ?>
    <?php if (!$retired && $v['canCreate'] && (in_array(null, $v['equipmentFields'], true) || in_array($row['type_master_id'], $v['equipmentFields'], true))): ?>
      <div class="actions"><a class="button secondary" href="<?= html('/?page=fields' . $equipmentScope . '&equipment_id=' . $row['id']) ?>">設備の追加項目を編集</a></div>
    <?php endif ?>
    <?php if (!$retired && $v['canMove'] && $row['active'] && $row['visible']): ?>
      <?php if ($row['transfer_rule'] !== null): ?>
        <div class="actions"><a class="button secondary" href="<?= html($equipmentUrl . 'move&equipment_id=' . $row['id']) ?>">別の公園へ移設</a></div>
      <?php else: ?>
        <p class="empty">移設するには、自治体管理者による移設元の記録方法の設定が必要です。</p>
      <?php endif ?>
    <?php endif ?>
    </div>
    </details>
  </article>
<?php endforeach ?>
<?php if ($v['equipmentRows']): ?>
  <dialog id="equipment-drawer" class="ledger-dialog" aria-labelledby="equipment-title">
    <div class="dialog-bar">
      <h2>設備詳細</h2>
      <form method="dialog"><button class="secondary" autofocus>閉じる</button></form>
    </div>
    <p><?= html($selected['name']) ?>（台帳ID <?= html($selected['id']) ?>）</p>
    <h3 id="equipment-title"></h3>
  </dialog>
<?php endif ?>
