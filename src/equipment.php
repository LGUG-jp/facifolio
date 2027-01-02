<?php
declare(strict_types=1);

function canTransferEquipment(PDO $db, int $userId, int $department): bool
{
  $query = $db->prepare("SELECT 1 FROM equipment_transfer_grants
    WHERE user_id = ? AND department_id = ? AND domain = 'park' AND allowed = 1");
  $query->execute([$userId, $department]);
  return (bool) $query->fetchColumn();
}

function equipmentContext(PDO $db, int $userId, array $input): array
{
  $department = positiveId($input['department_id'] ?? '');
  $park = editablePark($db, domainAccess($db, $userId, 'park', 'equipment'), $department, positiveId($input['id'] ?? ''));
  $mode = $input['mode'] ?? '';
  if (!in_array($mode, ['new', 'incoming', 'move'], true)) {
    throw new HttpError(422, '登録方法を選び直してください。', 'mode');
  }
  if ($mode !== 'move') {
    if (isset($input['equipment_id'])) {
      throw new HttpError(422, 'この登録方法では移設元を指定できません。', 'equipment_id');
    }
    return [$park, null];
  }
  if (!canTransferEquipment($db, $userId, $department)) {
    throw new HttpError(403, 'この部署の設備を移設する権限がありません。');
  }
  // 再送時にも元の所属を確認できるよう、ここでは撤去済みを除外しない。
  $query = $db->prepare("SELECT e.*, t.name AS type_name, t.transfer_rule, t.version AS type_version,
      t.active AND NOT EXISTS (SELECT 1 FROM master_hidden h WHERE h.master_id = t.id AND h.department_id = ?) AS type_active
    FROM equipments e JOIN master_items t ON t.id = e.type_master_id
    WHERE e.facility_id = ? AND e.id = ? AND t.domain = 'park' AND t.category = 'equipment_type'");
  $query->execute([$department, $park['id'], positiveId($input['equipment_id'] ?? '')]);
  $source = $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
  return [$park, $source];
}

function requireMovableEquipment(array $source): void
{
  if ($source['status'] !== 'active') {
    throw new HttpError(409, 'この設備は既に撤去されています。公園詳細を確認してください。', reason: 'DELETED_CONFLICT');
  }
  if (!$source['type_active']) {
    throw new HttpError(409, 'この設備種別は無効になりました。', reason: 'VERSION_CONFLICT');
  }
  if ($source['transfer_rule'] === null) {
    throw new HttpError(409, 'この設備種別では移設元の記録方法が設定されていません。');
  }
}

function requireEquipmentDestination(array $park): void
{
  if ($park['status'] === 'retired') {
    throw new HttpError(409, '廃止済みの公園には設備を登録できません。', reason: 'DELETED_CONFLICT');
  }
}

function equipmentForm(PDO $db, array $user, array $input, bool $redisplay = false): array
{
  [$park, $source] = equipmentContext($db, $user['id'], $input);
  if (!$redisplay) requireEquipmentDestination($park);
  $destinations = [];
  if ($source !== null) {
    if (!$redisplay) {
      requireMovableEquipment($source);
    }
    $query = $db->prepare("SELECT id, name FROM facilities
      WHERE domain = 'park' AND department_id = ? AND id <> ? AND status <> 'retired' ORDER BY search_name, id");
    $query->execute([$park['department_id'], $park['id']]);
    $destinations = $query->fetchAll();
  }
  $types = masterCandidates($db, 'equipment_type', $park['department_id']);
  if ($input['mode'] === 'incoming') {
    $types = array_filter($types, fn($type) => in_array($type['transfer_rule'], ['optional', 'none'], true));
  }
  $fieldForm = fieldForm($db, 'equipment', $source ? [$source['type_master_id'] => $source['type_name']] : array_column($types, 'name', 'id'));
  $csvAllowed = equipmentCsvGrant($db, $user['id'], $park['department_id']) !== null;
  return compact('park', 'types', 'source', 'destinations', 'fieldForm', 'csvAllowed');
}

function equipmentNumber(array $input, string $field, string $label): int
{
  $value = $input[$field] ?? '';
  if ((int) $value < 1 || (string) (int) $value !== $value) {
    throw new HttpError(422, "{$label}には正の整数を指定してください。", $field);
  }
  return (int) $value;
}

function equipmentDate(array $input, string $field, string $label): ?string
{
  $value = $input[$field] ?? '';
  if ($value === '') {
    return null;
  }
  if (!preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts)
    || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
    throw new HttpError(422, "{$label}に実在する日付を入力してください。", $field);
  }
  return $value;
}

function equipmentPayloadHash(array $input): string
{
  unset($input['csrf'], $input['key'], $input['layout'], $input['q'], $input['page'], $input['fields_start'], $input['fields_end']);
  $fields = ['id', 'department_id', 'mode', 'management_no', 'note'];
  if ($input['mode'] !== 'new') {
    $fields[] = 'transferred_on';
  }
  $fields = array_merge($fields, $input['mode'] === 'move'
    ? ['equipment_id', 'expected_version', 'type_version', 'destination_id', 'reason', 'confirm', 'record_source']
    : ['type_master_id', 'name', 'quantity', 'installed_on']);
  foreach ($input as $key => $value) {
    if (!in_array($key, $fields, true) && !preg_match('/\A(field|state|revision|datatype)_[1-9][0-9]*\z/', (string) $key)) {
      throw new HttpError(422, '登録方法と入力項目が一致しません。画面を開き直してください。', (string) $key);
    }
  }
  ksort($input);
  return hash('sha256', serialize($input));
}

function lastTransferDate(PDO $db, array $source, int $department): ?string
{
  if ($source['transferred_on'] !== null || $source['transferred_from_equipment_id'] === null) {
    return $source['transferred_on'];
  }
  // 移設日自体は推定しない。たどれる旧所属での履歴も、次の所属で記録できる日付の下限になる。
  $dates = $db->prepare("WITH RECURSIVE history(previous, moved, id) AS (
    SELECT ?, NULL, NULL
    UNION ALL
    SELECT e.transferred_from_equipment_id, e.transferred_on, e.id FROM equipments e
      JOIN history h ON e.id = h.previous JOIN facilities f ON f.id = e.facility_id
      WHERE h.moved IS NULL AND f.domain = 'park' AND f.department_id = ?
  ) SELECT max(day) FROM (
    SELECT moved AS day FROM history
    UNION ALL
    SELECT i.inspected_on FROM history h JOIN inspections i ON i.equipment_id=h.id WHERE i.record_status='active'
    UNION ALL
    SELECT r.repaired_on FROM history h JOIN repairs r ON r.equipment_id=h.id WHERE r.record_status='active'
    UNION ALL
    SELECT w.work_on FROM history h JOIN work_logs w ON w.equipment_id=h.id WHERE w.record_status='active'
  )");
  $dates->execute([$source['transferred_from_equipment_id'], $department]);
  return $dates->fetchColumn() ?: null;
}

function newEquipmentData(array $input, array $types, bool $incoming): array
{
  $type = equipmentNumber($input, 'type_master_id', '設備種別');
  $master = $types[$type] ?? throw new HttpError(422, '利用できる設備種別を選択してください。', 'type_master_id');
  if ($incoming && !in_array($master['transfer_rule'], ['optional', 'none'], true)) {
    throw new HttpError(422, 'この種別は移設元を記録せずに移設登録できません。', 'type_master_id');
  }
  $name = textField($input, 'name', '設備名');
  $quantity = equipmentNumber($input, 'quantity', '数量');
  $installed = equipmentDate($input, 'installed_on', '当初設置日');
  return compact('type', 'name', 'quantity', 'installed');
}

function equipmentDetails(PDO $db, int $destination, array $input): array
{
  $note = textField($input, 'note', '備考', required: false);
  $number = textField($input, 'management_no', '管理番号', required: false);
  if ($number !== '') {
    $query = $db->prepare('SELECT 1 FROM equipments WHERE facility_id = ? AND management_no = ?');
    $query->execute([$destination, $number]);
    if ($query->fetchColumn()) {
      throw new HttpError(422, 'この公園で既に使われている管理番号です。', 'management_no', 'BUSINESS_DUPLICATE');
    }
  }
  return compact('note', 'number');
}

function insertEquipment(PDO $db, int $userId, int $department, int $destination, array $data,
  string $kind, ?int $from = null, ?string $transferred = null, ?int $playground = null): void
{
  $number = $data['number'] === '' ? null : $data['number'];
  $db->prepare("INSERT INTO equipments(facility_id, management_no, name, type_master_id, installed_on,
    quantity, status, registration_kind, transferred_from_equipment_id, transferred_on, note, created_by, created_at, playground_type_id)
    VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, ?, ?)")->execute([
      $destination, $number, $data['name'], $data['type'], $data['installed'], $data['quantity'],
      $kind, $from, $transferred, $data['note'], $userId, nowJst(), $playground,
    ]);
  $id = (int) $db->lastInsertId();
  writeLedgerValues($db, 'equipment', $id, $data['changes']);
  audit($db, $userId, 'equipment.create', $id, [
    'field_ids' => array_keys($data['changes']),
    'department_id' => $department, 'facility_id' => $destination, 'type_master_id' => $data['type'],
    'registration_kind' => $kind, 'transferred_from_equipment_id' => $from,
    'transferred_on' => $transferred, 'installed_on' => $data['installed'], 'management_no' => $number,
    'name' => $data['name'], 'quantity' => $data['quantity'], 'version' => 1,
  ]);
}

