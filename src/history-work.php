<?php
declare(strict_types=1);

const HISTORY_WORK_COLUMNS = [
  'equipment_id' => '設備ID', 'work_on' => '作業日', 'work_type_id' => '作業種別ID', 'workers' => '作業員ID一覧',
  'duration_minutes' => '時間分', 'status' => '状態', 'content' => '内容',
  'source' => '当時情報の根拠', 'confirmation_reference' => '原資料参照番号',
  'department_name_at_event' => '当時所管名', 'type_name_at_event' => '当時設備種別名',
];

function historyWork(PDO $db, array $context, array $row): array
{
  $user = $context['user'];
  $unit = $context['unit'];
  $batch = workBatchRevision($db, $user, $unit);
  if (!$batch) throw new HttpError(403, '日誌の一括登録資格が必要です。');
  $catalog = workCatalog($db, $user, $unit, null);
  $confirmation = historySnapshotInput($row, $catalog);
  if ($context['repeat']) {
    // 取込後の訂正で公園全体から設備作業に変わった場合も、現在の閲覧範囲で照合する。
    $query = $db->prepare('SELECT 1 FROM work_logs WHERE id=? AND facility_id=?
      AND (equipment_id IS NULL OR CAST(? AS INTEGER)=1)');
    $query->execute([$context['target_id'], $context['facility']['id'], (int) $catalog['equipmentEnabled']]);
    if (!$query->fetchColumn() || ($row['equipment_id'] !== '' && !$catalog['equipmentEnabled'])) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    return [];
  }

  $item = array_intersect_key($row, HISTORY_WORK_COLUMNS + ['facility_id' => '台帳ID']);
  unset($item['workers'], $item['work_on']);
  try {
    [$items, $people, $versions] = workValidate($db, [
      'mode' => 'create', 'work_on' => $row['work_on'],
      'workers' => json_encode(explode('|', $row['workers']), JSON_THROW_ON_ERROR),
      'rows' => json_encode([$item], JSON_THROW_ON_ERROR),
    ], $catalog, null);
  } catch (HttpError $error) {
    // 日誌画面での行番号を取り除き、CSV側の行・列だけを案内する。
    $field = preg_replace('/^row_1_/', '', $error->field);
    throw new HttpError($error->status === 404 ? 422 : $error->status, preg_replace('/^1行目：/', '', $error->getMessage()), $field);
  }
  $values = $items[0];
  if ($values['equipment_id']) {
    $query = $db->prepare('SELECT installed_on, transferred_on, transferred_from_equipment_id FROM equipments
      WHERE id=? AND facility_id=?');
    $query->execute([$values['equipment_id'], $values['facility_id']]);
    $equipment = $query->fetch() ?: throw new HttpError(404, '設備が見つかりません。', 'equipment_id');
    if ($values['work_on'] < ($equipment['installed_on'] ?? '')
        || $values['work_on'] < (lastTransferDate($db, $equipment, $unit) ?? '')) {
      throw new HttpError(422, '設備の設置日・移設日より前の作業は移行できません。', 'work_on');
    }
  }
  historyCheckConfirmation($row, [
    'snapshot_source' => $values['snapshot_source'], 'department_id_at_event' => $values['department_id'],
    'type_id_at_event' => $values['equipment_type_id'],
  ]);
  $id = writeWork($db, $user, $values, $people, null, '');
  audit($db, $user, 'work_log.create', $id, [
    'department_id' => $unit, 'facility_id' => $values['facility_id'], 'version' => 1, 'workers' => count($people),
  ]);
  $target = $values['equipment_id'] ? $values['equipment_name'] . '（設備ID ' . $values['equipment_id'] . '）' : '公園全体';
  $workers = array_map(fn($id) => $people[$id] . "（作業員ID $id）", array_keys($people));
  $summary = implode(' ／ ', [$row['work_on'], $target, $values['work_type_name'], implode('、', $workers),
    WORK_STATUSES[$row['status']], WORK_SOURCES[$values['snapshot_source']], $values['department_name'],
    $values['equipment_id'] ? ($values['equipment_type_name'] ?? '種別不明') : '公園全体']);
  $proof = [$values, $people, $versions, $batch, $confirmation];
  return compact('id', 'summary', 'proof');
}
