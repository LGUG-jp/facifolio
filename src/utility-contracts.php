<?php
declare(strict_types=1);

const UTILITY_TYPES = ['electricity' => '電気', 'water' => '水道'];

function utilityContext(PDO $db, int $user, string $domain, array $input, bool $write): array
{
  $unit = positiveId($input['department_id'] ?? '');
  $role = domainAccess($db, $user, $domain, 'utility')[$unit]['role'] ?? null;
  if (!$role) throw new HttpError(404, '対象が見つかりません。');
  $facility = findPark($db, $unit, positiveId($input['id'] ?? ''), $domain);
  if ($write && $role !== 'staff') throw new HttpError(403, '光熱費の契約を登録する権限がありません。');
  if ($write && $facility['status'] === 'retired') {
    throw new HttpError(409, '廃止された台帳には登録できません。', reason: 'DELETED_CONFLICT');
  }
  $month = $input['billing_ym'] ?? ($write ? '' : substr(nowJst(), 0, 7));
  $type = $input['utility_type'] ?? ($write ? '' : 'electricity');
  equipmentDate(['billing_ym' => $month . '-01'], 'billing_ym', '対象年月');
  if (!isset(UTILITY_TYPES[$type])) throw new HttpError(422, '電気か水道を選んでください。', 'utility_type');
  $return = parkLedgerReturn($input, $unit, $domain);
  $params = ['billing_ym' => $month, 'utility_type' => $type] + $return['back'];
  return compact('facility', 'role', 'params') + ['detail' => $return['detail']];
}

