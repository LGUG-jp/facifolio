<?php
declare(strict_types=1);

function utilityBatchGrant(PDO $db, int $user, string $domain, int $unit): ?string
{
  $grant = $db->prepare('SELECT revision FROM utility_batch_grants
    WHERE user_id=? AND domain=? AND department_id=? AND allowed=1');
  $grant->execute([$user, $domain, $unit]);
  $revision = $grant->fetchColumn();
  return $revision === false ? null : (string) $revision;
}

function utilityBatchAccess(PDO $db, int $user, string $domain, int $unit): array
{
  $access = domainAccess($db, $user, $domain, 'utility')[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  $revision = utilityBatchGrant($db, $user, $domain, $unit);
  if ($access['role'] !== 'staff' || $revision === null) throw new HttpError(403, '光熱費の一括登録権限が必要です。');
  return [$access['name'], $revision];
}

// 台帳一覧の検索条件は復帰用。月次表は選択した領域・所管の全契約から抽出する。
function utilityBatchContracts(PDO $db, string $domain, int $unit, array $period, array $ids = []): array
{
  $month = $period['billing_ym'];
  $last = (new DateTimeImmutable($month . '-01'))->format('Y-m-t');
  $filter = $ids ? ' AND c.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : '';
  $query = $db->prepare("SELECT c.id, c.facility_id, c.manager, c.utility_type, f.name AS facility_name,
      f.status, f.version AS facility_version, r.billing_ym, r.reading_date, r.version,
      b.usage_state, b.usage_amount, b.amount_yen
    FROM facilities f JOIN utility_contracts c ON c.facility_id=f.id
    LEFT JOIN utility_readings r ON r.contract_id=c.id AND r.billing_ym=?
      AND r.reading_date>=c.effective_from AND (c.effective_to IS NULL OR r.reading_date<c.effective_to)
    LEFT JOIN utility_records b ON b.contract_id=c.id AND b.billing_ym=? AND b.record_status='active'
    WHERE f.domain=? AND f.department_id=? AND c.utility_type=?
      AND c.effective_from<=? AND (c.effective_to IS NULL OR c.effective_to>?) $filter
    ORDER BY f.search_name, f.id, c.id");
  $query->execute([$month, $month, $domain, $unit, $period['utility_type'], $last, $month . '-01', ...$ids]);
  $contracts = [];
  foreach ($query as $row) {
    $row['facility'] = ['id' => $row['facility_id'], 'name' => $row['facility_name'], 'department_id' => $unit, 'domain' => $domain];
    $contracts[$row['id']] = $row;
  }
  return $contracts;
}

function utilityBatchHistory(PDO $db, array $contract): array
{
  $history = utilityHistory($db, $contract['facility'], $contract['reading_date']);
  // 同じ台帳・同じ検針日の別契約へ行を振り替えない。日付と版は競合時の比較用に別途照合する。
  $history['revision'] = hash('sha256', serialize([$contract['id'], $contract['facility'], $contract['manager'],
    $contract['billing_ym'], $contract['utility_type'], $history['revision']]));
  return $history;
}

function utilityBatchPage(PDO $db, int $user, string $domain, array $input): array
{
  $unit = positiveId($input['department_id'] ?? '');
  [$department, $revision] = utilityBatchAccess($db, $user, $domain, $unit);
  $period = utilityPeriod($input, false);
  $return = parkLedgerReturn($input, $unit, $domain);
  $params = ['page' => 'utility-batch', 'domain' => $domain] + $period + $return['back'];
  $back = '/?page=' . $return['detail'];
  $rows = [];
  foreach (utilityBatchContracts($db, $domain, $unit, $period) as $row) {
    $row['url'] = '/?page=utility' . ledgerSuffix(['domain' => $domain, 'department_id' => $unit, 'id' => $row['facility_id']] + $period)
      . '#contract-' . $row['id'];
    if ($row['status'] !== 'retired' && $row['reading_date'] !== null && $row['usage_state'] === null) {
      $row['history'] = utilityBatchHistory($db, $row);
      $row['grant'] = $row['history']['missing'] ? utilityGrant($db, $row['facility'], $row['reading_date'], $user) : null;
    }
    $rows[] = $row;
  }
  return compact('params', 'department', 'revision', 'back', 'rows');
}

function utilityBatchRows(array $input): array
{
  if (array_diff(array_keys($input), ['action', 'csrf', 'key', 'revision', 'department_id', 'billing_ym', 'utility_type', 'rows'])) {
    throw new HttpError(422, '光熱費の一括新規登録に必要な項目だけを送信してください。');
  }
  $rows = json_decode($input['rows'] ?? '', false, 4);
  if (!is_array($rows) || !$rows || count($rows) > 50) throw new HttpError(422, '一度に登録する契約を1～50件選んでください。');
  $fields = ['contract_key', 'facility_id', 'facility_version', 'version', 'reading_date', 'estimate_revision',
    'usage_state', 'usage_amount', 'amount_yen', 'source', 'grant_revision', 'confirmation_reference',
    'department_name_at_event', 'type_name_at_event'];
  foreach ($rows as $index => $object) {
    $line = $index + 1;
    if (!is_object($object)) throw new HttpError(422, "{$line}行目の入力形式を確認してください。");
    $row = (array) $object;
    foreach ($row as $name => $value) {
      if (!is_string($value) || !in_array($name, $fields, true)) throw new HttpError(422, "{$line}行目の項目を確認してください。");
    }
    $row['source'] ??= '';
    $row['estimate_revision'] ??= '';
    $row['contract_key'] = positiveId($row['contract_key'] ?? '');
    $row['facility_id'] = positiveId($row['facility_id'] ?? '');
    ksort($row);
    $rows[$index] = $row;
  }
  return $rows;
}

function utilityBatchValues(PDO $db, array $current, array $row, int $user): array
{
  if ($current['status'] === 'retired') throw new HttpError(409, '廃止された台帳には登録できません。', 'facility_id', 'DELETED_CONFLICT');
  if ($current['usage_state'] !== null) {
    throw new HttpError(422, 'この月の明細は登録済みです。契約画面で確認してください。', 'contract_key', 'BUSINESS_DUPLICATE');
  }
  if (($row['facility_version'] ?? '') !== (string) $current['facility_version']) {
    throw new HttpError(409, '台帳が変更されました。登録先を確認し直してください。', 'facility_id', 'VERSION_CONFLICT');
  }
  $history = utilityBatchHistory($db, $current);
  if ($row['estimate_revision'] !== $history['revision']) {
    throw new HttpError(409, '契約または当時情報が変わりました。確認し直してください。', 'source', 'VERSION_CONFLICT');
  }
  if (($row['reading_date'] ?? '') !== $current['reading_date'] || ($row['version'] ?? '') !== (string) $current['version']) {
    throw new HttpError(409, '検針日が変更されました。', 'reading_date', 'VERSION_CONFLICT', [
      'reading_date' => $current['reading_date'], 'version' => $current['version'], 'estimate_revision' => $history['revision'],
    ]);
  }
  return utilityRecordInput($row) + utilitySnapshot($history, $row, $user);
}

function utilityBatchTargets(PDO $db, int $user, string $domain, int $unit, array $period, array $rows): array
{
  $contracts = utilityBatchContracts($db, $domain, $unit, $period, array_column($rows, 'contract_key'));
  // 再送の件数や競合の最新値を返すより先に、全行の現所管と原資料確認資格を照合する。
  foreach ($rows as $row) {
    $current = $contracts[$row['contract_key']] ?? null;
    if (!$current || $row['facility_id'] !== $current['facility_id']) throw new HttpError(404, '対象が見つかりません。');
    if ($current['reading_date'] !== null) {
      requireUtilityConfirmation($db, $current['facility'], $current['reading_date'], $row, $user);
    }
  }
  return $contracts;
}

function processUtilityBatch(PDO $db, string $domain, array $input, array $rows, string $key, bool $save): array
{
  $user = currentUser($db)['id'];
  $unit = positiveId($input['department_id'] ?? '');
  [, $revision] = utilityBatchAccess($db, $user, $domain, $unit);
  if (($input['revision'] ?? '') !== $revision) {
    throw new HttpError(409, '一括登録権限が変更されました。確認し直してください。', reason: 'VERSION_CONFLICT');
  }
  $period = utilityPeriod($input, true);
  $scope = [$user, $domain, $unit, $key];
  $hash = hash('sha256', serialize([$scope, $revision, $period, $rows]));
  $lookup = $db->prepare('SELECT request_hash,saved,targets_json FROM utility_batches
    WHERE created_by=? AND domain=? AND department_id=? AND idempotency_key=?');
  $lookup->execute($scope);
  if ($prior = $lookup->fetch()) {
    [$original, $targets] = json_decode($prior['targets_json'], true, flags: JSON_THROW_ON_ERROR);
    utilityBatchTargets($db, $user, $domain, $unit, $original, $targets);
    if (!$save || $prior['request_hash'] !== $hash) {
      throw new HttpError(409, '受付済みの操作です。登録内容を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    return ['saved' => $prior['saved']];
  }
  $contracts = utilityBatchTargets($db, $user, $domain, $unit, $period, $rows);
  if ($save && ($_SESSION['utility_previews'][$key] ?? null) !== $hash) {
    throw new HttpError(409, '登録する全行を確認し直してください。', reason: 'VERSION_CONFLICT', latest: ['unsaved' => true]);
  }
  $items = $errors = [];
  foreach ($rows as $index => $row) {
    $id = $row['contract_key'];
    $line = $index + 1;
    try {
      if (isset($items[$id])) throw new HttpError(422, '同じ契約が重複しています。', 'contract_key', 'BUSINESS_DUPLICATE');
      if ($contracts[$id]['reading_date'] === null) throw new HttpError(422, '契約画面で検針日を確認してください。', 'reading_date');
      $items[$id] = utilityBatchValues($db, $contracts[$id], $row, $user);
    } catch (HttpError $error) {
      $errors[] = ['line' => $line, 'field' => $error->field, 'message' => $error->getMessage(),
        'reason' => $error->reason ?? 'VALIDATION_ERROR', 'latest' => $error->latest];
      // 先頭が入力エラーでも、別の行の版・廃止競合を要求単位で監査する。
      if (!isset($primary) || ($primary->status !== 409 && $error->status === 409)) {
        $primary = $error;
        $primaryLine = $line;
      }
    }
  }
  if ($errors) {
    throw new HttpError($primary->status, "{$primaryLine}行目：" . $primary->getMessage(), "row_{$primaryLine}_" . $primary->field,
      $primary->reason, ['errors' => $errors, 'unsaved' => true]);
  }
  if (!$save) {
    $_SESSION['utility_previews'][$key] = $hash;
    $_SESSION['utility_previews'] = array_slice($_SESSION['utility_previews'], -10, null, true);
    return ['checked' => count($items)];
  }
  $now = nowJst();
  foreach ($items as $id => $values) {
    $current = $contracts[$id];
    insertUtilityRecord($db, $current['facility'], $current, $values, $user, $now);
  }
  $targets = [];
  foreach ($rows as $row) {
    $target = ['contract_key' => $row['contract_key'], 'facility_id' => $row['facility_id'], 'source' => $row['source']];
    if ($row['source'] === 'confirmed') $target['grant_revision'] = $row['grant_revision'];
    $targets[] = $target;
  }
  $receipt = $db->prepare('INSERT INTO utility_batches(created_by,domain,department_id,idempotency_key,request_hash,saved,created_at,targets_json)
    VALUES (?,?,?,?,?,?,?,?)');
  $receipt->execute([...$scope, $hash, count($items), $now, json_encode([$period, $targets], JSON_THROW_ON_ERROR)]);
  if (!$receipt->rowCount()) throw new RuntimeException('一括受付を保存できませんでした。');
  audit($db, $user, 'utility.batch_create', (int) $db->lastInsertId(), [
    'domain' => $domain, 'department_id' => $unit, 'saved' => count($items),
  ] + $period);
  return ['saved' => count($items)];
}

function utilityBatchRequest(PDO $db, string $domain, array $input): array
{
  $action = $input['action'] ?? '';
  if (!in_array($action, ['preview', 'save'], true)) throw new HttpError(400, '操作を確認してください。');
  $key = saveKey($input);
  $rows = utilityBatchRows($input);
  currentUser($db, true);
  if ($action === 'preview') {
    unset($_SESSION['utility_previews'][$key]);
    $db->beginTransaction();
    try {
      return processUtilityBatch($db, $domain, $input, $rows, $key, false);
    } finally {
      $db->rollBack();
    }
  }
  try {
    $result = transaction($db, function () use ($db, $domain, $input, $rows, $key) {
      try {
        return processUtilityBatch($db, $domain, $input, $rows, $key, true);
      } catch (HttpError $error) {
        if (!in_array($error->reason, ['VERSION_CONFLICT', 'DELETED_CONFLICT'], true)) throw $error;
        // 競合は全行の検証中に判明し、この時点ではまだ明細を書き込んでいない。
        audit($db, currentUser($db)['id'], 'utility.batch_conflict', null, [
          'domain' => $domain, 'department_id' => positiveId($input['department_id']), 'reason' => $error->reason,
        ]);
        return $error;
      }
    });
  } finally {
    unset($_SESSION['utility_previews'][$key]);
  }
  if ($result instanceof HttpError) throw $result;
  return $result;
}
