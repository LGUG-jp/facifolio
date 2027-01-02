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
      f.management_no, f.reading, f.alias, f.address, f.area_sqm, f.installed_on, f.status, f.note, f.daily,
      f.type_master_id, f.area_master_id, f.management_category_id,
      c.type_name AS type_master_id_name, c.area_name AS area_master_id_name, c.management_name AS management_category_id_name
    FROM facilities f JOIN departments d ON d.id = f.department_id LEFT JOIN park_classification c ON c.id = f.id
    WHERE f.domain = ? AND f.department_id = ? AND f.id = ?");
  $query->execute([$domain, $department, $id]);
  return $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
}

const LEDGER_DEFAULTS = [
  'management_no' => '', 'reading' => '', 'alias' => '', 'address' => '', 'area_sqm' => '',
  'installed_on' => '', 'status' => 'active', 'note' => '', 'daily' => '0',
];

// 再送照合では送信された項目だけを見る。旧画面からの再送は従来のハッシュと一致させる。
function ledgerInputFields(array $input, string $domain): array
{
  $fields = array_intersect_key($input, LEDGER_DEFAULTS);
  if ($domain === 'facility') $fields += array_intersect_key($input, PARK_CLASSIFICATIONS);
  return $fields;
}

function ledgerAttributes(PDO $db, string $domain, array $input, array $park = []): array
{
  $input += $park + LEDGER_DEFAULTS;
  $management = textField($input, 'management_no', '管理番号', required: false);
  if ($management !== '' && $management !== ($park['management_no'] ?? '')) {
    $query = $db->prepare("SELECT 1 FROM facilities WHERE domain = ? AND management_no <> '' AND management_no = ?");
    $query->execute([$domain, $management]);
    if ($query->fetchColumn()) {
      throw new HttpError(422, 'この管理番号は使用できません。別の番号を入力してください。', 'management_no', 'BUSINESS_DUPLICATE');
    }
  }
  $area = textField($input, 'area_sqm', '面積', 30, false);
  if ($area !== '' && !preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $area)) {
    throw new HttpError(422, '面積は0以上の半角数字で入力してください。小数点も使えます。', 'area_sqm');
  }
  if (!isset(LEDGER_STATUSES[$input['status']])) {
    throw new HttpError(422, '状態を選択してください。', 'status');
  }
  if (!in_array($input['daily'], ['0', '1', 0, 1], true)) {
    throw new HttpError(422, '日常管理対象の指定を確認してください。', 'daily');
  }
  return [
    'management_no' => $management,
    'reading' => textField($input, 'reading', 'よみ', required: false),
    'alias' => textField($input, 'alias', '別名', required: false),
    'address' => textField($input, 'address', '所在地', 200, false),
    'area_sqm' => $area,
    'installed_on' => equipmentDate($input, 'installed_on', '設置日') ?? '',
    'status' => $input['status'],
    'note' => textField($input, 'note', '備考', 500, false),
    'daily' => (int) $input['daily'],
  ];
}

// 設置日と基準日は YYYY-MM-DD。2月29日の翌年は3月1日に満1年となる。
function equipmentYears(?string $installed, ?string $until): ?int
{
  if ($installed === null || $until === null || $installed > $until) return null;
  return (int) substr($until, 0, 4) - (int) substr($installed, 0, 4)
    - (int) (substr($until, 5) < substr($installed, 5));
}

// 親公園は findPark で照合済み。移設の両端も同じ閲覧範囲に絞り、範囲外の参照は返さない。
function parkEquipment(PDO $db, int $department, int $id, bool $inspection): array
{
  // 所管の点検率と同じく、期間指定なしで対象ごとの最終結果を採る。
  $latest = $inspection ? 'latest.result_code AS latest_result, latest.inspected_on AS latest_inspected_on,' : '';
  $join = $inspection ? LATEST_EQUIPMENT_JOIN : '';
  $query = $db->prepare("SELECT $latest e.id, e.type_master_id, e.name, e.management_no, e.quantity, e.installed_on, e.note,
      e.registration_kind, e.transferred_on, e.status, e.retired_on,
      m.name AS type_name, m.active, m.transfer_rule,
      NOT EXISTS (SELECT 1 FROM master_hidden h WHERE h.master_id = m.id AND h.department_id = ?) AS visible,
      origin.id AS origin_id, origin.name AS origin_name, old.id AS origin_equipment,
      target.id AS target_id, target.name AS target_name, next.id AS target_equipment
    FROM equipments e JOIN master_items m ON m.id = e.type_master_id
    $join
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
    $fields = ledgerInputFields($input, $domain);
    $fields += array_intersect_key($input, fieldInputLabels($input));
    ksort($fields);
    $hash = hash('sha256', $fields ? "\0" . serialize([$name, $fields]) : $name);
    $scope = [$userId, 'create', $department, $key];
    $prior = priorSave($db, $scope, $hash, $domain);
    if ($prior !== null) {
      return findPark($db, $department, $prior, $domain)['id'];
    }
    $attributes = ledgerAttributes($db, $domain, $input);
    $classes = parkClassifications($db, $department, $input, domain: $domain);
    $changes = ledgerChanges($db, $userId, ledgerDefinitions($db, 'facility', $domain), $classes['type_master_id'], $input);
    if ($changes instanceof HttpError) return $changes;
    $id = insertLedger($db, $userId, $department, $domain, $name, $attributes, $classes, $changes);
    recordSave($db, $scope, $hash, $id, $domain);
    return $id;
  });
  if ($result instanceof HttpError) throw $result;
  return $result;
}