function utilityPage(PDO $db, array &$view, array $input): void
{
  $context = utilityContext($db, $view['user']['id'], $view['domain'], $input, false);
  ['billing_ym' => $month, 'utility_type' => $type, 'id' => $id] = $context['params'];
  $query = $db->prepare('SELECT c.*, r.reading_date, coalesce(r.version,0) AS version
    FROM utility_contracts c LEFT JOIN utility_readings r ON r.contract_id=c.id AND r.billing_ym=?
    WHERE c.facility_id=? AND c.utility_type=? AND c.effective_from<=?
      AND (c.effective_to IS NULL OR c.effective_to>?) ORDER BY c.id');
  $last = (new DateTimeImmutable($month . '-01'))->format('Y-m-t');
  $query->execute([$month, $id, $type, $last, $month . '-01']);
  $contracts = [];
  foreach ($query as $row) {
    $row['contract_key'] = (string) $row['id'];
    $row['reading_dates'] = [$month => $row['reading_date']];
    $contracts[$row['id']] = $row;
  }
  $candidates = utilityMonth($month, $contracts, []);
  $selected = isset($input['contract_key'])
    ? utilitySelection($candidates, $id, $type, $month, $input['contract_key']) : null;
  $saved = $_SESSION['utility_saved'] ?? null;
  unset($_SESSION['utility_saved']);
  $view['utility'] = $context + compact('contracts', 'selected') + [
    'eligible' => array_column($candidates, 'contract_key', 'contract_key'),
    'saved' => $saved && $saved['month'] === $month ? $saved['id'] : null,
  ];
}

function saveUtility(PDO $db, string $domain, array $input): array
{
  $user = currentUser($db, true)['id'];
  $params = utilityContext($db, $user, $domain, $input, true)['params'];
  ['id' => $facility, 'department_id' => $unit, 'billing_ym' => $month, 'utility_type' => $type] = $params;
  $action = $input['action'] ?? '';
  $day = equipmentDate($input, 'reading_date', '検針日');
  if ($action === 'create') {
    $manager = textField($input, 'manager', '管理主体');
    $from = equipmentDate($input, 'effective_from', '開始日') ?? throw new HttpError(422, '開始日を入力してください。', 'effective_from');
    $to = equipmentDate($input, 'effective_to', '終了日');
    if ($to !== null && $to <= $from) throw new HttpError(422, '終了日は開始日より後にしてください。', 'effective_to');
    if (substr($from, 0, 7) > $month || ($to !== null && $to <= $month . '-01')) {
      throw new HttpError(422, '対象月と重なる期間を指定してください。別の月は再検索してください。', 'effective_from');
    }
    $payload = [$manager, $from, $to];
  } elseif ($action === 'reading') {
    $contract = positiveId($input['contract_key'] ?? '');
    $query = $db->prepare('SELECT c.effective_from,c.effective_to,r.version,r.reading_date
      FROM utility_contracts c LEFT JOIN utility_readings r ON r.contract_id=c.id AND r.billing_ym=?
      WHERE c.id=? AND c.facility_id=? AND c.utility_type=?');
    $query->execute([$month, $contract, $facility, $type]);
    $current = $query->fetch() ?: throw new HttpError(422, '対象台帳と料金種別に合う契約を選んでください。', 'contract_key');
    $from = $current['effective_from'];
    $to = $current['effective_to'];
    if ($day === null) throw new HttpError(422, '確認した検針日を入力してください。', 'reading_date');
    $payload = [$contract, $input['version'] ?? ''];
  } else {
    throw new HttpError(400, '操作を確認してください。');
  }
  if ($day !== null && (!str_starts_with($day, $month . '-') || $day < $from || ($to !== null && $day >= $to))) {
    throw new HttpError(422, '対象月かつ契約期間内の検針日を入力してください。終了日は含みません。', 'reading_date');
  }
  $scope = [$user, $domain, $unit, saveKey($input)];
  $hash = hash('sha256', json_encode([$action, $facility, $type, $month, $day, $payload], JSON_THROW_ON_ERROR));
  $lookup = $db->prepare('SELECT * FROM utility_receipts WHERE user_id=? AND domain=? AND department_id=? AND request_key=?');
  $lookup->execute($scope);
  $version = 0;
  if ($prior = $lookup->fetch()) {
    if ($prior['request_hash'] !== $hash || $prior['expires_at'] <= time()) {
      throw new HttpError(409, 'この受付番号は再利用できません。登録済みの内容を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    $contract = $prior['contract_id'];
  } else {
    $now = nowJst();
    if ($action === 'create') {
      $insert = $db->prepare('INSERT INTO utility_contracts(facility_id,utility_type,manager,effective_from,effective_to,created_by,created_at)
        VALUES(?,?,?,?,?,?,?)');
      $insert->execute([$facility, $type, $manager, $from, $to, $user, $now]);
      if (!$insert->rowCount()) throw new RuntimeException('契約を保存できませんでした。');
      $contract = (int) $db->lastInsertId();
    } else {
      $version = $current['version'] ?? 0;
      if (($input['version'] ?? '') !== (string) $version) {
        throw new HttpError(409, '検針日が変更されました。', 'reading_date', 'VERSION_CONFLICT',
          ['reading_date' => $current['reading_date'], 'version' => $version]);
      }
    }
    if ($day !== null) {
      $save = $db->prepare('INSERT INTO utility_readings(contract_id,billing_ym,reading_date,version,updated_by,updated_at)
        VALUES (?,?,?,?,?,?) ON CONFLICT(contract_id,billing_ym) DO UPDATE SET reading_date=excluded.reading_date,
        version=excluded.version, updated_by=excluded.updated_by, updated_at=excluded.updated_at');
      $save->execute([$contract, $month, $day, $version + 1, $user, $now]);
      if (!$save->rowCount()) throw new RuntimeException('検針日を保存できませんでした。');
    }
    $db->exec('DELETE FROM utility_receipts WHERE rowid IN (SELECT rowid FROM utility_receipts WHERE expires_at<=unixepoch() LIMIT 50)');
    $receipt = $db->prepare('INSERT INTO utility_receipts(user_id,domain,department_id,request_key,request_hash,contract_id,expires_at)
      VALUES (?,?,?,?,?,?,?)');
    $receipt->execute([...$scope, $hash, $contract, time() + 86400]);
    if (!$receipt->rowCount()) throw new RuntimeException('受付を保存できませんでした。');
    audit($db, $user, 'utility.' . $action, $contract, [
      'domain' => $domain, 'department_id' => $unit, 'facility_id' => $facility, 'utility_type' => $type,
      'billing_ym' => $month, 'before' => $current['reading_date'] ?? null, 'reading_date' => $day,
      'version' => $day === null ? 0 : $version + 1,
    ] + ($action === 'create' ? ['manager' => $manager, 'effective_from' => $from, 'effective_to' => $to] : []));
  }
  return [$contract, 'utility' . ledgerSuffix(['domain' => $domain] + $params) . '#contract-' . $contract];
}
