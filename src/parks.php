<?php
declare(strict_types=1);

// 自部署所管に限る。所属・操作・領域を同じ割当で判定し、管理資格は参照しない。
function parkAccess(PDO $db, int $userId): array
{
  return domainAccess($db, $userId, 'park');
}

function searchName(string $name): string
{
  return mb_strtolower(mb_convert_kana($name, 'asKVC', 'UTF-8'), 'UTF-8');
}

function findPark(PDO $db, int $department, int $id, string $domain = 'park'): array
{
  $query = $db->prepare("SELECT f.id, f.name, f.department_id, d.name AS department, f.version, f.created_at,
      f.type_master_id, f.area_master_id, f.management_category_id,
      c.type_name AS type_master_id_name, c.area_name AS area_master_id_name, c.management_name AS management_category_id_name
    FROM facilities f JOIN departments d ON d.id = f.department_id LEFT JOIN park_classification c ON c.id = f.id
    WHERE f.domain = ? AND f.department_id = ? AND f.id = ?");
  $query->execute([$domain, $department, $id]);
  return $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
}

function listParks(PDO $db, int $department, string $q, string $domain = 'park'): array
{
  $query = $db->prepare("SELECT f.id, f.name, d.name AS department, f.version, f.created_at
    FROM facilities f JOIN departments d ON d.id = f.department_id
    WHERE f.domain = ? AND f.department_id = ? AND instr(f.search_name, ?) > 0
    ORDER BY f.search_name, f.id");
  $query->execute([$domain, $department, searchName($q)]);
  return $query->fetchAll();
}

// 設置日と基準日は YYYY-MM-DD。2月29日の翌年は3月1日に満1年となる。
function equipmentYears(?string $installed, ?string $until): ?int
{
  if ($installed === null || $until === null || $installed > $until) return null;
  return (int) substr($until, 0, 4) - (int) substr($installed, 0, 4)
    - (int) (substr($until, 5) < substr($installed, 5));
}

// 親公園は findPark で照合済み。移設の両端も同じ閲覧範囲に絞り、範囲外の参照は返さない。
function parkEquipment(PDO $db, int $department, int $id): array
{
  $query = $db->prepare("SELECT e.id, e.type_master_id, e.name, e.management_no, e.quantity, e.installed_on, e.note,
      e.registration_kind, e.transferred_on, e.status, e.retired_on,
      m.name AS type_name, m.active, m.transfer_rule,
      NOT EXISTS (SELECT 1 FROM master_hidden h WHERE h.master_id = m.id AND h.department_id = ?) AS visible,
      origin.id AS origin_id, origin.name AS origin_name, old.id AS origin_equipment,
      target.id AS target_id, target.name AS target_name, next.id AS target_equipment
    FROM equipments e JOIN master_items m ON m.id = e.type_master_id
    LEFT JOIN equipments old ON old.id = e.transferred_from_equipment_id
    LEFT JOIN facilities origin ON origin.id = old.facility_id AND origin.domain = 'park' AND origin.department_id = ?
    LEFT JOIN equipments next ON next.transferred_from_equipment_id = e.id
    LEFT JOIN facilities target ON target.id = next.facility_id AND target.domain = 'park' AND target.department_id = ?
    WHERE e.facility_id = ? AND m.domain = 'park' AND m.category = 'equipment_type'
    ORDER BY e.status, e.id DESC");
  $query->execute([$department, $department, $department, $id]);
  return $query->fetchAll();
}

function registerPark(PDO $db, array $input, string $domain = 'park'): int
{
  $result = transaction($db, function () use ($db, $domain, $input) {
    $userId = currentUser($db)['id'];
    $department = positiveId($input['department_id'] ?? '');
    $access = domainAccess($db, $userId, $domain);
    if (($access[$department]['role'] ?? '') !== 'staff') {
      throw new HttpError(403, 'この部署に台帳を登録する権限がありません。');
    }
    $name = textField($input, 'name', DOMAIN_NAMES[$domain] . '名');
    $key = saveKey($input);
    // 旧登録画面の再送には移行前のハッシュをそのまま使う。
    $fields = $domain === 'park' ? array_intersect_key($input, fieldInputLabels($input)) : [];
    ksort($fields);
    $hash = hash('sha256', $fields ? "\0" . serialize([$name, $fields]) : $name);
    $scope = [$userId, 'create', $department, $key];
    $prior = priorSave($db, $scope, $hash, $domain);
    if ($prior !== null) {
      return findPark($db, $department, $prior, $domain)['id'];
    }
    $classes = [];
    $changes = [];
    if ($domain === 'park') {
      $classes = parkClassifications($db, $department, $input);
      $changes = ledgerChanges($db, $userId, ledgerDefinitions($db, 'facility'), $classes['type_master_id'], $input);
      if ($changes instanceof HttpError) return $changes;
    }
    $db->prepare("INSERT INTO facilities(domain, department_id, name, search_name, created_by, created_at,
        type_master_id, area_master_id, management_category_id)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([
        $domain, $department, $name, searchName($name), $userId, nowJst(),
        $classes['type_master_id'] ?? null, $classes['area_master_id'] ?? null, $classes['management_category_id'] ?? null,
      ]);
    $id = (int) $db->lastInsertId();
    if ($changes) writeLedgerValues($db, 'facility', $id, $changes);
    recordSave($db, $scope, $hash, $id, $domain);
    audit($db, $userId, $domain . '.create', $id, $classes + [
      'field_ids' => array_keys($changes),
      'department_id' => $department, 'name' => $name, 'version' => 1,
    ]);
    return $id;
  });
  if ($result instanceof HttpError) throw $result;
  return $result;
}

function saveKey(array $input): string
{
  $key = $input['key'] ?? '';
  if (!preg_match('/\A[0-9a-f]{32}\z/', $key)) {
    throw new HttpError(422, '入力画面を開き直してください。');
  }
  return $key;
}

function priorSave(PDO $db, array $scope, string $hash, string $domain = 'park'): ?int
{
  $lookup = $db->prepare("SELECT facility_id, request_hash, expires_at FROM save_receipts
    WHERE created_by = ? AND operation_type = ? AND domain = ?
      AND department_id = ? AND idempotency_key = ?");
  array_splice($scope, 2, 0, [$domain]);
  $lookup->execute($scope);
  $prior = $lookup->fetch();
  if (!$prior) {
    return null;
  }
  if ($prior['expires_at'] <= nowJst() || $prior['request_hash'] !== $hash) {
    throw new HttpError(409, 'この操作は既に受け付けました。一覧で保存内容を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
  }
  return $prior['facility_id'];
}

function recordSave(PDO $db, array $scope, string $hash, int $id, string $domain = 'park'): void
{
  $now = nowJst();
  $db->prepare('DELETE FROM save_receipts WHERE rowid IN
    (SELECT rowid FROM save_receipts WHERE expires_at <= ? LIMIT 50)')->execute([$now]);
  array_splice($scope, 2, 0, [$domain]);
  $db->prepare('INSERT INTO save_receipts VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([...$scope, $hash, $id, (new DateTimeImmutable($now))->modify('+1 day')->format(DATE_ATOM)]);
}

function editablePark(PDO $db, array $access, int $department, int $id, string $domain = 'park'): array
{
  if (!isset($access[$department])) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $park = findPark($db, $department, $id, $domain);
  if ($access[$department]['role'] !== 'staff') {
    throw new HttpError(403, 'この台帳を編集する権限がありません。');
  }
  return $park;
}

function updatePark(PDO $db, array $input, string $domain = 'park'): void
{
  $department = positiveId($input['department_id'] ?? '');
  $id = positiveId($input['id'] ?? '');
  $error = transaction($db, function () use ($db, $domain, $input, $department, $id) {
    $userId = currentUser($db)['id'];
    try {
      $park = editablePark($db, domainAccess($db, $userId, $domain), $department, $id, $domain);
    } catch (HttpError $denied) {
      audit($db, $userId, $domain . '.denied', $id, ['department_id' => $department]);
      return $denied;
    }
    $name = textField($input, 'name', DOMAIN_NAMES[$domain] . '名');
    $expected = $input['expected_version'] ?? '';
    if ((int) $expected < 1 || (string) (int) $expected !== $expected) {
      throw new HttpError(422, '編集を開始した版を確認できません。台帳詳細から開き直してください。');
    }
    $version = (int) $expected;
    $scope = [$userId, 'update', $department, saveKey($input)];
    $hash = hash('sha256', json_encode([$id, $version, $name], JSON_THROW_ON_ERROR));
    if (priorSave($db, $scope, $hash, $domain) !== null) {
      return null;
    }
    $change = $db->prepare("UPDATE facilities SET name = ?, search_name = ?, version = version + 1
      WHERE id = ? AND domain = ? AND department_id = ? AND version = ?");
    $change->execute([$name, searchName($name), $id, $domain, $department, $version]);
    if (!$change->rowCount()) {
      audit($db, $userId, $domain . '.conflict', $id, [
        'department_id' => $department, 'expected_version' => $version, 'version' => $park['version'],
      ]);
      return new HttpError(409, '別の職員が先に保存しました。あなたの変更は未保存です。',
        reason: 'VERSION_CONFLICT', latest: $park);
    }
    recordSave($db, $scope, $hash, $id, $domain);
    audit($db, $userId, $domain . '.update', $id, [
      'department_id' => $department,
      'before' => ['name' => $park['name'], 'version' => $version],
      'after' => ['name' => $name, 'version' => $version + 1],
    ]);
    return null;
  });
  // 拒否・競合の監査を確定してから HTTP エラーを返す。
  if ($error !== null) {
    throw $error;
  }
}
