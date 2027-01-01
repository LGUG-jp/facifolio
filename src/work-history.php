<?php
declare(strict_types=1);

const WORK_FILTERS = ['year', 'from', 'to', 'facility_id', 'work_type_id', 'person_id', 'status', 'content'];

function workSummary(PDO $db, array &$view, array $input): void
{
  $unit = positiveId($input['department_id'] ?? '');
  $access = domainAccess($db, $view['user']['id'], 'park', 'work_log');
  if (!isset($access[$unit])) throw new HttpError(404, '対象が見つかりません。');
  $allowed = [
    'page', 'department_id', 'id', 'q', 'layout', ...WORK_FILTERS,
    ...array_keys(ledgerBackFilters(LEDGER_CLASSES + ledgerFilterChoices())),
  ];
  if (array_diff(array_keys($input), $allowed)) throw new HttpError(422, '日誌の集計条件を確認してください。');
  $return = parkLedgerReturn($input, $unit);
  if (isset($return['back']['id'])) findPark($db, $unit, $return['back']['id']);
  $filters = array_intersect_key($input, array_flip(WORK_FILTERS)) + array_fill_keys(WORK_FILTERS, '');
  $view['department'] = $access[$unit]['name'];
  $view['departments'] = array_column($access, 'name', 'id');
  $view['departmentId'] = $unit;
  $view['role'] = $access[$unit]['role'];
  $view['input'] = $input;
  $view += $return;
  $view['summary'] = workReport($db, $unit, $filters, null, false);
  $view['error'] = $view['summary']['error'] ?? null;
}

// IIS のクエリ長に収めるため、復帰用の検索語だけを URL 安全な Base64 にする。
function workReturnParams(array $params, string $key): array
{
  if (($params[$key] ?? '') !== '') {
    $params[$key . '64'] = rtrim(strtr(base64_encode($params[$key]), '+/', '-_'), '=');
    unset($params[$key]);
  }
  return $params;
}

function workRestoreParams(array $params, string $key): array
{
  $encoded = $key . '64';
  if (isset($params[$encoded])) {
    $text = base64_decode(strtr($params[$encoded], '-_', '+/'), true);
    if (isset($params[$key]) || $text === false || !mb_check_encoding($text, 'UTF-8')) {
      throw new HttpError(422, '日誌の復帰条件を確認してください。');
    }
    $params[$key] = $text;
    unset($params[$encoded]);
  }
  return $params;
}

function workReturnQuery(array $filters): string
{
  return http_build_query(workReturnParams($filters, 'content'), '', '&', PHP_QUERY_RFC3986);
}

function workReturnFilters(string $query): array
{
  parse_str($query, $filters);
  return workRestoreParams(array_filter($filters, 'is_string'), 'content');
}

function workSummaryReturn(array $scope, array $parsed): string
{
  $filters = array_intersect_key($parsed, array_flip(WORK_FILTERS));
  $filters = array_filter($filters, static fn($value) => $value !== '');
  $query = ['page' => 'work-summary'] + array_filter($scope, static fn($value) => $value !== '' && $value !== null) + $filters;
  return '/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function workHistory(PDO $db, ?array $park, int $department, array $input, string $role): array
{
  $export = $_SERVER['REQUEST_METHOD'] === 'POST';
  $allowed = ['page', 'department_id', 'id', 'q', 'layout', 'closed', 'scroll', 'summary', ...WORK_FILTERS];
  if ($export) array_push($allowed, 'csrf', 'csv');
  if (array_diff(array_keys($input), $allowed)) throw new HttpError(422, '日誌の検索条件を確認してください。');
  $filters = array_intersect_key($input, array_flip(WORK_FILTERS)) + array_fill_keys(WORK_FILTERS, '');
  if (!$export) {
    return workReport($db, $department, $filters, $role === 'staff' ? currentUser($db)['id'] : null, false);
  }
  $format = $input['csv'] ?? '';
  if (!in_array($format, ['detail', 'summary'], true)) throw new HttpError(422, 'CSVの種類を選択してください。');
  // 画面表示時の権限は流用しない。監査確定後までヘッダーも本文も送らない。
  $report = transaction($db, function () use ($db, $department, $park, $filters, $format) {
    $user = currentUser($db)['id'];
    if ((domainAccess($db, $user, 'park', 'work_log')[$department]['role'] ?? null) !== 'staff') {
      throw new HttpError(403, '日誌を出力する権限がありません。');
    }
    if ($park !== null) findPark($db, $department, $park['id']);
    $report = workReport($db, $department, $filters, null, true);
    audit($db, $user, 'work_log.export', $department, [
      'domain' => 'park', 'department_id' => $department, 'purpose' => '作業実績の照合', 'format' => $format,
      'filters' => array_diff_key($filters, ['content' => true]), 'content_filter' => $filters['content'] !== '',
      'count' => count($report['rows']), 'output_rows' => count($report[$format === 'detail' ? 'rows' : 'groups']),
    ]);
    return $report;
  });
  sendWorkCsv($report, $format);
}

function workPeriod(array $filters): array
{
  $from = equipmentDate($filters, 'from', '開始日');
  $to = equipmentDate($filters, 'to', '終了日');
  if ($from && $to && $from > $to) throw new HttpError(422, '終了日は開始日以降にしてください。', 'to');
  $year = $filters['year'];
  if ($year !== '') {
    if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') {
      throw new HttpError(422, '年度は1000～9998の西暦で入力してください。', 'year');
    }
    $from = max($from, $year . '-04-01');
    $to = min($to ?? '9999-12-31', ((int) $year + 1) . '-03-31');
  }
  return [$from, $to];
}

