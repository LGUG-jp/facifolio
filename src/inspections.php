<?php
declare(strict_types=1);

const INSPECTION_RESULTS = [
  'normal' => '異常なし', 'observe' => '要経過観察', 'repair_needed' => '要修繕', 'prohibited' => '使用禁止',
];

// 一覧と詳細で、設備 e の全期間の最新の有効記録を参照する。
const LATEST_EQUIPMENT_JOIN = "LEFT JOIN inspections latest ON latest.id=(SELECT i.id FROM inspections i
  WHERE i.facility_id=e.facility_id AND i.equipment_id=e.id AND i.record_status='active'
  ORDER BY i.inspected_on DESC,i.id DESC LIMIT 1)";

function inspectionAccess(PDO $db, int $user): array
{
  return domainAccess($db, $user, 'park', 'inspection');
}

// 呼出側で所管の点検閲覧権限と設備の利用可否を確認する。公園全体の点検は含めない。
function ledgerInspectionProgress(PDO $db, int $department): array
{
  $latest = LATEST_EQUIPMENT_JOIN;
  $query = $db->prepare("SELECT f.id, count(latest.id) AS done, count(e.id) AS total,
      count(*) FILTER (WHERE latest.result_code='prohibited') AS prohibited,
      count(*) FILTER (WHERE latest.result_code='repair_needed') AS repair_needed
    FROM facilities f LEFT JOIN equipments e ON e.facility_id=f.id AND e.status='active'
      AND e.type_master_id IN (SELECT id FROM master_items WHERE domain='park' AND category='equipment_type')
    $latest
    WHERE f.department_id=? AND f.domain='park' GROUP BY f.id");
  $query->execute([$department]);
  $progress = [];
  foreach ($query as $row) {
    $id = $row['id'];
    unset($row['id']);
    $progress[$id] = $row;
  }
  return $progress;
}

// 同じ読取時点で認可した公園・対象だけを渡す。版検出の登録順とは別に、点検日順で直近を選ぶ。
function previousInspections(PDO $db, int $parkId, array $ids): array
{
  $query = $db->prepare("SELECT t.value AS target, i.inspected_on,
      i.duration_minutes, i.result_code, i.finding, i.action_taken
    FROM json_each(?) t JOIN inspections i ON i.id=(
      SELECT id FROM inspections WHERE facility_id=? AND equipment_id IS nullif(t.value,0) AND record_status='active'
      ORDER BY inspected_on DESC,id DESC LIMIT 1)");
  $query->execute([json_encode($ids, JSON_THROW_ON_ERROR), $parkId]);
  $previous = [];
  foreach ($query as $item) {
    $item['result'] = INSPECTION_RESULTS[$item['result_code']];
    $previous[$item['target']] = $item;
  }
  return $previous;
}

// 呼出側で同一トランザクション内の公園の現所管と権限を確認してから読む。
function inspectionCatalog(PDO $db, array $park, ?int $editor = null): array
{
  $department = $park['department_id'];
  $equipmentEnabled = featureEnabled($db, $department, 'park', 'equipment');
  $types = $playgrounds = [];
  $categories = $equipmentEnabled ? "'inspection_type','playground_type'" : "'inspection_type'";
  foreach ($db->query("SELECT id, category, name, active, version FROM master_items
      WHERE domain='park' AND category IN ($categories) ORDER BY sort_order, id") as $item) {
    if ($item['category'] === 'inspection_type') {
      $types[$item['id']] = $item;
    } else {
      $playgrounds[$item['id']] = $item;
    }
  }
  // 現在の利用候補と履歴の検索候補を分ける。
  $query = $db->prepare("SELECT DISTINCT i.local_person_id, i.inspector_person_id, i.inspector_name, i.inspection_type_id
    FROM inspections i JOIN facilities f ON f.id=i.facility_id
    WHERE f.domain='park' AND f.department_id=? AND i.record_status='active'
      AND (i.equipment_id IS NULL OR ?=1) ORDER BY i.inspector_name");
  $query->bindValue(1, $department, PDO::PARAM_INT);
  $query->bindValue(2, (int) $equipmentEnabled, PDO::PARAM_INT);
  $query->execute();
  $people = $usedTypes = [];
  foreach ($query as $item) {
    $people[$item['local_person_id'] ?? 'm' . $item['inspector_person_id']] = $item['inspector_name'];
    $usedTypes[$item['inspection_type_id']] = true;
  }
  $candidates = [];
  if ($editor !== null) {
    foreach (personCandidates($db, 'inspector', $department) as $id => $candidate) {
      $candidates['m' . $id] = $candidate['name'];
    }
  }
  $allowed = masterCandidates($db, 'inspection_type', $department);
  $types = array_intersect_key($types, $allowed + $usedTypes);
  foreach (array_diff_key($types, $allowed) as $id => $item) {
    $types[$id]['active'] = 0;
  }

  // 公園全体は画面上だけ 0 と表す。設備の履歴とは別に先行登録を検出する。
  $filter = $equipmentEnabled ? '' : ' AND equipment_id IS NULL';
  $query = $db->prepare("SELECT ifnull(equipment_id,0), max(id) FROM inspections
    WHERE facility_id=? AND record_status='active' $filter GROUP BY equipment_id");
  $query->execute([$park['id']]);
  $last = $query->fetchAll(PDO::FETCH_KEY_PAIR);
  $targets = [];
  if ($equipmentEnabled) {
    $query = $db->prepare("SELECT e.id, e.name, e.management_no, e.version, e.status, e.installed_on, e.transferred_on, e.transferred_from_equipment_id,
        e.type_master_id, e.playground_type_id, m.name AS type_name, m.semantic_role, m.version AS type_version
      FROM equipments e JOIN master_items m ON m.id=e.type_master_id
      WHERE e.facility_id=? AND m.domain='park' AND m.category='equipment_type'
      ORDER BY CASE WHEN m.semantic_role='playground_target' THEN 0 ELSE 1 END, e.id");
    $query->execute([$park['id']]);
    foreach ($query as $row) {
      $id = $row['id'];
      $targets[$id] = $row + [
        'group' => $row['semantic_role'] === 'playground_target' ? 'play' : 'other',
        'label' => $row['name'] . '（設備ID ' . $id . ($row['management_no'] ? ' ／ ' . $row['management_no'] : '') . '）',
        'revision' => implode('-', [$row['version'], $row['type_version'], $last[$id] ?? 0]),
      ];
    }
    $allowed = masterCandidates($db, 'playground_type', $department);
    $used = array_flip(array_filter(array_column($targets, 'playground_type_id')));
    $playgrounds = array_intersect_key($playgrounds, $allowed + $used);
    foreach (array_diff_key($playgrounds, $allowed) as $id => $item) {
      $playgrounds[$id]['active'] = 0;
    }
  }
  $targets[0] = [
    'label' => '公園全体', 'status' => 'active', 'group' => 'park', 'playground_type_id' => null,
    'revision' => $park['version'] . '-' . ($last[0] ?? 0),
  ];
  $departments = [];
  $confirmation = null;
  if ($editor !== null) {
    $query = $db->prepare("SELECT revision FROM inspection_confirmation_grants
      WHERE user_id=? AND department_id=? AND domain='park' AND allowed=1");
    $query->execute([$editor, $department]);
    $confirmation = $query->fetchColumn() ?: null;
    $query = $db->prepare('SELECT effective_from, department_id AS id, name FROM inspection_department_history
      WHERE facility_id=? ORDER BY effective_from DESC');
    $query->execute([$park['id']]);
    $departments = $query->fetchAll();
    if ($equipmentEnabled) {
      $query = $db->prepare("SELECT h.equipment_id, h.effective_from, h.type_id AS id, h.name
        FROM equipments e JOIN inspection_type_history h ON h.equipment_id=e.id
        WHERE e.facility_id=? AND e.status='active' ORDER BY e.id, h.effective_from DESC");
      $query->execute([$park['id']]);
      foreach ($query as $item) {
        $targets[$item['equipment_id']]['history'][] = $item;
      }
    }
  }
  return compact('department', 'types', 'playgrounds', 'people', 'candidates', 'targets',
    'departments', 'confirmation', 'editor', 'equipmentEnabled');
}

function inspectionHistory(PDO $db, array $park, array $catalog, array $input, bool $canViewAttachments): array
{
  $targets = $catalog['targets'];
  $group = $input['group'] ?? 'all';
  if (!in_array($group, ['all', 'play', 'park', 'other'], true)
      || !in_array($input['status'] ?? '', ['', 'active', 'retired'], true)) {
    throw new HttpError(422, '対象の区分を選択してください。');
  }
  if (!$catalog['equipmentEnabled'] && (!in_array($group, ['all', 'park'], true) || ($input['status'] ?? '') !== '')) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  foreach (['person' => 'people', 'type' => 'types', 'playground' => 'playgrounds', 'target' => 'targets'] as $field => $list) {
    if (($input[$field] ?? '') !== '' && !isset($catalog[$list][$input[$field]])) {
      throw new HttpError(404, '対象が見つかりません。');
    }
  }
  $from = equipmentDate($input, 'from', '開始日');
  $to = equipmentDate($input, 'to', '終了日');
  if ($from && $to && $from > $to) {
    throw new HttpError(422, '終了日は開始日以降にしてください。', 'to');
  }
  foreach ($targets as $id => $row) {
    if (($group !== 'all' && $group !== $row['group'])
        || (($input['status'] ?? '') !== '' && $input['status'] !== $row['status'])
        || (($input['target'] ?? '') !== '' && $input['target'] !== (string) $id)
        || (($input['playground'] ?? '') !== '' && $input['playground'] !== (string) $row['playground_type_id'])) {
      unset($targets[$id]);
    }
  }
  $status = "i.record_status='active'";
  if ($canViewAttachments) {
    $status .= " OR EXISTS (SELECT 1 FROM attachments a WHERE a.target_type='inspection'
      AND a.target_id=i.id AND a.facility_id=i.facility_id AND a.deleted_at IS NULL)";
  }
  $sql = "SELECT i.* FROM inspections i WHERE i.facility_id=? AND ($status)";
  if (!$catalog['equipmentEnabled'] || array_keys($targets) === [0]) {
    $sql .= ' AND i.equipment_id IS NULL';
  }
  $params = [$park['id']];
  $person = $input['person'] ?? '';
  if ($person !== '') {
    $common = str_starts_with($person, 'm');
    $sql .= $common ? ' AND i.inspector_person_id=?' : ' AND i.local_person_id=?';
    $params[] = $common ? substr($person, 1) : $person;
  }
  foreach (['inspected_on >= ' => $from, 'inspected_on <= ' => $to,
    'inspection_type_id = ' => $input['type'] ?? ''] as $filter => $value) {
    if ($value !== null && $value !== '') {
      $sql .= " AND i.$filter?";
      $params[] = $value;
    }
  }
  $query = $db->prepare($sql . ' ORDER BY i.inspected_on DESC, i.id DESC');
  $query->execute($params);
  $latest = $history = $cancelled = [];
  foreach ($query as $record) {
    $id = $record['equipment_id'] ?? 0;
    if (isset($targets[$id])) {
      if ($record['record_status'] !== 'active') {
        $cancelled[] = $record;
        continue;
      }
      $latest[$id] ??= $record;
      $history[] = $record;
    }
  }
  return compact('targets', 'history', 'latest', 'cancelled');
}

function inspectionRows(array $input, array $targets): array
{
  try {
    $rows = json_decode($input['rows'] ?? '', true, 5, JSON_THROW_ON_ERROR);
  } catch (JsonException) {
    $rows = null;
  }
  if (!is_array($rows) || !array_is_list($rows) || !$rows) {
    throw new HttpError(422, '実施した対象を選択してください。', 'targets');
  }
  $selected = [];
  foreach ($rows as $row) {
    if (!is_array($row) || array_filter($row, fn($value) => !is_string($value))
        || !isset($row['target'], $targets[$row['target']])) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    $id = $row['target'];
    if (isset($selected[$id])) {
      throw new HttpError(422, '同じ対象を重複して選択できません。', 'select-' . $id, 'BUSINESS_DUPLICATE');
    }
    $selected[$id] = $row;
  }
  return $selected;
}

// 新しい順に調べる。該当日より後の最古の値は、明示的に推定を選んだ場合に限り使う。
function inspectionCandidate(array $history, string $date): ?array
{
  foreach ($history as $item) {
    if ($item['effective_from'] <= $date) {
      return $item;
    }
  }
  return $history ? $history[array_key_last($history)] : null;
}

function inspectionSnapshot(array $catalog, int $id, array $row, string $date, ?array $department, array &$issues): array
{
  $type = inspectionCandidate($catalog['targets'][$id]['history'] ?? [], $date);
  $available = $department && (!$id || $type);
  $knownDepartment = $department && $department['effective_from'] <= $date;
  $knownType = $type && $type['effective_from'] <= $date;
  $historical = $knownDepartment && (!$id || $knownType);
  $source = $historical ? 'historical' : ($row['source'] ?? '');
  $snapshot = [
    'snapshot_source' => $source, 'department_id_at_event' => null, 'department_name_at_event' => null,
    'type_id_at_event' => null, 'type_name_at_event' => null, 'confirmation_reference' => null, 'confirmed_by' => null,
  ];
  $estimate = $source === 'estimated' && $available;
  if ($knownDepartment || $estimate) {
    $snapshot['department_id_at_event'] = $department['id'];
    $snapshot['department_name_at_event'] = $department['name'];
  }
  if ($knownType || ($id && $estimate)) {
    $snapshot['type_id_at_event'] = $type['id'];
    $snapshot['type_name_at_event'] = $type['name'];
  }
  if ($source === 'confirmed') {
    $snapshot['confirmed_by'] = $catalog['editor'];
    $fields = ['confirmation_reference' => '原資料の参照番号'];
    if (!$knownDepartment) {
      $fields['department_name_at_event'] = '当時の所管名';
    }
    if ($id && !$knownType) {
      $fields['type_name_at_event'] = '当時の設備種別名';
    }
    foreach ($fields as $key => $label) {
      try {
        $snapshot[$key] = textField($row, $key, $label);
      } catch (HttpError $error) {
        $issues["$key-$id"] = $error->getMessage();
      }
    }
  } elseif (!$historical && !$estimate && $source !== 'unknown') {
    $issues["unknown-$id"] = '点検当時の情報の根拠を選択してください。';
  }
  return $snapshot;
}

function validateInspection(PDO $db, int $parkId, array $input, array $catalog, array $rows): array
{
  $date = equipmentDate($input, 'inspected_on', '点検日') ?? throw new HttpError(422, '点検日を入力してください。', 'inspected_on');
  $type = $catalog['types'][$input['type'] ?? ''] ?? null;
  if (!$type || !$type['active']) {
    throw new HttpError(422, '有効な点検種別を選択してください。', 'type');
  }
  $person = $input['person'] ?? '';
  if ($person === '') {
    throw new HttpError(422, '点検者を選択してください。', 'person');
  }
  $name = $catalog['candidates'][$person] ?? throw new HttpError(404, '対象が見つかりません。');
  $department = inspectionCandidate($catalog['departments'], $date);
  $values = $errors = [];
  $latest = $db->prepare("SELECT inspected_on, inspection_type_name, inspector_name,
    coalesce(local_person_id, 'm' || inspector_person_id) AS person, duration_minutes,
    result_code, finding, action_taken FROM inspections
    WHERE facility_id=? AND equipment_id IS ? AND record_status='active' ORDER BY id DESC LIMIT 1");
  foreach ($rows as $id => $row) {
    $target = $catalog['targets'][$id];
    $issues = [];
    $conflict = null;
    $current = null;
    if ($target['status'] !== 'active') {
      $issues["select-$id"] = '撤去済みです。履歴を確認してください。';
      $conflict = 'DELETED_CONFLICT';
    } elseif (($row['revision'] ?? '') !== $target['revision']) {
      $issues["select-$id"] = '対象または点検履歴が更新されました。';
      $conflict = 'VERSION_CONFLICT';
      $latest->execute([$parkId, $id ?: null]);
      $last = $latest->fetch();
      if ($last) {
        $last['result'] = INSPECTION_RESULTS[$last['result_code']];
      }
      $current = array_intersect_key($target, array_flip(['revision', 'label', 'name', 'playground_type_id', 'type_name']));
      $current['type_name'] = $catalog['playgrounds'][$target['playground_type_id']]['name']
        ?? $target['type_name'] ?? '公園全体';
      $current['last'] = $last ?: null;
    }
    $moved = $id ? lastTransferDate($db, $target, $catalog['department']) : null;
    if ($date < ($target['installed_on'] ?? '') || $date < ($moved ?? '')) {
      $issues["select-$id"] ??= '設置日、移設日または移設元の点検日より前です。';
    }
    $playground = $row['playground'] ?? '';
    if ($playground !== '' && ($target['group'] !== 'play' || $target['playground_type_id'] !== null
        || empty($catalog['playgrounds'][$playground]['active']))) {
      $issues["playground-$id"] = '遊具種別を確認してください。';
    }
    if (!isset(INSPECTION_RESULTS[$row['result'] ?? ''])) {
      $issues["result-$id"] = '結果を選択してください。';
    }
    $minutes = $row['minutes'] ?? '';
    if ($minutes !== '' && ((int) $minutes < 0 || (string) (int) $minutes !== $minutes)) {
      $issues["minutes-$id"] = '時間は0以上の整数（分）で入力してください。';
    }
    $values[$id] = [
      'snapshot' => inspectionSnapshot($catalog, $id, $row, $date, $department, $issues),
      'playground' => $playground, 'result' => $row['result'] ?? '', 'minutes' => $minutes === '' ? null : (int) $minutes,
    ];
    foreach (['finding' => '指摘', 'action' => '対応'] as $key => $label) {
      try {
        $values[$id][$key] = textField($row, $key, $label, 1000, false);
      } catch (HttpError $invalid) {
        $issues["$key-$id"] = $invalid->getMessage();
      }
    }
    if ($issues) {
      $errors[] = compact('id', 'issues', 'conflict', 'current');
    }
  }
  if ($errors) {
    $conflicts = array_filter(array_column($errors, 'conflict'));
    if ($conflicts) {
      $updated = array_filter($errors, fn($error) => $error['current'] !== null);
      $previous = previousInspections($db, $parkId, array_column($updated, 'id'));
      foreach ($updated as $index => $error) {
        $errors[$index]['current']['previous'] = $previous[$error['id']] ?? null;
      }
    }
    $reason = $conflicts ? reset($conflicts) : 'VALIDATION_ERROR';
    throw new HttpError($conflicts ? 409 : 422, '入力を確認してください。', array_key_first($errors[0]['issues']),
      $reason, ['errors' => $errors]);
  }
  return compact('date', 'type', 'person', 'name', 'values');
}

function insertInspections(PDO $db, array $park, array $targets, array $data, array $scope, string $hash): array
{
  [$user, $department] = $scope;
  $now = nowJst();
  $db->prepare('INSERT INTO inspection_batches(created_by, department_id, idempotency_key, facility_id, request_hash, created_at)
    VALUES (?, ?, ?, ?, ?, ?)')->execute([...$scope, $park['id'], $hash, $now]);
  $batch = (int) $db->lastInsertId();
  $person = $data['person'];
  $insert = $db->prepare('INSERT INTO inspections(batch_id, facility_id, equipment_id, inspected_on, inspection_type_id,
    inspector_person_id, local_person_id, inspector_name, duration_minutes, result_code, finding, action_taken, department_id_at_event,
    department_name_at_event, type_id_at_event, type_name_at_event, inspection_type_name, snapshot_source,
    confirmation_reference, confirmed_by, created_by, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
  foreach ($data['values'] as $id => $row) {
    $target = $targets[$id];
    if ($row['playground'] !== '') {
      // 既存台帳の未設定欄を明示入力した場合に限り設備自体の版を進める。
      $db->prepare('UPDATE equipments SET playground_type_id=?, version=version+1 WHERE facility_id=? AND id=?')
        ->execute([$row['playground'], $park['id'], $id]);
      audit($db, $user, 'equipment.classify', $id, [
        'before' => ['playground_type_id' => null, 'version' => $target['version']],
        'after' => ['playground_type_id' => (int) $row['playground'], 'version' => $target['version'] + 1],
      ]);
    }
    $snapshot = $row['snapshot'];
    $insert->execute([
      $batch, $park['id'], $id ?: null, $data['date'], $data['type']['id'],
      substr($person, 1), null, $data['name'], $row['minutes'],
      $row['result'], $row['finding'], $row['action'], $snapshot['department_id_at_event'],
      $snapshot['department_name_at_event'], $snapshot['type_id_at_event'], $snapshot['type_name_at_event'],
      $data['type']['name'], $snapshot['snapshot_source'], $snapshot['confirmation_reference'], $snapshot['confirmed_by'], $user, $now,
    ]);
    audit($db, $user, 'inspection.create', (int) $db->lastInsertId(), [
      'batch_id' => $batch, 'department_id' => $department, 'facility_id' => $park['id'],
      'equipment_id' => $id ?: null, 'version' => 1, 'inspected_on' => $data['date'],
    ] + $snapshot);
  }
  // 再送時に後続の別の登録を確認済みにしないよう、保存直後の版だけを返す。
  $targets = inspectionCatalog($db, $park)['targets'];
  $revisions = array_map(fn($t) => $t['revision'], array_intersect_key($targets, $data['values']));
  $db->prepare('UPDATE inspection_batches SET revisions=? WHERE id=?')
    ->execute([json_encode($revisions, JSON_THROW_ON_ERROR), $batch]);
  return ['person' => $person, 'saved' => count($data['values']), 'revisions' => $revisions];
}

function processInspection(PDO $db, array $input, bool $save): array
{
  $user = currentUser($db)['id'];
  $department = positiveId($input['department_id'] ?? '');
  $park = editablePark($db, inspectionAccess($db, $user), $department, positiveId($input['id'] ?? ''));
  $catalog = inspectionCatalog($db, $park, $user);
  $rows = inspectionRows($input, $catalog['targets']);
  if (isset($input['confirmed'])) {
    throw new HttpError(422, '点検表を開き直し、対象ごとに当時情報を確認してください。');
  }
  $confirmation = null;
  foreach ($rows as $row) {
    if (($row['source'] ?? '') === 'confirmed') {
      $confirmation = $catalog['confirmation'] ?? throw new HttpError(403, '原資料を確認する資格がありません。');
      break;
    }
  }
  $key = saveKey($input);
  $scope = [$user, $department, $key];
  $hash = hash('sha256', serialize([$park['id'], $scope, $rows, $input['inspected_on'] ?? '',
    $input['type'] ?? '', $input['person'] ?? '', $input['inspector'] ?? '']));
  $query = $db->prepare('SELECT * FROM inspection_batches WHERE created_by=? AND department_id=? AND idempotency_key=?');
  $query->execute($scope);
  if ($prior = $query->fetch()) {
    // 保存済みの対象も現在の閲覧範囲内であることを確認してから結果を返す。
    if ($prior['facility_id'] !== $park['id']) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    $query = $db->prepare('SELECT facility_id, equipment_id, inspector_person_id, local_person_id FROM inspections WHERE batch_id=?');
    $query->execute([$prior['id']]);
    $saved = $query->fetchAll();
    foreach ($saved as $item) {
      if ($item['facility_id'] !== $park['id'] || !isset($catalog['targets'][$item['equipment_id'] ?? 0])) {
        throw new HttpError(404, '対象が見つかりません。');
      }
    }
    if (!$save || $prior['request_hash'] !== $hash || count($rows) !== count($saved)
        || (count($saved) === 1 && strtotime($prior['created_at']) + 86400 <= time())) {
      throw new HttpError(409, '受付済みの操作です。履歴を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    return ['saved' => count($saved), 'revisions' => json_decode($prior['revisions'], true, flags: JSON_THROW_ON_ERROR),
      'person' => $saved[0]['local_person_id'] ?? 'm' . $saved[0]['inspector_person_id']];
  }
  if ($park['status'] === 'retired') {
    throw new HttpError(409, '廃止済みの公園には点検を登録できません。', reason: 'DELETED_CONFLICT');
  }
  $data = validateInspection($db, $park['id'], $input, $catalog, $rows);
  // 入力画面を開いた後の改名も反映し、実際に確認した表示名を確定時に照合する。
  $summary = [
    'park' => $park['name'], 'department' => $park['department'], 'type' => $data['type']['name'],
    'inspector' => $data['name'], 'targets' => [],
  ];
  foreach ($data['values'] as $id => $row) {
    $target = $catalog['targets'][$id];
    $playground = $target['playground_type_id'] ?? $row['playground'];
    $summary['targets'][$id] = [
      'label' => $target['label'],
      'type' => $catalog['playgrounds'][$playground]['name'] ?? $target['type_name'] ?? '公園全体',
      'snapshot' => $row['snapshot'],
    ];
  }
  $proof = hash('sha256', serialize([$hash, $data, $park, $summary, $confirmation]));
  if (!$save) {
    $_SESSION['inspection_previews'][$key] = $proof;
    $_SESSION['inspection_previews'] = array_slice($_SESSION['inspection_previews'], -10, null, true);
    return ['checked' => count($rows)] + $summary;
  }
  if (($_SESSION['inspection_previews'][$key] ?? null) !== $proof) {
    throw new HttpError(409, '登録内容または設定が変わりました。全件を確認し直してください。', reason: 'VERSION_CONFLICT');
  }
  return insertInspections($db, $park, $catalog['targets'], $data, $scope, $hash);
}

function inspectionRequest(PDO $db, array $input): array
{
  if (($input['action'] ?? '') === 'preview') {
    return readSnapshot($db, fn() => processInspection($db, $input, false));
  }
  if (($input['action'] ?? '') !== 'save') {
    throw new HttpError(400, '操作を確認してください。');
  }
  $result = transaction($db, function () use ($db, $input) {
    $db->exec('SAVEPOINT inspection_rows');
    try {
      $saved = processInspection($db, $input, true);
      $saved['previous'] = previousInspections($db, (int) $input['id'], array_keys($saved['revisions']));
      return $saved;
    } catch (HttpError $error) {
      // 拒否監査だけを確定し、将来保存途中に検証が増えても業務データは残さない。
      $db->exec('ROLLBACK TO inspection_rows');
      if (!in_array($error->status, [403, 404, 409], true)) {
        throw $error;
      }
      audit($db, currentUser($db)['id'], $error->status === 409 ? 'inspection.conflict' : 'inspection.denied',
        null, ['status' => $error->status, 'reason' => $error->reason]);
      return $error;
    }
  });
  if ($result instanceof HttpError) {
    throw $result;
  }
  unset($_SESSION['inspection_previews'][$input['key']]);
  return $result;
}

// 点検履歴と同じく、現所管の台帳行を分母とする。対象ごとの最新の有効記録だけを結合する。
function inspectionCoverage(PDO $db, array &$view, array $input): void
{
  $unit = positiveId($input['department_id'] ?? '');
  $access = inspectionAccess($db, $view['user']['id']);
  if (!isset($access[$unit])) throw new HttpError(404, '対象が見つかりません。');
  $equipment = featureEnabled($db, $unit, 'park', 'equipment');
  $groups = ['park' => '公園全体'];
  if ($equipment) $groups += ['play' => '遊具', 'other' => 'その他の設備'];
  $group = $input['group'] ?? 'park';
  $status = $input['status'] ?? '';
  $show = $input['show'] ?? 'missing';
  if (!isset($groups[$group]) || !in_array($show, ['all','missing'], true)
      || !in_array($status, $equipment ? ['', 'active', 'retired'] : [''], true)) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $view['department'] = $access[$unit]['name'];
  $view['input'] = $input;
  // 左ナビからも同じ公園・タブを引き継ぐため、詳細のリンクから開いた場合だけ操作に戻す。
  $fromDetail = ($input['from_detail'] ?? '') === '1' && isset($input['id'])
    && (explode('-', ledgerLayout($input))[3] ?? '') === 'work';
  $view += parkLedgerReturn($input, $unit, detailAnchor: $fromDetail ? 'inspection-coverage' : 'detail');
  if ($fromDetail) $view['back']['from_detail'] = '1';
  $view += compact('groups', 'group', 'unit', 'status', 'show', 'equipment');
  $from = equipmentDate($input, 'from', '開始日');
  $to = equipmentDate($input, 'to', '終了日');
  if ($from && $to && $from > $to) {
    throw new HttpError(422, '終了日は開始日以降にしてください。', 'to');
  }
  $params = ['unit' => $unit];
  $targets = "SELECT id AS park_id, name AS park_name, 'park' AS category,
      NULL AS equipment_id, NULL AS equipment_name, NULL AS equipment_status FROM parks";
  if ($equipment) {
    $targets .= " UNION ALL SELECT p.id, p.name,
      CASE WHEN m.semantic_role='playground_target' THEN 'play' ELSE 'other' END,
      e.id, e.name, e.status FROM parks p JOIN equipments e ON e.facility_id=p.id
      JOIN master_items m ON m.id=e.type_master_id AND m.domain='park' AND m.category='equipment_type'";
    if ($status !== '') {
      $targets .= ' WHERE e.status=:status';
      $params['status'] = $status;
    }
  }
  $period = '';
  if ($from) {
    $period .= ' AND i.inspected_on>=:from';
    $params['from'] = $from;
  }
  if ($to) {
    $period .= ' AND i.inspected_on<=:to';
    $params['to'] = $to;
  }
  $query = $db->prepare("WITH parks AS (SELECT id,name FROM facilities WHERE department_id=:unit AND domain='park'),
    targets AS ($targets)
    SELECT t.*, latest.inspected_on, latest.result_code FROM targets t
    LEFT JOIN inspections latest ON latest.id=(
      SELECT i.id FROM inspections i WHERE i.facility_id=t.park_id AND i.equipment_id IS t.equipment_id
        AND i.record_status='active' $period ORDER BY i.inspected_on DESC,i.id DESC LIMIT 1
    ) ORDER BY t.park_name,t.park_id,t.equipment_id");
  $query->execute($params);
  $totals = $done = array_fill_keys(array_keys($groups), 0);
  $offset = positiveId($input['start'] ?? '1') - 1;
  $rows = [];
  $count = 0;
  foreach ($query as $row) {
    $key = $row['category'];
    ++$totals[$key];
    if ($row['inspected_on'] !== null) ++$done[$key];
    if ($key !== $group || ($show === 'missing' && $row['inspected_on'] !== null)) continue;
    if (++$count > $offset && count($rows) < 50) $rows[] = $row;
  }
  $view += compact('totals', 'done', 'rows', 'count', 'offset', 'from', 'to');
}
