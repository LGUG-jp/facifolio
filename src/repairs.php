<?php
declare(strict_types=1);

function repairYear(string $date): int
{
  return (int) substr($date, 0, 4) - (int) (substr($date, 5, 2) < '04');
}

function repairGrants(PDO $db, int $user, int $department): array
{
  $query = $db->prepare('SELECT * FROM repair_grants WHERE user_id=? AND department_id=?');
  $query->execute([$user, $department]);
  $grants = [];
  foreach ($query as $grant) {
    $grants[$grant['facility_id']][$grant['fiscal_year']][$grant['operation']] = $grant['revision'];
  }
  return $grants;
}

function repairDisplay(array $row, array $grants): array
{
  $rights = $grants[$row['facility_id']][repairYear($row['repaired_on'])] ?? [];
  $project = isset($row['work_order_id']);
  $row['amount_yen'] = $project ? null : (string) $row['amount_yen'];
  $row['can_correct'] = !$project && $row['record_status'] === 'active' && isset($rights['correct']);
  $row['can_cancel'] = !$project && $row['record_status'] === 'active' && isset($rights['cancel']);
  if ($project) {
    $row['project'] = true;
    unset($row['work_order_id'], $row['vendor_id'], $row['vendor_name']);
  }
  unset($row['confirmation_reference'], $row['confirmed_by'], $row['created_by'], $row['created_at'], $row['void_reason'], $row['voided_at']);
  return $row;
}