function saveEquipment(PDO $db, array $input): int
{
  $result = transaction($db, function () use ($db, $input) {
    $userId = currentUser($db)['id'];
    [$park, $source] = equipmentContext($db, $userId, $input);
    $department = $park['department_id'];
    $destination = $park['id'];
    $target = $park;
    if ($source !== null) {
      $destination = equipmentNumber($input, 'destination_id', '移設先');
      if ($destination === $park['id']) {
        throw new HttpError(422, '移設元とは別の公園を選択してください。', 'destination_id');
      }
      $target = findPark($db, $department, $destination);
    }
    $scope = [$userId, 'equipment', $department, saveKey($input)];
    $hash = equipmentPayloadHash($input);
    $prior = priorSave($db, $scope, $hash);
    if ($prior !== null) {
      return $prior;
    }

    requireEquipmentDestination($target);
    $mode = $input['mode'];
    $from = null;
    if ($source === null) {
      $data = newEquipmentData($input, masterCandidates($db, 'equipment_type', $department), $mode === 'incoming');
    } else {
      $version = equipmentNumber($input, 'expected_version', '設備の版');
      $typeVersion = equipmentNumber($input, 'type_version', '設備種別の版');
      try {
        requireMovableEquipment($source);
        if ($source['version'] !== $version || $source['type_version'] !== $typeVersion) {
          throw new HttpError(409, '設備または設備種別が変更されました。公園詳細から開き直してください。', reason: 'VERSION_CONFLICT');
        }
      } catch (HttpError $conflict) {
        audit($db, $userId, 'equipment.conflict', $source['id'], [
          'department_id' => $department, 'reason' => $conflict->reason,
          'expected_version' => $version, 'version' => $source['version'],
          'expected_type_version' => $typeVersion, 'type_version' => $source['type_version'],
        ]);
        return $conflict;
      }
      $record = $input['record_source'] ?? '';
      if (!in_array($record, ['0', '1'], true)
        || ($source['transfer_rule'] === 'required' && $record !== '1')
        || ($source['transfer_rule'] === 'none' && $record !== '0')) {
        throw new HttpError(422, '設備種別の設定に従って移設元の記録方法を選択してください。', 'record_source');
      }
      $from = $record === '1' ? $source['id'] : null;
      $reason = textField($input, 'reason', '移設理由');
      if (($input['confirm'] ?? '') !== '1') {
        throw new HttpError(422, '移設元の設備を撤去することを確認してください。', 'confirm');
      }
      $data = ['type' => $source['type_master_id'], 'name' => $source['name'],
        'quantity' => $source['quantity'], 'installed' => $source['installed_on']];
    }
    $installed = $data['installed'];
    $changes = ledgerChanges($db, $userId, ledgerDefinitions($db, 'equipment'), $data['type'], $input);
    if ($changes instanceof HttpError) return $changes;
    $transferred = equipmentDate($input, 'transferred_on', '移設日');
    $previous = $transferred !== null && $source !== null ? lastTransferDate($db, $source, $department) : null;
    if ($transferred !== null && (($installed !== null && $transferred < $installed)
      || ($previous !== null && $transferred < $previous))) {
      throw new HttpError(422, '移設日は当初設置日、前回の移設日、移設元の点検日・修繕日・作業日以降にしてください。', 'transferred_on');
    }
    if ($source && $transferred !== null) {
      $after = $db->prepare("SELECT 1 FROM inspections WHERE facility_id = ? AND equipment_id = ?
        AND record_status = 'active' AND inspected_on > ?
        UNION ALL SELECT 1 FROM repairs WHERE facility_id = ? AND equipment_id = ?
        AND record_status = 'active' AND repaired_on > ?
        UNION ALL SELECT 1 FROM work_logs WHERE facility_id = ? AND equipment_id = ?
        AND record_status = 'active' AND work_on > ? LIMIT 1");
      $dates = [$park['id'], $source['id'], $transferred];
      $after->execute([...$dates, ...$dates, ...$dates]);
      if ($after->fetchColumn()) {
        throw new HttpError(422, 'この移設日では登録できません。日付を確認してください。', 'transferred_on');
      }
    }
    $data += equipmentDetails($db, $destination, $input);
    $data['changes'] = $changes;

    if ($source !== null) {
      $change = $db->prepare("UPDATE equipments SET status = 'retired', retired_on = ?, version = version + 1
        WHERE id = ? AND facility_id = ? AND status = 'active' AND version = ?");
      $change->execute([$transferred, $source['id'], $park['id'], $version]);
      if (!$change->rowCount()) {
        throw new HttpError(409, '設備が変更されました。公園詳細から開き直してください。', reason: 'VERSION_CONFLICT');
      }
      audit($db, $userId, 'equipment.retire', $source['id'], [
        'department_id' => $department, 'facility_id' => $park['id'], 'reason' => $reason,
        'before' => ['status' => 'active', 'version' => $version],
        'after' => ['status' => 'retired', 'version' => $version + 1, 'retired_on' => $transferred],
      ]);
    }
    insertEquipment($db, $userId, $department, $destination, $data, $mode === 'new' ? 'new' : 'transfer',
      $from, $transferred, $source['playground_type_id'] ?? null);
    recordSave($db, $scope, $hash, $destination);
    return $destination;
  });
  if ($result instanceof HttpError) {
    throw $result;
  }
  return $result;
}
