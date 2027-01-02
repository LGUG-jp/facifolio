<?php
declare(strict_types=1);

const BUDGET_ITEMS = ['electricity' => '電気料金', 'water' => '水道料金', 'repair' => '修繕費'];
const BUDGET_MODES = ['lump_sum' => '一括管理', 'by_type' => '種別別管理'];

function budgetAccess(PDO $db, array $user, string $domain, int $unit, bool $config): array
{
  if ($config) {
    if (!canManageDomains($user)) throw new HttpError(403, '予算設定の権限が必要です。');
    if (!featureEnabled($db, $unit, $domain, 'budget')) throw new HttpError(404, '対象が見つかりません。');
    $query = $db->prepare('SELECT name FROM departments WHERE id=?');
    $query->execute([$unit]);
    return [$query->fetchColumn(), false, false, false, []];
  }
  $access = domainAccess($db, $user['id'], $domain, 'budget')[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  if ($access['role'] !== 'staff') return [$access['name'], false, false, false, []];
  $query = $db->prepare('SELECT b.allowed AS batch,c.allowed AS cancel,b.revision AS batch_revision,c.revision AS cancel_revision
    FROM budget_batch_grants b JOIN budget_cancel_grants c USING(user_id,department_id,domain)
    WHERE user_id=? AND department_id=? AND domain=?');
  $query->execute([$user['id'], $unit, $domain]);
  $grants = $query->fetch();
  return [$access['name'], true, !empty($grants['batch']), !empty($grants['cancel']), $grants];
}

function budgetState(PDO $db, array $user, string $domain, int $unit, int $year, bool $config = false): array
{
  [$department, $staff, $batch, $cancel, $grants] = budgetAccess($db, $user, $domain, $unit, $config);
  if ($year < 1000 || $year > 9998) throw new HttpError(422, '年度は1000～9998の西暦で入力してください。', 'year');
  $scope = [$domain, $unit, $year];
  $versions = [$scope, $user['id'], $config, $department, $staff, $grants];
  $items = $history = $types = $retiredTypes = $budgetIds = [];
  foreach (BUDGET_ITEMS as $code => $name) {
    $items[$code] = ['name' => $name, 'active' => true, 'mode' => '', 'amounts' => []];
  }
  $query = $db->prepare('SELECT * FROM budget_items WHERE fiscal_year=? ORDER BY rowid');
  $query->execute([$year]);
  foreach ($query as $row) {
    $items[$row['item_code']] = ['name' => $row['name'], 'active' => (bool) $row['active'], 'mode' => '', 'amounts' => []];
    $versions[] = [$row['item_code'], $row['version']];
  }
  $query = $db->prepare('SELECT item_code,mode,max(id) AS id FROM budget_modes
    WHERE domain=? AND department_id=? AND fiscal_year=? GROUP BY item_code ORDER BY item_code');
  $query->execute($scope);
  foreach ($query as $row) {
    $items[$row['item_code']]['mode'] = $row['mode'];
    $versions[] = $row['id'];
  }
  // 管理者の設定版には業務データの有無や変更も含めない。
  if (!$config) {
    foreach (masterCandidates($db, 'facility_type', $unit, $domain) as $id => $type) {
      $types[$id] = $type['name'];
      $versions[] = [$id, $type['version']];
    }
    $query = $db->prepare("SELECT b.id,b.item_code,b.type_id,b.type_name,b.version,b.initial_yen+coalesce(sum(r.amount_yen),0) AS amount
      FROM budgets b LEFT JOIN budget_revisions r ON r.budget_id=b.id
      WHERE b.domain=? AND b.department_id=? AND b.fiscal_year=? AND b.record_status='active'
      GROUP BY b.id ORDER BY b.id");
    $query->execute($scope);
    foreach ($query as $row) {
      $items[$row['item_code']]['amounts'][$row['type_id'] ?? 0] = $row['amount'];
      $budgetIds[$row['item_code']][$row['type_id'] ?? 0] = (string) $row['id'];
      if ($row['type_id'] !== null && !isset($types[$row['type_id']])) {
        $retiredTypes[$row['type_id']] = $row['type_name'];
      }
      $versions[] = [$row['id'], $row['version']];
    }
    $history = budgetHistory($db, $scope);
    $versions[] = count($history);
  }
  $revision = hash('sha256', serialize([$versions, $items, $types]));
  return compact('domain', 'unit', 'department', 'year', 'staff', 'batch', 'cancel', 'revision', 'items', 'types', 'retiredTypes', 'history')
    + ['admin' => $config, 'budgetIds' => $budgetIds];
}

function budgetHistory(PDO $db, array $scope): array
{
  $query = $db->prepare("WITH scoped AS (
      SELECT * FROM budgets WHERE domain=? AND department_id=? AND fiscal_year=?
    ), events AS (
      SELECT item_code,0 AS type,mode AS type_name,'mode' AS action,NULL AS amount,substr(created_at,1,10) AS date,
        '' AS reason,created_by,created_at,0 AS budget_id,id FROM budget_modes WHERE domain=? AND department_id=? AND fiscal_year=?
      UNION ALL
      SELECT item_code,coalesce(type_id,0),type_name,'initial',initial_yen,fiscal_year||'-04-01','',created_by,created_at,id,0 FROM scoped
      UNION ALL
      SELECT b.item_code,coalesce(b.type_id,0),b.type_name,r.action,r.amount_yen,r.effective_date,r.reason,r.created_by,r.created_at,b.id,r.id
        FROM scoped b JOIN budget_revisions r ON r.budget_id=b.id
    ) SELECT item_code AS item,type,type_name,action,amount,date,reason,u.login AS user
      FROM events e JOIN users u ON u.id=e.created_by ORDER BY e.created_at DESC,e.budget_id DESC,e.id DESC");
  $query->execute([...$scope, ...$scope]);
  $history = [];
  foreach ($query as $row) {
    $row['type_name'] = $row['action'] === 'mode' ? BUDGET_MODES[$row['type_name']] : ($row['type_name'] ?? BUDGET_MODES['lump_sum']);
    $history[] = $row;
  }
  return $history;
}

function budgetRows(array $input, bool $config): array
{
  if (array_diff(array_keys($input), ['csrf', 'key', 'department_id', 'year', 'revision', 'rows'])) {
    throw new HttpError(422, '予算の登録に必要な項目だけを送信してください。');
  }
  $rows = json_decode($input['rows'] ?? '', false, 4);
  if (!is_array($rows) || !$rows || count($rows) > 50) throw new HttpError(422, '1～50行を指定してください。', 'rows');
  $fields = $config ? ['mode' => ['mode'], 'item' => ['name', 'active']] : [
    'initial' => ['type', 'amount', 'date'], 'adjust' => ['type', 'amount', 'date', 'reason'], 'cancel' => ['type', 'date', 'reason'],
  ];
  foreach ($rows as $index => $object) {
    $line = $index + 1;
    $action = $object->action ?? null;
    if (!is_string($action) || !isset($fields[$action])) {
      throw new HttpError(422, "{$line}行目：この画面で登録できる操作を選んでください。", "rows.$index.action");
    }
    $row = (array) $object;
    foreach ($row as $key => $value) {
      if (!is_string($value) || !in_array($key, ['action','item','type','amount','date','reason','mode','name','active'], true)
        || ($value !== '' && !in_array($key, ['action', 'item', ...$fields[$action]], true))) {
        throw new HttpError(422, "{$line}行目：操作と入力項目を確認してください。", "rows.$index.action");
      }
    }
    ksort($row);
    $rows[$index] = $row;
  }
  return $rows;
}

function budgetWrite(PDO $db, string $sql, array $params): void
{
  $statement = $db->prepare($sql);
  $statement->execute($params);
  if ($statement->rowCount() !== 1) throw new RuntimeException('予算を保存できませんでした。');
}

function saveBudgetItem(PDO $db, array &$items, int $year, array $row): string
{
  $code = $row['item'] ?? '';
  if ($code === '') $code = 'custom' . newKey();
  elseif (!isset($items[$code])) throw new HttpError(422, '費目を確認してください。', 'item');
  $name = textField($row, 'name', '費目名');
  if (!in_array($row['active'] ?? '', ['0', '1'], true)) throw new HttpError(422, '有効・無効を選んでください。', 'active');
  foreach ($items as $key => $item) {
    if ($key !== $code && $item['name'] === $name) throw new HttpError(422, '同じ年度に同名の費目があります。', 'name');
  }
  $items[$code]['name'] = $name;
  $items[$code]['active'] = $row['active'] === '1';
  if (!in_array(true, array_column($items, 'active'), true)) {
    throw new HttpError(422, '年度内に有効な費目を1件以上残してください。', 'active');
  }
  budgetWrite($db, 'INSERT INTO budget_items(fiscal_year,item_code,name,active) VALUES (?,?,?,?)
    ON CONFLICT(fiscal_year,item_code) DO UPDATE SET name=excluded.name,active=excluded.active,version=version+1',
    [$year, $code, $name, $row['active']]);
  return $code;
}

function saveBudgetRow(PDO $db, array &$state, array $row, int $user, string $now): string
{
  $year = $state['year'];
  $action = $row['action'];
  if ($action === 'item') return saveBudgetItem($db, $state['items'], $year, $row);
  $code = $row['item'] ?? '';
  $item = $state['items'][$code] ?? null;
  if (!$item || (!$item['active'] && $action !== 'cancel')) throw new HttpError(422, '有効な費目を選んでください。', 'item');
  $scope = [$state['domain'], $state['unit'], $year, $code];
  if ($action === 'mode') {
    $mode = $row['mode'] ?? '';
    if (!isset(BUDGET_MODES[$mode])) throw new HttpError(422, '管理方式を選んでください。', 'mode');
    if ($mode === $item['mode']) throw new HttpError(422, 'この管理方式は設定済みです。', 'mode');
    $query = $db->prepare("SELECT 1 FROM budgets WHERE domain=? AND department_id=? AND fiscal_year=? AND item_code=? AND record_status='active'");
    $query->execute($scope);
    if ($query->fetchColumn()) throw new HttpError(422, '予算をすべて取り消してから管理方式を変更してください。', 'mode');
    budgetWrite($db, 'INSERT INTO budget_modes(domain,department_id,fiscal_year,item_code,mode,created_by,created_at) VALUES (?,?,?,?,?,?,?)',
      [...$scope, $mode, $user, $now]);
    return $code;
  }
  if (!$item['mode']) throw new HttpError(422, '管理者に管理方式の設定を依頼してください。', 'item');
  $type = $row['type'] ?? '';
  if (($item['mode'] === 'lump_sum' && $type !== '0') || ($item['mode'] === 'by_type' && (!preg_match('/\A[1-9][0-9]*\z/', $type)
    || ($action === 'initial' && !isset($state['types'][$type]))))) {
    throw new HttpError(422, '管理方式に合う種別を選んでください。', 'type');
  }
  $current = $item['amounts'][$type] ?? null;
  $amount = $row['amount'] ?? '';
  if ($action === 'initial') {
    if ($current !== null) throw new HttpError(422, '当初予算は登録済みです。', 'type', 'BUSINESS_DUPLICATE');
    if (!preg_match('/\A[0-9]{1,15}\z/', $amount)) throw new HttpError(422, '当初額は0以上15桁以内の整数で入力してください。', 'amount');
    if (!in_array($row['date'] ?? '', ['', "$year-04-01"], true)) throw new HttpError(422, '当初予算は年度初日です。', 'date');
    budgetWrite($db, 'INSERT INTO budgets(domain,department_id,fiscal_year,item_code,type_id,type_name,initial_yen,created_by,created_at)
      VALUES (?,?,?,?,?,?,?,?,?)', [...$scope, $type === '0' ? null : $type, $state['types'][$type] ?? null, $amount, $user, $now]);
    return $code;
  }
  if ($current === null) throw new HttpError(422, '有効な予算がありません。', 'type');
  if ($action === 'adjust' && (!preg_match('/\A[+-]?[0-9]{1,15}\z/', $amount) || (int) $amount === 0
    || $current + (int) $amount < 0 || $current + (int) $amount > 999999999999999)) {
    throw new HttpError(422, '増減額は0以外の整数で、変更後の予算が0円以上15桁以内になるように入力してください。', 'amount');
  }
  $date = equipmentDate($row, 'date', '適用日');
  if (!$date || repairYear($date) !== $year) throw new HttpError(422, '年度内の適用日を入力してください。', 'date');
  $reason = textField($row, 'reason', '理由', 500);
  budgetWrite($db, "INSERT INTO budget_revisions(budget_id,action,amount_yen,effective_date,reason,created_by,created_at)
    SELECT id,?,?,?,?,?,? FROM budgets WHERE domain=? AND department_id=? AND fiscal_year=? AND item_code=?
    AND coalesce(type_id,0)=CAST(? AS INTEGER) AND record_status='active'",
    [$action, $action === 'adjust' ? $amount : null, $date, $reason, $user, $now, ...$scope, $type]);
  return $code;
}

function budgetRequest(PDO $db, string $domain, array $input, bool $config = false): void
{
  $key = saveKey($input);
  $unit = positiveId($input['department_id'] ?? '');
  $year = $input['year'] ?? '';
  if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') throw new HttpError(422, '年度を確認してください。', 'year');
  $rows = budgetRows($input, $config);
  currentUser($db, true);
  $error = transaction($db, function () use ($db, $domain, $unit, $year, $input, $config, $rows, $key) {
    $user = currentUser($db);
    $actor = $user['id'];
    $state = budgetState($db, $user, $domain, $unit, (int) $year, $config);
    if (!$config && (!$state['staff'] || (count($rows) > 1 && !$state['batch'])
      || (!$state['cancel'] && in_array('cancel', array_column($rows, 'action'), true)))) {
      throw new HttpError(403, 'この予算操作の権限がありません。');
    }
    $revision = $input['revision'] ?? '';
    $hash = hash('sha256', serialize([$config, $domain, $unit, $year, $revision, $rows]));
    $lookup = $db->prepare('SELECT request_hash,created_at FROM budget_receipts WHERE created_by=? AND idempotency_key=?');
    $lookup->execute([$actor, $key]);
    if ($prior = $lookup->fetch()) {
      if ($prior['request_hash'] !== $hash || (count($rows) === 1 && strtotime($prior['created_at']) + 86400 <= time())) {
        throw new HttpError(409, '受付済みの操作です。登録内容を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
      }
      return null;
    }
    $details = ['domain' => $domain, 'department_id' => $unit, 'fiscal_year' => (int) $year, 'config' => $config];
    if ($state['revision'] !== $revision) {
      audit($db, $actor, 'budget.conflict', null, $details);
      return new HttpError(409, '予算または設定が変更されました。最新の内容を確認してください。', 'revision', 'VERSION_CONFLICT');
    }
    $now = nowJst();
    $seen = [];
    foreach ($rows as $index => $row) {
      $action = $row['action'];
      $target = [$config ? $action : 'budget', $row['item'] ?? '', $row['type'] ?? ''];
      $identity = serialize($target);
      try {
        if (isset($seen[$identity])) throw new HttpError(422, '同じ対象が重複しています。', 'item', 'BUSINESS_DUPLICATE');
        $previous = $state['items'][$target[1]] ?? null;
        $code = saveBudgetRow($db, $state, $row, $actor, $now);
        if ($action !== 'item' || $target[1] !== '') $seen[$identity] = true;
        $event = $details + ['item' => $code];
        if ($action === 'item') {
          $fields = ['name' => true, 'active' => true];
          $event['before'] = $previous === null ? null : array_intersect_key($previous, $fields);
          $event['after'] = array_intersect_key($state['items'][$code], $fields);
        }
        audit($db, $actor, 'budget.' . $action, $action === 'item' ? null : (int) $db->lastInsertId(), $event);
      } catch (HttpError $error) {
        $line = $index + 1;
        throw new HttpError($error->status, "{$line}行目：" . $error->getMessage(), "rows.$index." . $error->field, $error->reason);
      }
    }
    budgetWrite($db, 'INSERT INTO budget_receipts(created_by,idempotency_key,request_hash,created_at) VALUES (?,?,?,?)', [$actor, $key, $hash, $now]);
    return null;
  });
  if ($error) throw $error;
}