function repairVendors(PDO $db, int $unit): array
{
  $query = $db->prepare('SELECT id,name FROM vendors WHERE active=1 AND NOT EXISTS
    (SELECT 1 FROM vendor_hidden WHERE department_id=? AND vendor_id=vendors.id) ORDER BY sort_order,id');
  $query->execute([$unit]);
  return $query->fetchAll();
}

function recentRepairStart(string $to): string
{
  return (new DateTimeImmutable($to))->modify('-29 days')->format('Y-m-d');
}

// 一括工事では修繕行の設備IDが空でも、案件の対象設備があれば施設全体の修繕ではない。
function repairEquipmentScope(bool $equipment): string
{
  return $equipment ? '' : ' AND r.equipment_id IS NULL AND NOT EXISTS
    (SELECT 1 FROM work_order_equipment we WHERE we.work_order_id=r.work_order_id)';
}

function recentRepairScope(bool $equipment): string
{
  return " FROM repairs r JOIN facilities f ON r.facility_id=f.id
    WHERE f.domain=? AND f.department_id=? AND r.record_status='active' AND r.repaired_on BETWEEN ? AND ?"
    . repairEquipmentScope($equipment);
}

// 契約全体の閲覧可否とは別に、この施設の修繕に関係する設備だけを取得する。
function repairProjectEquipment(PDO $db, string $domain, int $unit): array
{
  $query = $db->prepare('SELECT r.id AS repair_id,e.id,e.name FROM repairs r
    JOIN facilities f ON f.id=r.facility_id
    JOIN work_order_equipment we ON we.work_order_id=r.work_order_id
    JOIN equipments e ON e.id=we.equipment_id AND e.facility_id=r.facility_id
    WHERE f.domain=? AND f.department_id=? AND e.id IS NOT r.equipment_id ORDER BY r.id,e.id');
  $query->execute([$domain, $unit]);
  $items = [];
  foreach ($query as $row) $items[$row['repair_id']][] = ['id' => $row['id'], 'name' => $row['name']];
  return $items;
}

// 現在の領域・所管を起点に候補と明細を同じ読取時点で絞る。当時の所管は認可に使わない。
function repairPage(PDO $db, array &$view, array $input): void
{
  $domain = $view['domain'];
  $user = $view['user']['id'];
  $access = domainAccess($db, $user, $domain, 'repair');
  $recent = null;
  if (isset($input['recent'])) {
    $department = positiveId($input['department_id'] ?? '');
    if (!in_array($input['recent'], ['summary', 'detail'], true) || !isset($access[$department])
        || isset($input['facility_id'])) {
      throw new HttpError(404, 'この所管の修繕を表示できません。機能設定と閲覧権限を確認してください。');
    }
    $access = [$department => $access[$department]];
    // 日付をまたいでも明細と復帰先は最初に開いた期間を使う。
    $today = substr(nowJst(), 0, 10);
    $to = equipmentDate($input, 'until', '基準日') ?? $today;
    if ($to > $today) throw new HttpError(422, '基準日は本日以前にしてください。');
    $from = recentRepairStart($to);
    $recent = ['mode' => $input['recent'], 'name' => $access[$department]['name'],
      'department' => $department, 'from' => $from, 'to' => $to];
  }
  $facilities = $records = $vendors = [];
  foreach ($access as $unit => $role) {
    $staff = $role['role'] === 'staff';
    $equipment = featureEnabled($db, $unit, $domain, 'equipment');
    $projectEquipment = null;
    if (($recent['mode'] ?? '') === 'summary') {
      $query = $db->prepare("SELECT r.id,r.repaired_on,r.facility_id,r.facility_name,r.target_name,
          r.equipment_name,CASE WHEN r.work_order_id IS NULL THEN CAST(r.amount_yen AS TEXT) END AS amount_yen,
          r.work_order_id IS NOT NULL AS project,r.record_status" . recentRepairScope($equipment));
      $query->execute([$domain, $unit, $recent['from'], $recent['to']]);
      foreach ($query as $row) {
        if ($row['project'] && $equipment) {
          $projectEquipment ??= repairProjectEquipment($db, $domain, $unit);
          if (isset($projectEquipment[$row['id']])) $row['project_equipment'] = $projectEquipment[$row['id']];
        }
        $records[] = $row;
      }
      continue;
    }
    $attachments = featureEnabled($db, $unit, $domain, 'attachment');
    $grants = $staff ? repairGrants($db, $user, $unit) : [];
    $vendors[$unit] = $staff ? repairVendors($db, $unit) : [];
    $query = $db->prepare('SELECT id,name,management_no,address,reading,alias,status,department_id
      FROM facilities WHERE domain=? AND department_id=? ORDER BY name,id');
    $query->execute([$domain, $unit]);
    foreach ($query as $facility) {
      $facilities[$facility['id']] = $facility + ['role' => $role['role'], 'department_name' => $role['name'],
        'equipment_enabled' => $equipment, 'equipment' => [], 'attachments' => $attachments,
        'confirm_years' => array_keys(array_filter($grants[$facility['id']] ?? [], fn($g) => isset($g['confirm'])))];
    }
    if ($equipment && $staff) {
      $query = $db->prepare('SELECT e.id,e.name,e.management_no,e.status,e.facility_id
        FROM equipments e JOIN facilities f ON f.id=e.facility_id WHERE f.domain=? AND f.department_id=? ORDER BY e.id');
      $query->execute([$domain, $unit]);
      foreach ($query as $item) $facilities[$item['facility_id']]['equipment'][] = $item;
    }
    $query = $db->prepare('SELECT r.* FROM repairs r JOIN facilities f ON r.facility_id=f.id
      WHERE f.domain=? AND f.department_id=?' . repairEquipmentScope($equipment));
    $query->execute([$domain, $unit]);
    $projects = null;
    foreach ($query as $row) {
      $record = repairDisplay($row, $grants);
      if (isset($row['work_order_id'])) {
        if ($equipment) {
          $projectEquipment ??= repairProjectEquipment($db, $domain, $unit);
          if (isset($projectEquipment[$row['id']])) $record['project_equipment'] = $projectEquipment[$row['id']];
        }
        $projects ??= featureEnabled($db, $unit, $domain, 'projects')
          ? projectState($db, $view['user'], $domain, $unit) : [];
        $order = $projects['orders'][$row['work_order_id']] ?? null;
        $contract = $projects['contracts'][$order['contract_id'] ?? 0] ?? null;
        if ($contract && $order['facility_id'] === $row['facility_id'] && $order['repair_id'] === $row['id']) {
          $record['project_url'] = '/?page=projects' . ledgerSuffix([
            'domain' => $domain, 'department_id' => $unit, 'selected' => $contract['id'],
            'year' => array_key_first($contract['years']),
          ]);
          $record['project_status'] = $order['status'];
          $record['vendor_name'] = $contract['vendor'];
          $record['unallocated'] = count(array_unique(array_column($contract['targets'], 'facility_id'))) > 1;
          if (!$record['unallocated'] && $order['status'] === 'completed') $record['amount_yen'] = (string) $row['amount_yen'];
        }
      }
      $records[] = $record;
    }
  }
  $id = isset($input['facility_id']) ? positiveId($input['facility_id']) : null;
  if (!$access || ($id && !isset($facilities[$id])) || isset($input['equipment_id']) || isset($input['repair_id'])) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $back = ledgerFilters($input, 'back_');
  if (($recent['mode'] ?? '') === 'detail') {
    $view['recentReturn'] = 'repairs' . ledgerSuffix([
      'domain' => $domain, 'department_id' => $recent['department'], 'recent' => 'summary', 'until' => $recent['to'],
    ] + ledgerBackFilters($back) + array_intersect_key($input, array_flip(['id', 'q', 'layout', 'selected_repair', 'scroll'])));
  }
  $back['q'] = textField($input, 'q', '検索語', 100, false);
  $back['layout'] = ledgerLayout($input);
  if ($id && (explode('-', $back['layout'])[3] ?? '') === 'repair') {
    $view['historyAnchor'] = ($input['new'] ?? '') === '1' ? 'repair-entry' : 'repair-history';
  }
  if (!empty($input['department_id'])) $back['department_id'] = positiveId($input['department_id']);
  if ($id || isset($input['id'])) $back['id'] = $id ?? positiveId($input['id']);
  if ($id) $back['department_id'] = $facilities[$id]['department_id'];
  $view['detail'] = LEDGERS[$domain] . ledgerSuffix(array_filter($back, fn($value) => $value !== ''));
  $view['key'] = newKey();
  $view['repairs'] = ['recent' => $recent, 'facilities' => array_values($facilities), 'records' => $records, 'vendors' => $vendors];
}

function repairText(array $input, string $field, string $label, int $max): string
{
  $value = str_replace(["\r\n", "\r"], "\n", $input[$field] ?? '');
  textField([$field => str_replace("\n", ' ', $value)], $field, $label, $max);
  return mb_trim($value);
}

function repairSnapshot(PDO $db, array $facility, ?array $equipment, string $date, ?array $before, array $input, int $user): array
{
  $snapshot = ledgerSnapshotAt($db, $facility, $date);
  $type = null;
  if ($equipment) {
    $query = $db->prepare('SELECT type_id,name FROM inspection_type_history WHERE equipment_id=? AND effective_from<=?
      ORDER BY effective_from DESC LIMIT 1');
    $query->execute([$equipment['id'], $date]);
    $type = $query->fetch();
  }
  $snapshot += [
    'equipment_name' => $equipment['name'] ?? null,
    'equipment_type_id_at_event' => $type['type_id'] ?? null, 'equipment_type_name_at_event' => $type['name'] ?? null,
  ];
  $source = $input['source'] ?? 'auto';
  if (!in_array($source, ['auto','confirmed','estimated'], true)) {
    throw new HttpError(422, '当時情報の根拠を選択してください。', 'auto');
  }
  $snapshot += ['confirmation_reference' => null, 'confirmed_by' => null];
  // 根拠を変えない訂正では、同じ対象の確定済み情報をそのまま保持する。
  if ($source === 'auto' && $before && $before['repaired_on'] === $date
      && $before['equipment_id'] === ($equipment['id'] ?? null)) {
    return array_intersect_key($before, $snapshot + ['snapshot_source' => true]);
  }
  if ($before && $before['repaired_on'] === $date && $before['snapshot_source'] === 'historical') {
    foreach ($snapshot as $field => $value) {
      if (!str_starts_with($field, 'equipment_') || $before['equipment_id'] === ($equipment['id'] ?? null)) {
        $snapshot[$field] = $before[$field];
      }
    }
  }
  $fields = ['department' => '当時の所管名'];
  if (!$snapshot['type_unset_at_event']) $fields['type'] = '当時の公園・施設種別名';
  if ($equipment) $fields['equipment_type'] = '当時の設備種別名';
  $missing = array_filter($fields, fn($key) => $snapshot[$key . '_name_at_event'] === null, ARRAY_FILTER_USE_KEY);
  $snapshot['snapshot_source'] = $missing ? 'unknown' : 'historical';
  if (!$missing || $source === 'auto') return $snapshot;
  if ($source === 'confirmed') {
    $snapshot['confirmed_by'] = $user;
    $snapshot['confirmation_reference'] = textField($input, 'confirmation_reference', '参照番号');
    foreach ($missing as $key => $label) {
      $field = $key . '_name_at_event';
      $snapshot[$field] = textField($input, $field, $label);
    }
  } else {
    $oldest = oldestLedgerSnapshot($db, $facility);
    if ($equipment) {
      $first = $db->prepare('SELECT type_id AS equipment_type_id,name AS equipment_type_name FROM inspection_type_history
        WHERE equipment_id=? ORDER BY effective_from LIMIT 1');
      $first->execute([$equipment['id']]);
      $oldest += $first->fetch() ?: [];
    }
    foreach ($missing as $key => $label) {
      if (!isset($oldest[$key . '_name'])) {
        throw new HttpError(422, $label . 'を推定できません。根拠を選び直してください。', 'estimated');
      }
      $snapshot[$key . '_name_at_event'] = $oldest[$key . '_name'];
      $snapshot[$key . '_id_at_event'] = $oldest[$key . '_id'];
    }
  }
  $snapshot['snapshot_source'] = $source;
  return $snapshot;
}

function repairEquipment(PDO $db, array $facility, bool $enabled, int $id, string $date, ?array $before, bool $fromProject = false): array
{
  $query = $db->prepare('SELECT * FROM equipments WHERE facility_id=? AND id=?');
  $query->execute([$facility['id'], $id]);
  if (!$enabled || !($equipment = $query->fetch())) throw new HttpError(404, '対象が見つかりません。');
  if ($equipment['status'] === 'retired' && !$fromProject && ($before['equipment_id'] ?? null) !== $id) {
    throw new HttpError(422, '撤去した設備は指定できません。', 'equipment_id');
  }
  if ($date < ($equipment['installed_on'] ?? '') || $date < (lastTransferDate($db, $equipment, $facility['department_id']) ?? '')
      || ($equipment['retired_on'] && $date > $equipment['retired_on'])) {
    if ($fromProject) throw new HttpError(422, '設備の設置・移設・撤去日と完了日を確認してください。', 'completed_on');
    throw new HttpError(422, '設備の設置・移設・撤去日と修繕日を確認してください。', 'repaired_on');
  }
  return $equipment;
}

function repairValues(PDO $db, array $facility, bool $enabled, array $input, ?array $before, int $user): array
{
  $date = equipmentDate($input, 'repaired_on', '修繕日') ?? throw new HttpError(422, '修繕日を入力してください。', 'repaired_on');
  if (!$before && $facility['status'] === 'retired') {
    throw new HttpError(422, '廃止した対象には登録できません。', 'facility_id');
  }
  $equipment = null;
  if (($input['equipment_id'] ?? '') !== '') {
    $equipment = repairEquipment($db, $facility, $enabled, positiveId($input['equipment_id']), $date, $before);
  }
  $vendor = $name = null;
  if (($input['vendor_id'] ?? '') !== '') {
    $vendor = positiveId($input['vendor_id']);
    $name = $vendor === ($before['vendor_id'] ?? null) ? $before['vendor_name']
      : (array_column(repairVendors($db, $facility['department_id']), 'name', 'id')[$vendor]
        ?? throw new HttpError(404, '対象が見つかりません。'));
  }
  return [
    'facility_id' => $facility['id'], 'equipment_id' => $equipment['id'] ?? null, 'repaired_on' => $date,
    'vendor_id' => $vendor, 'vendor_name' => $name, 'amount_yen' => yenField($input, '費用'),
    'target_name' => textField($input, 'target_name', '対象名称'),
    'reason' => repairText($input, 'reason', '理由', 500), 'content' => repairText($input, 'content', '修繕内容', 1000),
    'record_status' => 'active',
  ] + repairSnapshot($db, $facility, $equipment, $date, $before, $input, $user);
}

function repairRecord(PDO $db, int $facility, int $id, bool $equipment): array
{
  $query = $db->prepare('SELECT r.* FROM repairs r WHERE r.facility_id=? AND r.id=?' . repairEquipmentScope($equipment));
  $query->execute([$facility, $id]);
  return $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
}

function processRepair(PDO $db, string $domain, array $input, bool $save): array
{
  $user = currentUser($db)['id'];
  if (($input['facility_id'] ?? '') === '') throw new HttpError(422, '対象を選択してください。', 'facility_id');
  $id = positiveId($input['facility_id']);
  $query = $db->prepare('SELECT * FROM facilities WHERE id=? AND domain=?');
  $query->execute([$id, $domain]);
  $facility = $query->fetch();
  $access = domainAccess($db, $user, $domain, 'repair');
  if (!$facility || !isset($access[$facility['department_id']])) throw new HttpError(404, '対象が見つかりません。');
  $unit = $facility['department_id'];
  if (isset($input['recent_department']) && $input['recent_department'] !== (string) $unit) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  if ($access[$unit]['role'] !== 'staff') throw new HttpError(403, '修繕を登録する権限がありません。');
  $equipment = featureEnabled($db, $unit, $domain, 'equipment');
  $operation = $input['operation'] ?? '';
  if (!in_array($operation, ['create','correct','cancel'], true) || isset($input['work_order_id'])) {
    throw new HttpError(400, '操作を確認してください。');
  }
  $grants = repairGrants($db, $user, $unit);
  $before = $revision = $reason = null;
  if ($operation !== 'create') {
    $before = repairRecord($db, $id, positiveId($input['repair_id'] ?? ''), $equipment);
    if ($before['work_order_id'] !== null) throw new HttpError(403, '工事の修繕は工事案件から訂正してください。');
    $revision = $grants[$id][repairYear($before['repaired_on'])][$operation]
      ?? throw new HttpError(403, 'この年度の操作権限がありません。');
    $reason = repairText($input, 'change_reason', '訂正・取消の理由', 500);
  }

  if ($operation !== 'cancel' && ($input['source'] ?? '') === 'confirmed') {
    $date = equipmentDate($input, 'repaired_on', '修繕日') ?? throw new HttpError(422, '修繕日を入力してください。', 'repaired_on');
    $revision .= $grants[$id][repairYear($date)]['confirm'] ?? throw new HttpError(403, '原資料確認の資格がありません。');
  }

  // 先行保存の照合は版判定より先に行う。再送時にも現在の対象・設備・資格を検査する。
  $key = saveKey($input);
  unset($input['csrf'], $input['action']);
  ksort($input);
  $hash = hash('sha256', serialize([$domain, $unit, $input]));
  $scope = [$user, $operation, $domain, $unit, $key];
  $lookup = $db->prepare('SELECT * FROM repair_receipts
    WHERE user_id=? AND operation=? AND domain=? AND department_id=? AND request_key=?');
  $lookup->execute($scope);
  if ($prior = $lookup->fetch()) {
    if (!$save || $prior['request_hash'] !== $hash || $prior['expires_at'] <= time()) {
      throw new HttpError(409, '受付済みの操作です。履歴を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    $accepted = repairRecord($db, $id, $prior['repair_id'], $equipment);
    if ($accepted['work_order_id'] !== null) throw new HttpError(409, '受付後に工事へ関連付けられました。履歴を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    return repairDisplay($accepted, $grants);
  }
  if ($before && ($before['record_status'] !== 'active' || (string) $before['version'] !== ($input['version'] ?? ''))) {
    throw new HttpError(409, '先に変更されています。入力と最新の記録を比較してください。',
      reason: $before['record_status'] === 'void' ? 'DELETED_CONFLICT' : 'VERSION_CONFLICT', latest: repairDisplay($before, $grants));
  }
  $values = $operation === 'cancel' ? ['record_status' => 'void', 'void_reason' => $reason]
    : repairValues($db, $facility, $equipment, $input, $before, $user);
  if ($operation === 'correct') {
    $revision .= $grants[$id][repairYear($values['repaired_on'])]['correct']
      ?? throw new HttpError(403, '訂正後の年度の操作権限がありません。');
  }
  $values['version'] = ($before['version'] ?? 0) + 1;
  $proof = hash('sha256', serialize([$user, $hash, $facility['version'], $before, $values, $revision]));
  if (!$save) {
    $_SESSION['repair_previews'][$key] = $proof;
    $_SESSION['repair_previews'] = array_slice($_SESSION['repair_previews'], -10, null, true);
    $preview = repairDisplay($values + ($before ?? []), $grants);
    if (($input['source'] ?? '') === 'confirmed') $preview['confirmation_reference'] = $values['confirmation_reference'] ?? null;
    return $preview;
  }
  if (($_SESSION['repair_previews'][$key] ?? null) !== $proof) {
    throw new HttpError(409, '入力内容または対象が変わりました。もう一度確認してください。', reason: 'VERSION_CONFLICT');
  }

  if ($operation === 'cancel') $values['voided_at'] = nowJst();
  $record = persistRepair($db, $before, $values, $user);
  $after = repairRecord($db, $id, $record, $equipment);
  $db->exec('DELETE FROM repair_receipts WHERE rowid IN
    (SELECT rowid FROM repair_receipts WHERE expires_at<=unixepoch() LIMIT 50)');
  $db->prepare('INSERT INTO repair_receipts VALUES (?,?,?,?,?,?,?,?)')
    ->execute([...$scope, $hash, $record, time() + 86400]);
  audit($db, $user, 'repair.' . $operation, $record,
    ['before' => $before, 'after' => $after, 'change_reason' => $reason, 'department_id' => $unit, 'domain' => $domain]);
  return repairDisplay($after, $grants);
}

// 通常の修繕・工事連携とも列名にはサーバーで組み立てた固定の項目だけを使う。
function persistRepair(PDO $db, ?array $before, array $values, int $user): int
{
  if (!$before) {
    $values += ['created_by' => $user, 'created_at' => nowJst()];
    $fields = implode(',', array_keys($values));
    $markers = implode(',', array_fill(0, count($values), '?'));
    $db->prepare("INSERT INTO repairs ($fields) VALUES ($markers)")->execute(array_values($values));
    return (int) $db->lastInsertId();
  }
  $fields = implode('=?,', array_keys($values)) . '=?';
  $update = $db->prepare("UPDATE repairs SET $fields WHERE id=? AND version=? AND record_status='active'");
  $update->execute([...array_values($values), $before['id'], $before['version']]);
  if (!$update->rowCount()) throw new HttpError(409, '履歴を確認してください。', reason: 'VERSION_CONFLICT');
  return $before['id'];
}

function repairRequest(PDO $db, string $domain, array $input): array
{
  if (($input['action'] ?? '') === 'preview') {
    return readSnapshot($db, fn() => processRepair($db, $domain, $input, false));
  }
  if (($input['action'] ?? '') !== 'save') throw new HttpError(400, '操作を確認してください。');
  $result = transaction($db, function () use ($db, $domain, $input) {
    $db->exec('SAVEPOINT repair_change');
    try {
      return processRepair($db, $domain, $input, true);
    } catch (HttpError $error) {
      if (!in_array($error->status, [403,404,409], true)) throw $error;
      $db->exec('ROLLBACK TO repair_change');
      audit($db, currentUser($db)['id'], $error->status === 409 ? 'repair.conflict' : 'repair.denied', null, ['reason' => $error->reason]);
      return $error;
    }
  });
  if ($result instanceof HttpError) throw $result;
  unset($_SESSION['repair_previews'][$input['key']]);
  return $result;
}