// 個別登録と新規取込の共通処理。認可・検証と受付記録は呼出元の同じトランザクションで行う。
function insertLedger(PDO $db, int $userId, int $department, string $domain, string $name,
  array $attributes, array $classes, array $changes): int
{
  $db->prepare("INSERT INTO facilities(domain, department_id, name, search_name, created_by, created_at,
      management_no, reading, alias, address, area_sqm, installed_on, status, note, daily, search_reading, search_alias, search_management_no,
      type_master_id, area_master_id, management_category_id)
    VALUES (:domain, :department, :name, :search_name, :userId, :created_at,
      :management_no, :reading, :alias, :address, :area_sqm, :installed_on, :status, :note, :daily, :search_reading, :search_alias, :search_management_no,
      :type_master_id, :area_master_id, :management_category_id)")
    ->execute($attributes + $classes + compact('domain', 'department', 'name', 'userId') + [
      'search_name' => searchName($name), 'created_at' => nowJst(),
      'search_management_no' => searchName($attributes['management_no']),
      'search_reading' => searchName($attributes['reading']), 'search_alias' => searchName($attributes['alias']),
    ]);
  $id = (int) $db->lastInsertId();
  if ($changes) writeLedgerValues($db, 'facility', $id, $changes);
  audit($db, $userId, $domain . '.create', $id, $classes + $attributes + [
    'field_ids' => array_keys($changes),
    'department_id' => $department, 'name' => $name, 'version' => 1,
  ]);
  return $id;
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
    $fields = ledgerInputFields($input, $domain);
    ksort($fields);
    $hash = hash('sha256', $fields ? serialize([$id, $version, $name, $fields])
      : json_encode([$id, $version, $name], JSON_THROW_ON_ERROR));
    if (priorSave($db, $scope, $hash, $domain) !== null) {
      return null;
    }
    // BEGIN IMMEDIATE の中で取得した版を、分類や番号の再検査より先に確認する。
    if ($park['status'] === 'retired') {
      audit($db, $userId, $domain . '.conflict', $id, [
        'department_id' => $department, 'expected_version' => $version, 'version' => $park['version'],
        'reason' => 'DELETED_CONFLICT',
      ]);
      return new HttpError(409, 'この' . DOMAIN_NAMES[$domain] . 'は廃止済みです。入力内容を控えてください。',
        reason: 'DELETED_CONFLICT');
    }
    if ($park['version'] !== $version) {
      audit($db, $userId, $domain . '.conflict', $id, [
        'department_id' => $department, 'expected_version' => $version, 'version' => $park['version'],
      ]);
      return new HttpError(409, '別の職員が先に保存しました。あなたの変更は未保存です。',
        reason: 'VERSION_CONFLICT', latest: $park);
    }
    $attributes = ledgerAttributes($db, $domain, $input, $park);
    if ($domain === 'park' && $attributes['status'] === 'retired') {
      $remaining = $db->prepare("SELECT 1 FROM equipments WHERE facility_id = ? AND status <> 'retired' LIMIT 1");
      $remaining->execute([$id]);
      if ($remaining->fetchColumn()) {
        throw new HttpError(422, '公園を廃止するには、先に設備の撤去または移設を完了してください。', 'status');
      }
    }
    $classes = $domain === 'facility' ? parkClassifications($db, $department, $input, $park, $domain)
      : array_intersect_key($park, PARK_CLASSIFICATIONS);
    // 基本情報の編集では追加項目を保存しない。種別を戻す場合は保管済みの値を使える。
    if ($classes['type_master_id'] !== null && $classes['type_master_id'] !== $park['type_master_id']) {
      $missing = $db->prepare("SELECT d.label FROM custom_field_definitions d
        WHERE d.domain = ? AND d.target_entity = 'facility' AND d.target_type_id = ?
          AND d.is_active = 1 AND d.is_required = 1
          AND NOT EXISTS (SELECT 1 FROM custom_field_values v WHERE v.facility_id = ? AND v.field_id = d.id)
        ORDER BY d.sort_order, d.id LIMIT 1");
      $missing->execute([$domain, $classes['type_master_id'], $id]);
      $label = $missing->fetchColumn();
      if ($label !== false) {
        throw new HttpError(422, "変更先の必須項目「{$label}」が未入力のため、この施設種別に変更できません。", 'type_master_id');
      }
    }
    $change = $db->prepare("UPDATE facilities SET name = :name, search_name = :search_name, version = version + 1,
        management_no = :management_no, reading = :reading, alias = :alias, address = :address, area_sqm = :area_sqm,
        installed_on = :installed_on, status = :status, note = :note, daily = :daily,
        search_reading = :search_reading, search_alias = :search_alias, search_management_no = :search_management_no,
        type_master_id = :type_master_id, area_master_id = :area_master_id, management_category_id = :management_category_id
      WHERE id = :id AND domain = :domain AND department_id = :department AND version = :version");
    $change->execute($attributes + $classes + compact('name', 'id', 'domain', 'department', 'version') + [
      'search_name' => searchName($name),
      'search_management_no' => searchName($attributes['management_no']),
      'search_reading' => searchName($attributes['reading']), 'search_alias' => searchName($attributes['alias']),
    ]);
    if (!$change->rowCount()) {
      throw new RuntimeException('台帳を更新できませんでした。');
    }
    recordSave($db, $scope, $hash, $id, $domain);
    $changed = array_diff_assoc($attributes + $classes, $park);
    audit($db, $userId, $domain . '.update', $id, [
      'department_id' => $department,
      'before' => ['name' => $park['name'], 'version' => $version] + array_intersect_key($park, $changed),
      'after' => ['name' => $name, 'version' => $version + 1] + $changed,
    ]);
    return null;
  });
  // 拒否・競合の監査を確定してから HTTP エラーを返す。
  if ($error !== null) {
    throw $error;
  }
}