const WORK_REPORT_SCOPE = " FROM work_logs l JOIN facilities f ON f.id=l.facility_id
    LEFT JOIN equipments e ON e.id=l.equipment_id AND e.facility_id=f.id
    WHERE f.department_id=:department AND f.domain='park'
      AND (l.equipment_id IS NULL OR (CAST(:equipment AS INTEGER)=1 AND e.id IS NOT NULL))";

// 年度の概況では履歴・候補・本文を取得しない。1人当たりの時間を人数分だけ加算する。
function workAnnualTotals(PDO $db, int $department, string $from, string $to): array
{
  $query = $db->prepare('SELECT count(*) AS jobs, count(*) - count(l.duration_minutes) AS missing,
    coalesce(sum(l.duration_minutes * (SELECT count(*) FROM work_log_workers WHERE work_log_id=l.id)), 0) AS minutes'
    . WORK_REPORT_SCOPE . " AND l.record_status='active' AND l.work_on BETWEEN :start AND :end");
  $query->execute(['department' => $department, 'equipment' => (int) featureEnabled($db, $department, 'park', 'equipment'),
    'start' => $from, 'end' => $to]);
  return $query->fetch();
}

function workReport(PDO $db, int $department, array $filters, ?int $editor, bool $export): array
{
  $equipment = featureEnabled($db, $department, 'park', 'equipment');
  // 候補も当時名を使う。現所管の履歴からのみ取得し、入力用マスタの改名や停止で消さない。
  $scope = WORK_REPORT_SCOPE;
  $params = ['department' => $department, 'equipment' => (int) $equipment];
  $choices = ['facility_id' => [], 'work_type_id' => [], 'person_id' => [], 'status' => WORK_STATUSES];
  $parks = $db->prepare("SELECT id, name, management_no FROM facilities WHERE department_id=? AND domain='park' ORDER BY search_name, id");
  $parks->execute([$department]);
  foreach ($parks as $park) {
    $choices['facility_id'][$park['id']] = $park['name'] . '（台帳ID ' . $park['id']
      . ($park['management_no'] === '' ? '' : ' ／ ' . $park['management_no']) . '）';
  }
  $candidates = $db->prepare("WITH visible AS (SELECT l.id, l.facility_id, l.work_type_id, l.work_type_name $scope),
    previous AS (SELECT h.snapshot AS data FROM visible v JOIN work_log_versions h ON h.work_log_id=v.id
      WHERE json_extract(h.snapshot,'$.facility_id')=v.facility_id
        AND (json_extract(h.snapshot,'$.equipment_id') IS NULL OR CAST(:equipment AS INTEGER)=1))
    SELECT 'person_id' AS field, w.person_id AS id, w.person_name AS name
      FROM visible v JOIN work_log_workers w ON w.work_log_id=v.id
    UNION SELECT 'work_type_id', work_type_id, work_type_name FROM visible
    UNION SELECT 'person_id', CAST(w.key AS INTEGER), w.value FROM previous, json_each(data,'$.workers') w
    UNION SELECT 'work_type_id', json_extract(data,'$.work_type_id'), json_extract(data,'$.work_type_name')
      FROM previous ORDER BY name, id");
  $candidates->execute($params);
  foreach ($candidates as $candidate) {
    $field = $candidate['field'];
    $id = $candidate['id'];
    $label = $candidate['name'] . '（ID ' . $id . '）';
    $choices[$field][$id] = isset($choices[$field][$id]) ? $choices[$field][$id] . ' ／ ' . $label : $label;
  }
  foreach ($choices as $field => $items) {
    if ($filters[$field] !== '' && !isset($items[$filters[$field]])) throw new HttpError(404, '対象が見つかりません。');
  }
  try {
    [$from, $to] = workPeriod($filters);
    $content = textField($filters, 'content', '作業内容', 100, false);
  } catch (HttpError $error) {
    if ($export) throw $error;
    http_response_code($error->status);
    return compact('choices', 'filters', 'error');
  }

  // 作業員との結合で件数を増やさない。明細を1行ずつ集計しCSVでも同じ値を使う。
  $query = $db->prepare("SELECT l.*,
      (SELECT json_group_object(person_id, person_name) FROM work_log_workers WHERE work_log_id=l.id) AS workers
    $scope AND (:start IS NULL OR l.work_on>=:start) AND (:end IS NULL OR l.work_on<=:end)
      AND (:park='' OR l.facility_id=:park) AND (:type='' OR l.work_type_id=:type)
      AND (:status='' OR l.status=:status) AND instr(l.content,:content)>0
      AND (:person='' OR EXISTS (SELECT 1 FROM work_log_workers WHERE work_log_id=l.id AND person_id=:person))
    ORDER BY l.work_on DESC, l.id DESC");
  $query->execute($params + [
    'start' => $from, 'end' => $to, 'content' => $content, 'park' => $filters['facility_id'],
    'type' => $filters['work_type_id'], 'status' => $filters['status'], 'person' => $filters['person_id'],
  ]);
  $rows = $cancelled = $groups = $versions = $grants = [];
  $minutes = $missing = 0;
  $previous = $db->prepare("SELECT snapshot FROM work_log_versions WHERE work_log_id=? ORDER BY version DESC");
  foreach ($query as $row) {
    $row['workers'] = json_decode($row['workers'], true, 8, JSON_THROW_ON_ERROR);
    $id = $row['id'];
    $row['classification'] = json_decode($row['classification'], true, 5, JSON_THROW_ON_ERROR);
    if (!$export && $row['version'] > 1) {
      $previous->execute([$id]);
      foreach ($previous as $record) {
        $old = json_decode($record['snapshot'], true, 8, JSON_THROW_ON_ERROR);
        if ($old['facility_id'] === $row['facility_id'] && (!$old['equipment_id'] || $equipment)) {
          $versions[$id][] = $old;
        }
      }
    }
    if ($row['record_status'] !== 'active') {
      if (!$export) $cancelled[] = $row;
      continue;
    }
    if ($editor !== null) {
      $row['correct'] = $grants[$row['facility_id']][workYear($row['work_on'])] ??=
        workCanCorrect($db, $editor, $department, $row['facility_id'], $row['work_on']);
    }
    $row['people'] = $filters['person_id'] === '' ? count($row['workers']) : 1;
    $duration = $row['duration_minutes'];
    $row['minutes'] = $duration === null ? null : $duration * $row['people'];
    $rows[] = $row;
    $type = $row['work_type_id'];
    $groups[$type] ??= ['name' => $row['work_type_name'], 'count' => 0, 'minutes' => 0, 'missing' => 0];
    ++$groups[$type]['count'];
    if ($duration === null) {
      ++$groups[$type]['missing'];
      ++$missing;
    } else {
      $groups[$type]['minutes'] += $row['minutes'];
      $minutes += $row['minutes'];
    }
  }
  return compact('choices', 'filters', 'rows', 'groups', 'minutes', 'missing', 'cancelled', 'versions', 'equipment');
}

function workWorkerNames(array $workers): string
{
  $names = [];
  foreach ($workers as $id => $name) $names[] = $name . '（ID ' . $id . '）';
  return implode(' ／ ', $names);
}

function workCsvCell(string|int|null $value): string|int|null
{
  // 文字列のみを安全化する。先頭の引用符自体と予約語も可逆に保護する。
  if (is_string($value) && ($value === '__CLEAR__' || preg_match("/\\A[\\p{Z}\\p{Cf}]*[=+@'\\-\\t\\r\\n＝＋＠－]/u", $value))) {
    return "'" . $value;
  }
  return $value;
}

function sendWorkCsv(array $report, string $format): never
{
  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="work-' . $format . '.csv"');
  $out = fopen('php://output', 'wb');
  fwrite($out, "\xEF\xBB\xBF");
  $write = static function (array $cells) use ($out): void {
    fputcsv($out, array_map('workCsvCell', $cells), ',', '"', '', "\r\n");
  };
  if ($format === 'detail') {
    $equipment = $report['equipment'];
    $write(['日誌ID', '版', '作業日', '公園ID', '公園名', '当時の所管',
      ...($equipment ? ['設備ID', '設備名', '設備種別'] : []),
      '作業種別ID', '作業種別', '作業員', '集計人数', '一人当たり分数', '延べ時間（人・分）', '作業状態', '作業内容', '公園種別', '地域', '管理区分', '当時情報の根拠']);
    foreach ($report['rows'] as $row) {
      $write([$row['id'], $row['version'], $row['work_on'], $row['facility_id'], $row['facility_name'],
        $row['department_name'], ...($equipment ? [$row['equipment_id'], $row['equipment_name'], $row['equipment_type_name']] : []),
        $row['work_type_id'], $row['work_type_name'], workWorkerNames($row['workers']), $row['people'],
        $row['duration_minutes'], $row['minutes'], WORK_STATUSES[$row['status']], $row['content'],
        $row['classification']['type_name'] ?? null, $row['classification']['area_name'] ?? null,
        $row['classification']['management_name'] ?? null, WORK_SOURCES[$row['snapshot_source']]]);
    }
  } else {
    $write(['作業種別ID', '作業種別', '作業件数', '延べ時間（人・分）', '時間未入力件数']);
    foreach ($report['groups'] as $id => $group) {
      $write([$id, $group['name'], $group['count'], $group['minutes'], $group['missing']]);
    }
  }
  fclose($out);
  exit;
}
