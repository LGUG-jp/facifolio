<?php
declare(strict_types=1);

// 添付機能と台帳の所属は呼出元で確認済み。履歴の当時の所管や移設元の所管は認可に使わない。
function attachmentSubject(PDO $db, int $user, array $facility, array $input): array
{
  $type = $input['target_type'] ?? 'ledger';
  $feature = match ($type) {
    'ledger', 'equipment', 'inspection', 'work_log' => $type,
    'repair_before', 'repair_after' => 'repair',
    default => throw new HttpError(404, '対象が見つかりません。'),
  };
  $domain = $facility['domain'];
  $department = $facility['department_id'];
  $id = $facility['id'];
  if ($feature !== 'ledger' && !featureEnabled($db, $department, $domain, $feature)) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  if ($type === 'ledger') {
    if (array_key_exists('target_id', $input)) throw new HttpError(404, '対象が見つかりません。');
    return ['type' => $type, 'target' => null, 'ids' => [], 'version' => $facility['version'],
      'label' => DOMAIN_NAMES[$domain] . "台帳 ID {$id}　{$facility['name']}", 'editable' => true];
  }

  if (!is_string($input['target_id'] ?? null)) throw new HttpError(404, '対象が見つかりません。');
  $target = positiveId($input['target_id']);
  if ($type === 'equipment') {
    // 移設先のない末端からだけ、記録された移設元を順にたどる。旧 URL では取得させない。
    $query = $db->prepare("WITH RECURSIVE chain(id, previous, depth) AS (
      SELECT e.id, e.transferred_from_equipment_id, 0 FROM equipments e
        JOIN master_items m ON m.id=e.type_master_id
        WHERE e.facility_id=? AND e.id=? AND m.domain='park' AND m.category='equipment_type'
          AND NOT EXISTS (SELECT 1 FROM equipments n WHERE n.transferred_from_equipment_id=e.id)
      UNION ALL
      SELECT e.id, e.transferred_from_equipment_id, c.depth+1 FROM chain c JOIN equipments e ON e.id=c.previous
    ) SELECT c.id, e.name, e.status, e.version FROM chain c
      LEFT JOIN equipments e ON c.depth=0 AND e.id=c.id ORDER BY c.depth");
    $query->execute([$id, $target]);
    $current = $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
    $ids = [$target];
    while (($previous = $query->fetchColumn()) !== false) $ids[] = $previous;
    $active = $current['status'] === 'active';
    return ['type' => $type, 'target' => $target, 'ids' => $ids, 'version' => $current['version'],
      'label' => "設備 ID {$target}　{$current['name']}" . ($active ? '' : '（撤去済み）'), 'editable' => $active];
  }

  [$name, $table, $date, $title] = match ($feature) {
    'inspection' => ['点検', 'inspections', 'inspected_on', 'inspection_type_name'],
    'work_log' => ['作業日誌', 'work_logs', 'work_on', 'work_type_name'],
    'repair' => [$type === 'repair_before' ? '修繕前' : '修繕後', 'repairs', 'repaired_on', 'target_name'],
  };
  $scope = $feature === 'repair' ? repairEquipmentScope(featureEnabled($db, $department, $domain, 'equipment')) : '';
  $query = $db->prepare("SELECT equipment_id, record_status, version, $date AS day, $title AS title
    FROM $table r WHERE facility_id=? AND id=? $scope
      AND (equipment_id IS NULL OR EXISTS (SELECT 1 FROM equipments e WHERE e.id=r.equipment_id AND e.facility_id=r.facility_id))");
  $query->execute([$id, $target]);
  $row = $query->fetch();
  if (!$row || ($row['equipment_id'] !== null && !featureEnabled($db, $department, $domain, 'equipment'))) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $active = $row['record_status'] === 'active';
  $editable = $active && match ($feature) {
    'repair' => isset(repairGrants($db, $user, $department)[$id][repairYear($row['day'])]['correct']),
    'work_log' => workCanCorrect($db, $user, $department, $id, $row['day']),
    'inspection' => true,
  };
  $label = "$name ID {$target}　{$row['day']}　{$row['title']}";
  if ($row['equipment_id'] !== null) $label .= "（設備 ID {$row['equipment_id']}）";
  if (!$active) $label .= '（取消済み）';
  return ['type' => $type, 'target' => $target, 'ids' => [$target], 'version' => $row['version'],
    'label' => $label, 'editable' => $editable];
}
