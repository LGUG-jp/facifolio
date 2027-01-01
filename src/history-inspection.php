<?php
declare(strict_types=1);

const HISTORY_INSPECTION_COLUMNS = [
  'equipment_id' => '設備ID', 'inspected_on' => '点検日', 'type' => '点検種別ID', 'person' => '点検者ID',
  'result' => '結果', 'minutes' => '時間分', 'finding' => '指摘', 'action' => '対応',
  'source' => '当時情報の根拠', 'confirmation_reference' => '原資料参照番号',
  'department_name_at_event' => '当時所管名', 'type_name_at_event' => '当時設備種別名',
];

// 点検と日誌で根拠の指定方法を揃え、確認資格は各業務のものを使う。
function historySnapshotInput(array &$row, array $catalog): ?string
{
  if ($row['source'] === '') $row['source'] = 'unknown';
  if ($row['source'] === 'confirmed') {
    if (!$catalog['confirmation']) throw new HttpError(403, '原資料確認資格が必要です。', 'source');
    return $catalog['confirmation'];
  }
  if (!in_array($row['source'], ['unknown', 'estimated'], true)
      || $row['confirmation_reference'] !== '' || $row['department_name_at_event'] !== '' || $row['type_name_at_event'] !== '') {
    throw new HttpError(422, '当時情報の根拠と原資料の入力を確認してください。', 'source');
  }
  return null;
}

function historyCheckConfirmation(array $row, array $snapshot): void
{
  if ($row['source'] !== 'confirmed') return;
  if ($snapshot['snapshot_source'] !== 'confirmed'
      || ($row['department_name_at_event'] !== '' && $snapshot['department_id_at_event'] !== null)
      || ($row['type_name_at_event'] !== '' && ($row['equipment_id'] === '' || $snapshot['type_id_at_event'] !== null))) {
    throw new HttpError(422, '原資料確認で補う項目以外は空欄にしてください。', 'source');
  }
}

function historyInspection(PDO $db, array $context, array $row): array
{
  $park = $context['facility'];
  $catalog = inspectionCatalog($db, $park, $context['user']);
  $confirmation = historySnapshotInput($row, $catalog);
  $equipment = $row['equipment_id'] === '' ? 0 : $row['equipment_id'];
  if ($equipment === '0' || !isset($catalog['targets'][$equipment])) {
    throw new HttpError(422, 'この公園の設備IDか、公園全体なら空欄を指定してください。', 'equipment_id');
  }
  $target = $catalog['targets'][$equipment];
  if ($context['repeat']) return [];

  $inspector = $row['person'];
  $person = personCandidates($db, 'inspector', $context['unit'])[$inspector]
    ?? throw new HttpError(422, '有効な点検者を指定してください。', 'person');
  $row['person'] = 'm' . $inspector;
  $row['revision'] = $target['revision'];
  try {
    $data = validateInspection($db, $park['id'], $row, $catalog, [$equipment => $row]);
  } catch (HttpError $error) {
    $issues = $error->latest['errors'][0]['issues'] ?? [];
    if (!$issues) throw $error;
    $field = explode('-', array_key_first($issues))[0];
    throw new HttpError($error->status, reset($issues), match ($field) {
      'select' => 'equipment_id', 'unknown' => 'source', default => $field,
    }, $error->reason);
  }
  $snapshot = $data['values'][$equipment]['snapshot'];
  historyCheckConfirmation($row, $snapshot);
  $scope = [$context['user'], $context['unit'], $context['key']];
  insertInspections($db, $park, $catalog['targets'], $data, $scope, hash('sha256', serialize($row)));
  $query = $db->prepare('SELECT i.id FROM inspections i JOIN inspection_batches b ON b.id=i.batch_id
    WHERE b.created_by=? AND b.department_id=? AND b.idempotency_key=?');
  $query->execute($scope);
  $id = (int) $query->fetchColumn();
  if (!$id) throw new RuntimeException('点検の登録結果を確認できませんでした。');
  $summary = implode(' ／ ', [$data['date'], $target['label'], $data['type']['name'],
    $data['name'] . "（点検者ID $inspector）", INSPECTION_RESULTS[$row['result']], WORK_SOURCES[$snapshot['snapshot_source']],
    $snapshot['department_name_at_event'] ?? '所管不明', $equipment ? ($snapshot['type_name_at_event'] ?? '種別不明') : '公園全体']);
  // revision 末尾には同じ取込で先に採番した点検IDが入るため、参照先の版だけを比較する。
  $proof = [$data, $person, $confirmation, $target['version'] ?? null, $target['type_version'] ?? null];
  return compact('id', 'summary', 'proof');
}
