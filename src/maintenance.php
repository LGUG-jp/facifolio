<?php
declare(strict_types=1);

function maintenanceState(PDO $db, array $user, string $domain, int $unit): array
{
  $actor = $user['id'];
  $access = domainAccess($db, $actor, $domain, 'maintenance')[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  $staff = $access['role'] === 'staff';
  $grant = null;
  $vendors = $items = $facilities = $equipment = [];
  if ($staff) {
    $query = $db->prepare('SELECT allowed,revision FROM maintenance_change_grants WHERE user_id=? AND department_id=? AND domain=?');
    $query->execute([$actor, $unit, $domain]);
    $grant = $query->fetch();
    $vendors = array_column(repairVendors($db, $unit), 'name', 'id');
    if (featureEnabled($db, $unit, $domain, 'budget')) {
      foreach ($db->query("SELECT fiscal_year,item_code,name FROM budget_items WHERE active=1 AND item_code GLOB 'custom*' ORDER BY fiscal_year,item_code") as $row) {
        $items[$row['fiscal_year']][$row['item_code']] = $row['name'];
      }
    }
  }
  $query = $db->prepare('SELECT f.id,f.name,f.version,f.status,t.id AS type_id,t.name AS type_name
    FROM facilities f LEFT JOIN master_items t ON t.id=f.type_master_id WHERE f.domain=? AND f.department_id=? ORDER BY f.search_name,f.id');
  $query->execute([$domain, $unit]);
  foreach ($query as $row) $facilities[$row['id']] = $row;
  if ($domain === 'park' && featureEnabled($db, $unit, $domain, 'equipment')) {
    $query = $db->prepare('SELECT e.id,e.facility_id,e.name,e.version,e.status FROM equipments e JOIN facilities f ON f.id=e.facility_id
      WHERE f.domain=? AND f.department_id=? ORDER BY e.facility_id,e.name,e.id');
    $query->execute([$domain, $unit]);
    foreach ($query as $row) $equipment[$row['id']] = $row;
  }
  $state = compact('unit', 'domain', 'staff', 'vendors', 'items', 'facilities', 'equipment') + [
    'user' => $actor, 'department' => $access['name'], 'change' => !empty($grant['allowed']),
  ];
  $contracts = contractRecords($db, $state);
  // 業務・支払のいずれを変更しても契約版が進む。候補や許可の変更も保存前に照合する。
  $revision = hash('sha256', serialize([$state, $grant, array_column($contracts, 'version', 'id')]));
  return $state + compact('contracts', 'revision');
}

function maintenancePage(PDO $db, array $user, string $domain, array $input): array
{
  $unit = positiveId($input['department_id'] ?? '');
  $year = $input['year'] ?? (string) repairYear(nowJst());
  if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') throw new HttpError(422, '年度を確認してください。', 'year');
  $on = equipmentDate($input, 'on', '指定日') ?? '';
  $kind = $input['kind'] ?? '';
  if (!in_array($kind, ['', 'mixed', 'unknown'], true)) positiveId($kind);
  $state = maintenanceState($db, $user, $domain, $unit);
  $facility = $input['facility_id'] ?? '';
  $selected = empty($input['selected']) ? null : positiveId($input['selected']);
  if (($facility !== '' && !isset($state['facilities'][positiveId($facility)]))
    || ($selected !== null && !isset($state['contracts'][$selected]))) throw new HttpError(404, '対象が見つかりません。');
  $return = parkLedgerReturn($input, $unit, $domain);
  return $state + compact('on', 'kind', 'selected') + [
    'year' => (int) $year, 'facility_id' => $facility, 'key' => newKey(), 'detail' => $return['detail'],
    'base' => ['page' => 'maintenance', 'domain' => $domain] + $return['back'],
  ];
}

function maintenanceRequest(PDO $db, string $domain, array $input): int
{
  $unit = positiveId($input['department_id'] ?? '');
  $key = saveKey($input);
  $action = $input['action'] ?? '';
  if (!in_array($action, ['create', 'term', 'order', 'change', 'cancel', 'pay', 'correct', 'void'], true)) {
    throw new HttpError(422, '操作を選び直してください。', 'action');
  }
  unset($input['csrf']);
  ksort($input);
  $hash = hash('sha256', serialize([$domain, $input]));
  currentUser($db, true);
  $result = transaction($db, function () use ($db, $domain, $unit, $input, $action, $key, $hash) {
    $user = currentUser($db);
    $actor = $user['id'];
    $state = maintenanceState($db, $user, $domain, $unit);
    if (!$state['staff'] || (!$state['change'] && in_array($action, ['change', 'cancel', 'correct', 'void'], true))) {
      throw new HttpError(403, 'この操作の権限がありません。');
    }
    $query = $db->prepare('SELECT request_hash,contract_id,created_at FROM contract_receipts WHERE user_id=? AND request_key=?');
    $query->execute([$actor, $key]);
    $now = nowJst();
    if ($prior = $query->fetch()) {
      if (!isset($state['contracts'][$prior['contract_id']])) throw new HttpError(404, '対象が見つかりません。');
      if ($prior['request_hash'] !== $hash
        || strtotime($prior['created_at']) + 86400 <= strtotime($now)) {
        throw new HttpError(409, '受付済みの操作です。履歴を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
      }
      return $prior['contract_id'];
    }
    $details = ['domain' => $domain, 'department_id' => $unit, 'operation' => $action];
    if (($input['revision'] ?? '') !== $state['revision']) {
      audit($db, $actor, 'maintenance.conflict', null, $details);
      return new HttpError(409, '担当・契約または設定が変更されました。最新の内容を確認してください。', 'revision', 'VERSION_CONFLICT');
    }
    $id = contractWrite($db, $state, $input);
    $db->prepare('INSERT INTO contract_receipts(user_id,request_key,request_hash,contract_id,created_at) VALUES (?,?,?,?,?)')
      ->execute([$actor, $key, $hash, $id, $now]);
    $before = $state['contracts'][$id]['version'] ?? 0;
    audit($db, $actor, 'maintenance.' . $action, $id, $details + ['before_version' => $before, 'after_version' => $before + 1]);
    return $id;
  });
  if ($result instanceof HttpError) throw $result;
  return $result;
}
