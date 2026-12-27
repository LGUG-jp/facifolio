<?php
declare(strict_types=1);

// 自部署所管に限る。所属・操作・領域を同じ割当で判定し、管理資格は参照しない。
function parkAccess(PDO $db, int $userId): array
{
  $query = $db->prepare("SELECT d.id, d.name, r.role FROM user_department_roles r
    JOIN memberships m ON m.user_id = r.user_id AND m.department_id = r.department_id
    JOIN departments d ON d.id = m.department_id
    JOIN app_settings s ON s.id = 1
    WHERE r.user_id = ? AND r.domain = 'park' AND m.active = 1
      AND s.parks_enabled = 1 AND d.parks_enabled = 1
      AND d.effective_from <= ? AND (d.effective_to IS NULL OR d.effective_to > ?)
    ORDER BY d.id");
  $today = substr(nowJst(), 0, 10);
  $query->execute([$userId, $today, $today]);
  $departments = [];
  foreach ($query as $row) {
    $departments[$row['id']] = $row;
  }
  return $departments;
}

function searchName(string $name): string
{
  return mb_strtolower(mb_convert_kana($name, 'asKVC', 'UTF-8'), 'UTF-8');
}

function findPark(PDO $db, int $department, int $id): array
{
  $query = $db->prepare("SELECT f.id, f.name, d.name AS department, f.version, f.created_at
    FROM facilities f JOIN departments d ON d.id = f.department_id
    WHERE f.domain = 'park' AND f.department_id = ? AND f.id = ?");
  $query->execute([$department, $id]);
  return $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
}

function listParks(PDO $db, int $department, string $q): array
{
  $query = $db->prepare("SELECT f.id, f.name, d.name AS department, f.version, f.created_at
    FROM facilities f JOIN departments d ON d.id = f.department_id
    WHERE f.domain = 'park' AND f.department_id = ? AND instr(f.search_name, ?) > 0
    ORDER BY f.search_name, f.id");
  $query->execute([$department, searchName($q)]);
  return $query->fetchAll();
}

function registerPark(PDO $db, array $input): int
{
  return transaction($db, function () use ($db, $input) {
    $userId = currentUser($db, true)['id'];
    $department = positiveId($input['department_id'] ?? '');
    $access = parkAccess($db, $userId);
    if (($access[$department]['role'] ?? '') !== 'staff') {
      throw new HttpError(403, 'この部署に公園を登録する権限がありません。');
    }
    $name = textField($input, 'name', '公園名');
    $key = $input['key'] ?? '';
    if (!preg_match('/\A[0-9a-f]{32}\z/', $key)) {
      throw new HttpError(422, '登録画面を開き直してください。');
    }
    $hash = hash('sha256', $name);
    $lookup = $db->prepare("SELECT facility_id, request_hash, expires_at FROM save_receipts
      WHERE created_by = ? AND operation_type = 'create' AND domain = 'park'
        AND department_id = ? AND idempotency_key = ?");
    $lookup->execute([$userId, $department, $key]);
    $prior = $lookup->fetch();
    $now = nowJst();
    if ($prior) {
      $park = findPark($db, $department, $prior['facility_id']);
      if ($prior['expires_at'] <= $now || $prior['request_hash'] !== $hash) {
        throw new HttpError(409, 'この操作は既に受け付けました。一覧で登録内容を確認してください。');
      }
      return $park['id'];
    }
    $db->prepare("INSERT INTO facilities(domain, department_id, name, search_name, created_by, created_at)
      VALUES ('park', ?, ?, ?, ?, ?)")->execute([$department, $name, searchName($name), $userId, $now]);
    $id = (int) $db->lastInsertId();
    $db->prepare('DELETE FROM save_receipts WHERE rowid IN
      (SELECT rowid FROM save_receipts WHERE expires_at <= ? LIMIT 50)')->execute([$now]);
    $db->prepare("INSERT INTO save_receipts VALUES (?, 'create', 'park', ?, ?, ?, ?, ?)")
      ->execute([$userId, $department, $key, $hash, $id, (new DateTimeImmutable($now))->modify('+1 day')->format(DATE_ATOM)]);
    audit($db, $userId, 'park.create', $id, [
      'department_id' => $department, 'name' => $name, 'version' => 1,
    ]);
    return $id;
  });
}
