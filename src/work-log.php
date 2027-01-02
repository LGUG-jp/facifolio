<?php
declare(strict_types=1);

const WORK_SOURCES = ['historical' => '履歴あり', 'unknown' => '当時情報不明', 'estimated' => '推定', 'confirmed' => '原資料確認済み'];
const WORK_STATUSES = ['done' => '完了', 'ongoing' => '対応中', 'needed' => '要対応'];

function loadWorkPage(PDO $db, array &$view, array $input, int $user): void
{
  $department = positiveId($input['department_id']);
  $id = $view['page'] === 'work-history' && array_key_exists('summary', $input) && ($input['id'] ?? '') === ''
    ? null : positiveId($input['id']);
  $access = domainAccess($db, $user, 'park', 'work_log');
  if (!isset($access[$department])) throw new HttpError(404, '対象が見つかりません。');
  $view['department'] = $access[$department]['name'];
  $view['departmentId'] = $department;
  $view['role'] = $access[$department]['role'];
  $view['input'] = $input;
  if ($view['page'] === 'work-history') {
    if (isset($input['summary'])) $view['summaryFilters'] = workReturnFilters($input['summary']);
    $view['park'] = $id === null ? null : findPark($db, $department, $id);
    return;
  }
  if (isset($input['history'])) $view['historyFilters'] = workReturnFilters($input['history']);
  $view['park'] = editablePark($db, $access, $department, $id);
  $view['log'] = isset($input['log_id'])
    ? workOriginal($db, $user, $department, $id, positiveId($input['log_id'])) : null;
  if (($view['log']['record_status'] ?? 'active') !== 'active') {
    throw new HttpError(409, 'この日誌は取消済みです。', reason: 'DELETED_CONFLICT');
  }
  $view['catalog'] = workCatalog($db, $user, $department, $view['log']);
  loadWorkDrafts($db, $view, $input, $user);
  $view['key'] = newKey();
}

function workYear(string $date): int
{
  return (int) substr($date, 0, 4) - (int) (substr($date, 5, 2) < '04');
}

