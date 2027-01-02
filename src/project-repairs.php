<?php
declare(strict_types=1);

function projectRepairCandidates(PDO $db, array $s): array
{
  if (!$s['repair'] || !$s['staff']) return [];
  $query = $db->prepare("SELECT r.id,r.facility_id,r.equipment_id,r.repaired_on,r.target_name,
      CAST(r.amount_yen AS TEXT) AS amount_yen,r.version,r.department_id_at_event,r.department_name_at_event,r.content
    FROM repairs r JOIN facilities f ON f.id=r.facility_id
    WHERE f.domain=? AND f.department_id=? AND r.work_order_id IS NULL AND r.record_status='active'
    ORDER BY r.repaired_on DESC,r.id DESC");
  $query->execute([$s['domain'], $s['unit']]);
  $rows = [];
  foreach ($query as $row) {
    $id = $row['facility_id'];
    if ($row['equipment_id'] !== null && ($s['equipment'][$row['equipment_id']]['facility_id'] ?? null) !== $id) continue;
    $row['can_correct'] = isset($s['repairGrants'][$id][repairYear($row['repaired_on'])]['correct']);
    $rows[$row['id']] = $row;
  }
  return $rows;
}

function projectRepairWrite(PDO $db, array $s, ?array $before, array $values, string $reason): int
{
  if (!$s['repair'] || !$s['staff']) throw new HttpError(403, '修繕を登録する権限がありません。');
  if ($before) {
    $grants = $s['repairGrants'][$before['facility_id']] ?? [];
    if ($before['record_status'] !== 'active') throw new HttpError(409, '取消済みの修繕は更新できません。', reason: 'DELETED_CONFLICT');
    if (!isset($grants[repairYear($before['repaired_on'])]['correct'],
        $grants[repairYear($values['repaired_on'] ?? $before['repaired_on'])]['correct'])) {
      throw new HttpError(403, '変更前後の年度の修繕訂正権限が必要です。');
    }
  }
  if ($before && $before['equipment_id'] !== null && !isset($s['equipment'][$before['equipment_id']])) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $s['repairScope'][] = [$values['facility_id'] ?? $before['facility_id'], $values['equipment_id'] ?? $before['equipment_id'] ?? null,
    $before ? [repairYear($before['repaired_on']), repairYear($values['repaired_on'] ?? $before['repaired_on'])] : []];
  $values['version'] = ($before['version'] ?? 0) + 1;
  $id = persistRepair($db, $before, $values, $s['user']);
  $after = repairRecord($db, $values['facility_id'] ?? $before['facility_id'], $id, (bool) $s['equipment']);
  audit($db, $s['user'], $before ? 'repair.correct' : 'repair.create', $id, [
    'before' => $before, 'after' => $after, 'change_reason' => $reason,
    'department_id' => $s['unit'], 'domain' => $s['domain'],
  ]);
  return $id;
}

function projectLinkRepairs(PDO $db, array $s, int $contractId, array $input): void
{
  $links = contractRows($input + ['links' => '[]'], 'links', ['order_id','repair_id','facility_id']);
  if (!$links) {
    if ($input['action'] === 'link') throw new HttpError(422, '関連付ける修繕を選択してください。', 'links');
    return;
  }
  if (!$s['change'] || !$s['repair']) throw new HttpError(403, '修繕を関連付ける権限がありません。');
  if (($input['confirm_link'] ?? '') !== '1') throw new HttpError(422, '年度別の計上額の変化を確認してください。', 'confirm_link');
  $reason = repairText($input, 'reason', '関連付けの理由', 1000);
  $query = $db->prepare("SELECT w.id,w.facility_id,w.version FROM work_orders w JOIN contracts c ON c.id=w.contract_id
    WHERE c.id=? AND c.status='ordered' AND w.status='open'
      AND NOT EXISTS (SELECT 1 FROM repairs WHERE work_order_id=w.id)");
  $query->execute([$contractId]);
  $orders = array_column($query->fetchAll(), null, 'facility_id');
  $target = $db->prepare('SELECT 1 FROM work_order_equipment WHERE work_order_id=? AND equipment_id=?');
  foreach ($links as $index => $link) {
    $facility = positiveId($link['facility_id']);
    $repair = $s['repairs'][positiveId($link['repair_id'])] ?? null;
    $order = $orders[$facility] ?? null;
    $creating = $input['action'] === 'create';
    if (!$order || !$repair || $repair['facility_id'] !== $facility
        || $link['order_id'] !== ($creating ? '' : (string) $order['id'])) {
      throw new HttpError(404, '対応する案件と修繕が見つかりません。');
    }
    if ($repair['equipment_id'] !== null) {
      $target->execute([$order['id'], $repair['equipment_id']]);
      if (!$target->fetchColumn()) {
        throw new HttpError(422, '案件の対象設備または施設全体の修繕を選んでください。', "links.{$index}");
      }
    }
    unset($orders[$facility]);
    $before = repairRecord($db, $facility, $repair['id'], (bool) $s['equipment']);
    if ($before['work_order_id'] !== null || $before['version'] !== $repair['version']) {
      throw new HttpError(409, '修繕が変更されました。', reason: 'VERSION_CONFLICT');
    }
    projectRepairWrite($db, $s, $before, ['work_order_id' => $order['id']], $reason);
    if (!$creating) contractExecute($db, 'UPDATE work_orders SET version=version+1 WHERE id=? AND version=?', [$order['id'], $order['version']]);
  }
  projectHistory($db, $s, $contractId, '修繕関連付け', count($links) . '件を工事の支払に切替／理由：' . $reason);
}

// 旧版で中止・全年度0円精算後も関連が残った案件だけ、同額の再精算で復帰できる。
function projectCanRestoreRepairs(array $s, int $id): bool
{
  $contract = $s['contracts'][$id];
  if ($contract['status'] !== 'cancelled' || array_filter(array_column($contract['years'], 'ordered'))) return false;
  foreach ($s['orders'] as $order) {
    if ($order['contract_id'] === $id && $order['status'] === 'cancelled'
        && $order['repair_visible'] && $order['repair_status'] === 'active') return true;
  }
  return false;
}

function projectRestoreRepairs(PDO $db, array $s, int $contractId, string $reason): void
{
  // 精算後の全年度を照合。完了で作った履歴は契約に残し、中止した案件の既存修繕だけを戻す。
  $query = $db->prepare("SELECT r.* FROM work_orders w JOIN repairs r ON r.work_order_id=w.id
    WHERE w.contract_id=? AND w.status='cancelled' AND r.record_status='active'
      AND NOT EXISTS (SELECT 1 FROM contract_years WHERE contract_id=? AND ordered>0)");
  $query->execute([$contractId, $contractId]);
  $repairs = $query->fetchAll();
  foreach ($repairs as $before) {
    $order = $s['orders'][$before['work_order_id']];
    if ($before['facility_id'] !== $order['facility_id']) throw new HttpError(409, '関連する修繕履歴を確認してください。', reason: 'VERSION_CONFLICT');
    projectRepairWrite($db, $s, $before, ['work_order_id' => null], $reason);
  }
  if ($repairs) projectHistory($db, $s, $contractId, '修繕関連解除', count($repairs) . '件を単独修繕に復帰／理由：' . $reason);
}

// 設備数ではなく案件数で判定する。複数施設の工事は施設別の額を持たない。
function projectRepairAmount(PDO $db, int $contractId): ?int
{
  $query = $db->prepare('SELECT sum(ordered) FROM contract_years WHERE contract_id=?
    HAVING (SELECT count(*) FROM work_orders WHERE contract_id=?)=1');
  $query->execute([$contractId, $contractId]);
  $amount = $query->fetchColumn();
  return $amount === false ? null : $amount;
}

function projectCompleteRepair(PDO $db, array $s, array $order, string $completedOn, string $content, string $reason): int
{
  $id = $order['facility_id'];
  $facility = $s['facilities'][$id] + ['domain' => $s['domain'], 'department_id' => $s['unit']];
  $contract = $s['contracts'][$order['contract_id']];
  $query = $db->prepare('SELECT * FROM repairs WHERE work_order_id=?');
  $query->execute([$order['id']]);
  $before = $query->fetch() ?: null;
  if (($before && $before['facility_id'] !== $id) || ($before['id'] ?? null) !== $order['repair_id']
      || (!$before && $order['status'] === 'completed')) {
    throw new HttpError(409, '関連する修繕履歴を確認してください。', reason: 'VERSION_CONFLICT');
  }
  // 既存修繕の設備は残し、複数設備から代表を選ばない。完了日は全設備について検査する。
  $equipmentId = $before ? $before['equipment_id'] : (count($order['equipment_ids']) === 1 ? $order['equipment_ids'][0] : null);
  $equipment = $equipmentId === null ? null : repairEquipment($db, $facility, (bool) $s['equipment'], $equipmentId, $completedOn, $before, fromProject: true);
  foreach ($order['equipment_ids'] as $target) {
    if ($target !== $equipmentId) repairEquipment($db, $facility, (bool) $s['equipment'], $target, $completedOn, $before, fromProject: true);
  }
  // 修繕テーブルの費用列は必須。一括契約では保存値を表示・集計せず、元修繕の値を残す。
  $values = [
    'facility_id' => $id, 'equipment_id' => $equipmentId, 'work_order_id' => $order['id'], 'repaired_on' => $completedOn,
    'target_name' => $before['target_name'] ?? $order['title'], 'reason' => $before['reason'] ?? '工事完了',
    'content' => $content, 'vendor_id' => $contract['vendor_id'], 'vendor_name' => $contract['vendor'],
    'amount_yen' => projectRepairAmount($db, $contract['id']) ?? $before['amount_yen'] ?? 0,
    'record_status' => 'active',
  ] + repairSnapshot($db, $facility, $equipment, $completedOn, $before, [], $s['user']);
  return projectRepairWrite($db, $s, $before, $values, $reason === '' ? '工事完了' : $reason);
}

function projectSyncRepairs(PDO $db, array $s, int $contractId, string $reason): void
{
  $amount = projectRepairAmount($db, $contractId);
  if ($amount === null) return;
  $query = $db->prepare("SELECT r.* FROM repairs r JOIN work_orders w ON w.id=r.work_order_id
    WHERE w.contract_id=? AND w.status='completed' AND r.record_status='active'");
  $query->execute([$contractId]);
  if (($before = $query->fetch()) && $before['amount_yen'] !== $amount) {
    projectRepairWrite($db, $s, $before, ['amount_yen' => $amount], $reason);
  }
}
