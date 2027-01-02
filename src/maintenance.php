<?php
declare(strict_types=1);

function maintenanceState(PDO $db, array $user, string $domain, int $unit): array
{
  return contractState($db, $user, $domain, $unit, 'maintenance');
}

function projectState(PDO $db, array $user, string $domain, int $unit): array
{
  return contractState($db, $user, $domain, $unit, 'projects');
}

function contractState(PDO $db, array $user, string $domain, int $unit, string $feature): array
{
  $actor = $user['id'];
  $access = domainAccess($db, $actor, $domain, $feature)[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  $staff = $access['role'] === 'staff';
  $grant = null;
  $vendors = $items = $facilities = $equipment = $itemNames = [];
  $budget = $feature === 'maintenance' && featureEnabled($db, $unit, $domain, 'budget');
  if ($budget) {
    foreach ($db->query("SELECT fiscal_year,item_code,name,active FROM budget_items WHERE item_code GLOB 'custom*' ORDER BY fiscal_year,item_code") as $row) {
      $itemNames[$row['fiscal_year']][$row['item_code']] = $row['name'];
      if ($staff && $row['active']) $items[$row['fiscal_year']][$row['item_code']] = $row['name'];
    }
  }
  if ($staff) {
    $table = $feature === 'projects' ? 'projects_change_grants' : 'maintenance_change_grants';
    $query = $db->prepare("SELECT allowed,revision FROM $table WHERE user_id=? AND department_id=? AND domain=?");
    $query->execute([$actor, $unit, $domain]);
    $grant = $query->fetch();
    $vendors = array_column(repairVendors($db, $unit), 'name', 'id');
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
  $state = compact('feature', 'unit', 'domain', 'staff', 'vendors', 'items', 'facilities', 'equipment') + [
    'user' => $actor, 'department' => $access['name'], 'change' => !empty($grant['allowed']),
    'budget' => $budget, 'itemNames' => $itemNames,
  ];
  $state['contracts'] = contractRecords($db, $state);
  if ($feature === 'projects') {
    $state['inspection'] = $domain === 'park' && featureEnabled($db, $unit, $domain, 'inspection');
    $state['repair'] = featureEnabled($db, $unit, $domain, 'repair');
    $state['repairGrants'] = $staff && $state['repair'] ? repairGrants($db, $actor, $unit) : [];
    $state += projectCatalog($db, $state);
  }
  // 業務・支払のいずれを変更しても契約版が進む。候補や許可の変更も保存前に照合する。
  $versions = array_column($state['contracts'], 'version', 'id');
  $scope = $state;
  unset($scope['contracts']);
  $state['revision'] = hash('sha256', serialize([$scope, $grant, $versions]));
  return $state;
}

function contractPage(PDO $db, string $feature, array $user, string $domain, array $input): array
{
  $unit = positiveId($input['department_id'] ?? '');
  $year = $input['year'] ?? (string) repairYear(nowJst());
  if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') throw new HttpError(422, '年度を確認してください。', 'year');
  $on = equipmentDate($input, 'on', '指定日') ?? '';
  $kind = $input['kind'] ?? '';
  if (!in_array($kind, ['', 'mixed', 'unknown'], true)) positiveId($kind);
  $state = contractState($db, $user, $domain, $unit, $feature);
  $facility = $input['facility_id'] ?? '';
  $selected = empty($input['selected']) ? null : positiveId($input['selected']);
  if (($facility !== '' && !isset($state['facilities'][positiveId($facility)]))
    || ($selected !== null && !isset($state['contracts'][$selected]))) throw new HttpError(404, '対象が見つかりません。');
  $return = parkLedgerReturn($input, $unit, $domain);
  return $state + compact('on', 'kind', 'selected') + [
    'year' => (int) $year, 'facility_id' => $facility, 'key' => newKey(), 'detail' => $return['detail'],
    'base' => ['page' => $feature, 'domain' => $domain] + $return['back'],
  ];
}

function contractRequest(PDO $db, string $feature, string $domain, array $input): int
{
  $unit = positiveId($input['department_id'] ?? '');
  $key = saveKey($input);
  $action = $input['action'] ?? '';
  $specific = $feature === 'projects' ? ['complete', 'revise', 'link'] : ['term', 'classify'];
  if (!in_array($action, ['create', 'order', 'change', 'cancel', 'pay', 'correct', 'void', ...$specific], true)) {
    throw new HttpError(422, '操作を選び直してください。', 'action');
  }
  unset($input['csrf']);
  ksort($input);
  $linking = $feature === 'projects' && isset($input['links']) && json_decode($input['links'], false, 4) !== [];
  currentUser($db, true);
  $result = transaction($db, function () use ($db, $feature, $domain, $unit, $input, $action, $key, $linking) {
    $user = currentUser($db);
    $actor = $user['id'];
    $state = contractState($db, $user, $domain, $unit, $feature);
    if ($action === 'classify' && !$state['budget']) throw new HttpError(403, 'この所管で簡易予算を利用できません。');
    $restricted = $linking || in_array($action, ['change', 'cancel', 'correct', 'void', 'link', 'revise', 'classify'], true);
    if (!$state['staff'] || (!$state['change'] && $restricted)) {
      throw new HttpError(403, 'この操作の権限がありません。');
    }
    $scope = [$domain, $input];
    if ($feature === 'projects') $scope[] = $feature;
    $hash = hash('sha256', serialize($scope));
    $query = $db->prepare('SELECT request_hash,contract_id,created_at,repair_scope FROM contract_receipts WHERE user_id=? AND request_key=?');
    $query->execute([$actor, $key]);
    $now = nowJst();
    if ($prior = $query->fetch()) {
      if (!isset($state['contracts'][$prior['contract_id']])) throw new HttpError(404, '対象が見つかりません。');
      if ($prior['request_hash'] !== $hash
        || strtotime($prior['created_at']) + 86400 <= strtotime($now)) {
        throw new HttpError(409, '受付済みの操作です。履歴を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
      }
      foreach (json_decode($prior['repair_scope'], true, 6, JSON_THROW_ON_ERROR) as [$facility, $equipment, $years]) {
        if (!$state['repair'] || ($equipment !== null && !isset($state['equipment'][$equipment]))) {
          throw new HttpError(403, 'この修繕を参照できません。');
        }
        foreach ($years as $year) {
          if (!isset($state['repairGrants'][$facility][$year]['correct'])) throw new HttpError(403, '修繕訂正権限がありません。');
        }
      }
      return $prior['contract_id'];
    }
    $details = ['domain' => $domain, 'department_id' => $unit, 'operation' => $action];
    if (($input['revision'] ?? '') !== $state['revision']) {
      audit($db, $actor, $feature . '.conflict', null, $details);
      return new HttpError(409, '対象・契約または設定が変更されました。最新の内容を確認してください。', 'revision', 'VERSION_CONFLICT');
    }
    // 同一トランザクションで書いた修繕だけを再送時の再認可対象とする。
    $repairScope = [];
    $state['repairScope'] =& $repairScope;
    $id = $feature === 'projects' ? projectWrite($db, $state, $input) : contractWrite($db, $state, $input);
    $db->exec('DELETE FROM contract_receipts WHERE rowid IN
      (SELECT rowid FROM contract_receipts WHERE unixepoch(created_at)<=unixepoch()-86400 LIMIT 50)');
    $db->prepare('INSERT INTO contract_receipts(user_id,request_key,request_hash,contract_id,created_at,repair_scope) VALUES (?,?,?,?,?,?)')
      ->execute([$actor, $key, $hash, $id, $now, json_encode($repairScope, JSON_THROW_ON_ERROR)]);
    $before = $state['contracts'][$id]['version'] ?? 0;
    audit($db, $actor, $feature . '.' . $action, $id, $details + ['before_version' => $before, 'after_version' => $before + 1]);
    return $id;
  });
  if ($result instanceof HttpError) throw $result;
  return $result;
}