function workCanCorrect(PDO $db, int $user, int $department, int $facility, string $date): bool
{
  $query = $db->prepare('SELECT 1 FROM work_correction_grants
    WHERE user_id=? AND department_id=? AND facility_id=? AND fiscal_year=? AND allowed=1');
  $query->execute([$user, $department, $facility, workYear($date)]);
  return (bool) $query->fetchColumn();
}

function workOriginal(PDO $db, int $user, int $department, int $facility, int $id): array
{
  // 呼出元で現所管・公園・職員資格を確認済み。
  $query = $db->prepare('SELECT * FROM work_logs WHERE id=? AND facility_id=?');
  $query->execute([$id, $facility]);
  $log = $query->fetch();
  if (!$log || ($log['equipment_id'] && !featureEnabled($db, $department, 'park', 'equipment'))) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  if (!workCanCorrect($db, $user, $department, $facility, $log['work_on'])) {
    throw new HttpError(403, '対象公園・年度の日誌を訂正する資格が必要です。');
  }
  $query = $db->prepare('SELECT person_id, person_name FROM work_log_workers WHERE work_log_id=? ORDER BY person_id');
  $query->execute([$id]);
  $log['workers'] = $query->fetchAll(PDO::FETCH_KEY_PAIR);
  return $log;
}

function workCatalog(PDO $db, int $user, int $department, ?array $log): array
{
  $query = $db->prepare("SELECT f.id, f.name, f.version, f.reading, f.alias, f.management_no, f.address, f.daily,
      d.name AS department, p.favorite, p.recent_at, c.type_name, c.area_name, c.management_name
    FROM facilities f JOIN departments d ON d.id=f.department_id JOIN park_classification c ON c.id=f.id
    LEFT JOIN ledger_preferences p ON p.facility_id=f.id AND p.department_id=f.department_id AND p.user_id=?
    WHERE f.department_id=? AND f.domain='park' AND (f.status!='retired' OR f.id=?) ORDER BY f.search_name, f.id");
  $query->execute([$user, $department, $log['facility_id'] ?? null]);
  $parks = array_column($query->fetchAll(), null, 'id');
  $equipmentEnabled = featureEnabled($db, $department, 'park', 'equipment');
  $equipment = [];
  if ($equipmentEnabled) {
    $query = $db->prepare("SELECT e.id, e.facility_id, e.name, e.version, e.management_no
      FROM equipments e JOIN facilities f ON f.id=e.facility_id
      WHERE f.department_id=? AND f.domain='park' AND ((e.status='active' AND f.status!='retired') OR e.id=?)
      ORDER BY e.id");
    $query->execute([$department, $log['equipment_id'] ?? null]);
    $equipment = array_column($query->fetchAll(), null, 'id');
  }
  $types = masterCandidates($db, 'work_type', $department);
  $people = personCandidates($db, 'worker', $department);
  $batch = workBatchRevision($db, $user, $department) !== false;
  $query = $db->prepare('SELECT revision FROM work_confirmation_grants WHERE user_id=? AND department_id=? AND allowed=1');
  $query->execute([$user, $department]);
  $confirmation = $query->fetchColumn();
  return compact('parks', 'equipmentEnabled', 'equipment', 'types', 'people', 'batch', 'confirmation', 'user');
}

function workBatchRevision(PDO $db, int $user, int $department): string|false
{
  $query = $db->prepare('SELECT revision FROM work_batch_grants WHERE user_id=? AND department_id=? AND allowed=1');
  $query->execute([$user, $department]);
  return $query->fetchColumn();
}

// 点検と同じ期間履歴・根拠判定を利用し、原資料の確認資格は日誌専用に照合する。
function workSnapshot(PDO $db, int $facility, ?int $equipment, string $date, array $row, array $catalog): array
{
  if (($row['source'] ?? '') === '') $row['source'] = 'unknown';
  if (!in_array($row['source'], ['unknown', 'confirmed', 'estimated'], true)) {
    throw new HttpError(422, '当時情報の根拠を選んでください。', 'source');
  }
  if ($row['source'] === 'confirmed' && !$catalog['confirmation']) {
    throw new HttpError(403, '日誌の原資料確認資格が必要です。', 'source');
  }
  $q = $db->prepare('SELECT department_id AS id,name,effective_from FROM inspection_department_history
    WHERE facility_id=? ORDER BY effective_from DESC');
  $q->execute([$facility]);
  $unit = inspectionCandidate($q->fetchAll(), $date);
  $q = $db->prepare('SELECT type_id AS id,name,effective_from FROM inspection_type_history
    WHERE equipment_id=? ORDER BY effective_from DESC');
  $q->execute([$equipment]);
  $issues = [];
  $snapshot = inspectionSnapshot(['editor' => $catalog['user'], 'targets' => [
    $equipment ?? 0 => ['history' => $q->fetchAll()],
  ]], $equipment ?? 0, $row, $date, $unit, $issues);
  if ($issues) {
    throw new HttpError(422, $row['source'] === 'estimated' ? '推定に使える履歴がありません。' : reset($issues), 'source');
  }
  $q = $db->prepare("SELECT type_id,type_name,area_id,area_name,management_id,management_name
    FROM classification_history WHERE facility_id=? AND date(recorded_at,'+9 hours')<=? ORDER BY id DESC LIMIT 1");
  $q->execute([$facility, $date]);
  return [
    'department_id' => $snapshot['department_id_at_event'], 'department_name' => $snapshot['department_name_at_event'] ?? '不明',
    'equipment_type_id' => $snapshot['type_id_at_event'], 'equipment_type_name' => $snapshot['type_name_at_event'],
    'classification' => json_encode($q->fetch() ?: [], JSON_THROW_ON_ERROR),
    'snapshot_source' => $snapshot['snapshot_source'], 'confirmation_reference' => $snapshot['confirmation_reference'],
    'confirmed_by' => $snapshot['confirmed_by'],
  ];
}

function workRow(PDO $db, array $catalog, ?array $old, string $date, mixed $object): array
{
  $keys = ['facility_id', 'equipment_id', 'work_type_id', 'duration_minutes', 'status', 'content'];
  $optional = ['source', 'confirmation_reference', 'department_name_at_event', 'type_name_at_event'];
  if (!is_object($object) || array_diff(array_keys((array) $object), $keys, $optional)) {
    throw new HttpError(422, '入力列を確認してください。', 'facility_id');
  }
  $row = (array) $object;
  foreach (array_merge($keys, array_intersect($optional, array_keys($row))) as $key) {
    if (!is_string($row[$key] ?? null)) throw new HttpError(422, '入力形式を確認してください。', $key);
  }
  $park = $catalog['parks'][$row['facility_id']] ?? null;
  if (!$park || ($old && $old['facility_id'] !== $park['id'])) {
    throw new HttpError($row['facility_id'] === '' ? 422 : 404, '公園を選び直してください。', 'facility_id');
  }
  $equipment = $catalog['equipment'][$row['equipment_id']] ?? null;
  if ($row['equipment_id'] !== '' && (!$equipment || $equipment['facility_id'] !== $park['id'])) {
    throw new HttpError(404, '選択した公園の設備を指定してください。', 'equipment_id');
  }
  $type = $catalog['types'][$row['work_type_id']] ?? null;
  $sameType = $old && (string) $old['work_type_id'] === $row['work_type_id'];
  if (!$sameType && !$type) {
    throw new HttpError($row['work_type_id'] === '' ? 422 : 404, '作業種別を選び直してください。', 'work_type_id');
  }
  if (!isset(WORK_STATUSES[$row['status']])) throw new HttpError(422, '作業状態を選んでください。', 'status');
  $duration = $row['duration_minutes'];
  if ($duration !== '' && (!preg_match('/\A[0-9]{1,4}\z/', $duration) || (int) $duration > 1440)) {
    throw new HttpError(422, '時間は0～1,440分または空欄にしてください。', 'duration_minutes');
  }
  $content = mb_trim(str_replace(["\r\n", "\r"], "\n", $row['content']));
  if ($content === '' || mb_strlen($content) > 1000 || preg_match('/\p{Cc}/u', str_replace("\n", '', $content))) {
    throw new HttpError(422, '作業内容は1,000文字以内で入力してください。', 'content');
  }
  $equipmentId = $equipment['id'] ?? null;
  $sameEquipment = $old && $old['equipment_id'] === $equipmentId;
  $snapshot = $old && ($row['source'] ?? '') === '' && $sameEquipment && $date === $old['work_on']
    ? array_intersect_key($old, array_flip(['department_id','department_name','equipment_type_id','equipment_type_name','classification','snapshot_source','confirmation_reference','confirmed_by']))
    : workSnapshot($db, $park['id'], $equipmentId, $date, $row, $catalog);
  $values = [
    'facility_id' => $park['id'], 'facility_name' => $old['facility_name'] ?? $park['name'],
    'equipment_id' => $equipmentId, 'equipment_name' => $sameEquipment ? $old['equipment_name'] : ($equipment['name'] ?? null),
    'work_type_id' => (int) $row['work_type_id'], 'work_type_name' => $sameType ? $old['work_type_name'] : $type['name'],
    'work_on' => $date, 'duration_minutes' => $duration === '' ? null : (int) $duration,
    'status' => $row['status'], 'content' => $content,
  ] + $snapshot;
  return [$values, [$park['version'], $equipment['version'] ?? null, $type['version'] ?? null]];
}

function workValidate(PDO $db, array $input, array $catalog, ?array $old): array
{
  if ($input['mode'] === 'cancel') {
    return [[['record_status' => 'cancelled']], $old['workers'], []];
  }
  $date = equipmentDate($input, 'work_on', '作業日');
  if (!$date || workYear($date) < 1000 || workYear($date) > 9998 || ($old && workYear($date) !== workYear($old['work_on']))) {
    throw new HttpError(422, '作業日を確認してください。訂正で年度は変更できません。', 'work_on');
  }
  $ids = json_decode($input['workers'] ?? '', false, 3);
  if (!is_array($ids) || !$ids) throw new HttpError(422, '作業員を選んでください。', 'workers');
  $people = $versions = [];
  foreach ($ids as $id) {
    if (!is_string($id) || isset($people[$id])) throw new HttpError(422, '作業員の重複・形式を確認してください。', 'workers');
    $person = $catalog['people'][$id] ?? null;
    $people[$id] = $old['workers'][$id] ?? $person['name'] ?? throw new HttpError(404, '作業員を選び直してください。', 'workers');
    $versions['people'][$id] = $person['version'] ?? null;
  }
  $rows = json_decode($input['rows'] ?? '', false, 4);
  if (!is_array($rows) || !$rows || count($rows) > 50 || ($old && count($rows) !== 1)) {
    throw new HttpError(422, '新規は1～50行、訂正は1行で指定してください。', 'rows');
  }
  if (count($rows) > 1 && !$catalog['batch']) throw new HttpError(403, '日誌の一括登録資格が必要です。');
  $items = [];
  foreach ($rows as $index => $object) {
    $line = $index + 1;
    try {
      [$items[], $versions['rows'][]] = workRow($db, $catalog, $old, $date, $object);
    } catch (HttpError $error) {
      throw new HttpError($error->status, "{$line}行目：" . $error->getMessage(), "row_{$line}_" . $error->field);
    }
  }
  return [$items, $people, $versions];
}

function writeWork(PDO $db, int $user, array $values, array $people, ?array $old, string $reason): int
{
  $now = nowJst();
  $values += ['updated_by' => $user, 'updated_at' => $now, 'reason' => $reason];
  // 列名は workRow と取消処理の固定列に限定し、送信されたキーを使わない。
  if ($old) {
    $id = $old['id'];
    $db->prepare('INSERT INTO work_log_versions VALUES (?,?,?)')
      ->execute([$id, $old['version'], json_encode($old, JSON_THROW_ON_ERROR)]);
    $assign = implode('=?, ', array_keys($values));
    $query = $db->prepare("UPDATE work_logs SET $assign=?, version=version+1 WHERE id=? AND version=?");
    $query->execute([...array_values($values), $id, $old['version']]);
    if (!$query->rowCount()) throw new HttpError(409, '日誌の版が変わりました。', reason: 'VERSION_CONFLICT');
    if (isset($values['record_status'])) return $id;
    $db->prepare('DELETE FROM work_log_workers WHERE work_log_id=?')->execute([$id]);
  } else {
    $values += ['created_by' => $user, 'created_at' => $now];
    $columns = implode(',', array_keys($values));
    $slots = implode(',', array_fill(0, count($values), '?'));
    $db->prepare("INSERT INTO work_logs ($columns) VALUES ($slots)")->execute(array_values($values));
    $id = (int) $db->lastInsertId();
  }
  $insert = $db->prepare('INSERT INTO work_log_workers VALUES (?,?,?)');
  foreach ($people as $person => $name) $insert->execute([$id, $person, $name]);
  return $id;
}

function processWork(PDO $db, array $input, string $key, bool $save): array
{
  $user = currentUser($db)['id'];
  $department = positiveId($input['department_id']);
  $facility = positiveId($input['id']);
  $access = domainAccess($db, $user, 'park', 'work_log');
  editablePark($db, $access, $department, $facility);
  $mode = $input['mode'] ?? '';
  $old = $mode === 'create' ? null : workOriginal($db, $user, $department, $facility, positiveId($input['log_id'] ?? ''));
  $reason = $old ? textField($input, 'reason', '訂正・取消理由') : '';
  $payload = array_diff_key($input, array_flip(['page','action','csrf','layout','q']));
  ksort($payload);
  $hash = hash('sha256', serialize([$user, $payload]));
  $prior = $db->prepare('SELECT request_hash,log_ids,created_at FROM work_receipts WHERE created_by=? AND idempotency_key=?');
  $prior->execute([$user, $key]);
  if ($receipt = $prior->fetch()) {
    if ($input['action'] !== 'save' || $receipt['request_hash'] !== $hash) {
      throw new HttpError(409, '受付済みです。作業履歴を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    // 再送でも全公園と設備の現在の閲覧範囲を確認する。
    $ids = json_decode($receipt['log_ids'], true, 3, JSON_THROW_ON_ERROR);
    if (count($ids) === 1 && (new DateTimeImmutable($receipt['created_at']))->modify('+1 day')->format(DATE_ATOM) <= nowJst()) {
      throw new HttpError(409, '再送期限を過ぎています。作業履歴を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    foreach ($mode === 'cancel' ? [] : json_decode($input['rows'], true, 4) as $row) {
      if (($row['source'] ?? '') !== 'confirmed') continue;
      $grant = $db->prepare('SELECT allowed FROM work_confirmation_grants WHERE user_id=? AND department_id=?');
      $grant->execute([$user, $department]);
      if (!$grant->fetchColumn()) throw new HttpError(403, '日誌の原資料確認資格が必要です。');
      break;
    }
    if (count($ids) > 1 && !workBatchRevision($db, $user, $department)) {
      throw new HttpError(403, '日誌の一括登録資格が必要です。');
    }
    $query = $db->prepare("SELECT count(*) FROM work_logs w JOIN facilities f ON f.id=w.facility_id
      WHERE w.id IN (SELECT value FROM json_each(?)) AND f.department_id=? AND f.domain='park'
      AND (w.equipment_id IS NULL OR CAST(? AS INTEGER)=1)");
    $query->execute([$receipt['log_ids'], $department, (int) featureEnabled($db, $department, 'park', 'equipment')]);
    if ($query->fetchColumn() !== count($ids)) throw new HttpError(404, '対象が見つかりません。');
    return ['saved' => count($ids), 'key' => newKey()];
  }
  if ($old && ($old['record_status'] !== 'active' || (string) $old['version'] !== ($input['version'] ?? ''))) {
    throw new HttpError(409, '別の操作で日誌が更新されました。', reason: 'VERSION_CONFLICT', latest: ['log' => $old]);
  }
  $scope = [$user, $department, $facility];
  if (in_array($input['action'], ['draft','discard'], true)) {
    return writeWorkDraft($db, $scope, $input, $key, hash('sha256', $input['action'].$hash));
  }
  $reserved = $db->prepare('SELECT 1 FROM work_draft_receipts WHERE user_id=? AND request_key=?');
  $reserved->execute([$user, $key]);
  if ($reserved->fetchColumn()) {
    throw new HttpError(409, '下書きで受付済みです。入力を再確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
  }
  $catalog = workCatalog($db, $user, $department, $old);
  $draft = isset($input['draft_id']) ? readWorkDraft($db, $scope, $input, $catalog) : null;
  [$items, $people, $versions] = workValidate($db, $input, $catalog, $old);
  $period = null;
  foreach ($items as $index => $item) {
    if (!isset($item['equipment_id'])) continue;
    $period ??= $db->prepare('SELECT installed_on, transferred_on, transferred_from_equipment_id, retired_on
      FROM equipments WHERE id=? AND facility_id=?');
    $period->execute([$item['equipment_id'], $item['facility_id']]);
    $equipment = $period->fetch();
    $date = $item['work_on'];
    if ($date < ($equipment['installed_on'] ?? '') || $date < (lastTransferDate($db, $equipment, $department) ?? '')
        || ($equipment['retired_on'] !== null && $date > $equipment['retired_on'])) {
      $line = $index + 1;
      throw new HttpError(422, "{$line}行目：作業日は設備の設置・移設日から撤去日までの期間にしてください。", 'work_on');
    }
  }
  if (in_array('confirmed', array_column($items, 'snapshot_source'), true)) {
    $versions['confirmation'] = $catalog['confirmation'];
  }
  if (count($items) > 1) $versions['batch'] = workBatchRevision($db, $user, $department);
  if ($old) {
    $grant = $db->prepare('SELECT revision FROM work_correction_grants WHERE user_id=? AND department_id=?');
    $grant->execute([$user, $department]);
    $versions['correction'] = $grant->fetchColumn();
  }
  $proof = ['digest' => hash('sha256', serialize([$hash, $items, $people, $versions, $old])),
    'request' => $hash, 'rows' => $versions['rows'] ?? [], 'people' => $versions['people'] ?? []];
  if (!$save) {
    $_SESSION['work_previews'][$key] = $proof;
    $_SESSION['work_previews'] = array_slice($_SESSION['work_previews'], -10, null, true);
    $targets = [];
    $minutes = $missing = 0;
    foreach ($mode === 'cancel' ? [$old] : $items as $row) {
      $targets[] = array_intersect_key($row, array_flip(['facility_name','equipment_name','work_type_name','snapshot_source','department_name','equipment_type_name']));
      if ($row['duration_minutes'] === null) ++$missing;
      else $minutes += $row['duration_minutes'] * count($people);
    }
    return compact('targets', 'minutes', 'missing', 'key') + ['people' => array_values($people), 'checked' => count($items)];
  }
  $preview = $_SESSION['work_previews'][$key] ?? null;
  if ($preview !== $proof) {
    if (($preview['request'] ?? null) === $hash) {
      if ($preview['people'] !== $proof['people']) {
        throw new HttpError(409, '作業員が変更されました。再確認してください。', 'workers', 'VERSION_CONFLICT');
      }
      foreach ($proof['rows'] as $index => $row) {
        $diff = array_diff_assoc($row, $preview['rows'][$index]);
        if (!$diff) continue;
        $field = ['facility_id', 'equipment_id', 'work_type_id'][array_key_first($diff)];
        $line = $index + 1;
        throw new HttpError(409, "{$line}行目の対象が変更されました。再確認してください。", "row_{$line}_$field", 'VERSION_CONFLICT');
      }
    }
    throw new HttpError(409, '入力または対象が変わりました。再確認してください。', reason: 'VERSION_CONFLICT');
  }
  $ids = [];
  foreach ($items as $item) {
    $id = writeWork($db, $user, $item, $people, $old, $reason);
    $ids[] = $id;
    audit($db, $user, "work_log.$mode", $id, [
      'department_id' => $department, 'facility_id' => $item['facility_id'] ?? $facility,
      'version' => ($old['version'] ?? 0) + 1, 'workers' => count($people),
    ]);
  }
  if ($draft) removeWorkDraft($db, $scope, $draft, 'confirm');
  $db->exec('DELETE FROM work_receipts WHERE rowid IN
    (SELECT rowid FROM work_receipts WHERE unixepoch(created_at)<=unixepoch()-86400 AND json_array_length(log_ids)=1 LIMIT 50)');
  $receipt = $db->prepare('INSERT INTO work_receipts VALUES (?,?,?,?,?)');
  $receipt->execute([$user, $key, $hash, json_encode($ids, JSON_THROW_ON_ERROR), nowJst()]);
  if ($receipt->rowCount() !== 1) throw new RuntimeException('日誌の受付を保存できませんでした。');
  return ['saved' => count($ids), 'key' => newKey()];
}

function workRequest(PDO $db, array $input): array
{
  $allowed = ['page','action','mode','key','csrf','department_id','id','q','layout','work_on','workers','rows','log_id','version','reason','draft_id','draft_version'];
  if (array_filter($input, 'is_array') || array_diff(array_keys($input), $allowed) || !in_array($input['mode'] ?? '', ['create','edit','cancel'], true)
    || !in_array($input['action'] ?? '', ['preview','save','draft','discard'], true)
    || isset($input['draft_id']) !== isset($input['draft_version'])
    || ($input['action'] === 'discard' && !isset($input['draft_id']))
    || ((isset($input['draft_id']) || in_array($input['action'], ['draft','discard'], true))
      && ($input['mode'] !== 'create' || ($input['log_id'] ?? '') !== '' || ($input['version'] ?? '') !== ''))) {
    throw new HttpError(422, '日誌の操作と入力項目を確認してください。');
  }
  $key = saveKey($input);
  if ($input['action'] === 'preview') {
    unset($_SESSION['work_previews'][$key]);
    return readSnapshot($db, fn() => processWork($db, $input, $key, false));
  }
  $result = transaction($db, function () use ($db, $input, $key) {
    $db->exec('SAVEPOINT work_rows');
    try {
      return processWork($db, $input, $key, true);
    } catch (HttpError $error) {
      if (!in_array($error->status, [403, 404, 409], true)) throw $error;
      $db->exec('ROLLBACK TO work_rows');
      audit($db, currentUser($db)['id'], $error->status === 409 ? 'work_log.conflict' : 'work_log.denied',
        positiveId($input['id']), ['department_id' => positiveId($input['department_id']), 'mode' => $input['mode'],
          'status' => $error->status, 'reason' => $error->reason, 'field' => $error->field]);
      return $error;
    }
  });
  unset($_SESSION['work_previews'][$key]);
  if ($result instanceof HttpError) throw $result;
  return $result;
}

function workCorrectionScope(PDO $db, int $department, array $input, array $row, bool $allow): array
{
  if (!$allow) return ['facility_id' => $row['facility_id'], 'fiscal_year' => $row['fiscal_year']];
  $id = $input['facility_id'] ?? '';
  $query = $db->prepare("SELECT id FROM facilities WHERE domain='park' AND department_id=? AND id=?");
  $query->execute([$department, $id]);
  if ((string) $query->fetchColumn() !== $id || $id === '') {
    throw new HttpError(422, '担当部署の公園の台帳IDを確認してください。', 'facility_id');
  }
  $year = $input['fiscal_year'] ?? '';
  if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') {
    throw new HttpError(422, '作業年度は西暦1000～9998で入力してください。', 'fiscal_year');
  }
  return ['facility_id' => (int) $id, 'fiscal_year' => (int) $year];
}

function workMasterImpact(PDO $db, array $departments, string $kind, int $id): int
{
  $reference = $kind === 'person'
    ? 'EXISTS (SELECT 1 FROM work_log_workers p WHERE p.work_log_id=w.id AND p.person_id=?)'
    : 'w.work_type_id=?';
  $query = $db->prepare("SELECT count(*) FROM work_logs w JOIN facilities f ON f.id=w.facility_id
    WHERE f.domain='park' AND f.department_id=? AND w.record_status='active'
      AND (w.equipment_id IS NULL OR CAST(? AS INTEGER)=1) AND $reference");
  $count = 0;
  foreach ($departments as $department) {
    $query->execute([$department, (int) featureEnabled($db, $department, 'park', 'equipment'), $id]);
    $count += $query->fetchColumn();
  }
  return $count;
}
