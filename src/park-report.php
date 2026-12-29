<?php
declare(strict_types=1);

function parkReportAllowed(PDO $db, int $user, int $unit, string $role): bool
{
  if ($role === 'staff') return true;
  if ($role !== 'viewer') return false;
  $query = $db->prepare('SELECT allowed FROM park_report_grants WHERE user_id=? AND department_id=?');
  $query->execute([$user, $unit]);
  return (bool) $query->fetchColumn();
}

function parkReportState(PDO $db, int $user, array $input): array
{
  $unit = positiveId($input['department_id'] ?? '');
  $access = parkAccess($db, $user);
  $department = $access[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  if (($input['domain'] ?? 'park') !== 'park' || !parkReportAllowed($db, $user, $unit, $department['role'])) {
    throw new HttpError(403, 'この所管の公園台帳を出力できません。');
  }
  $choices = ledgerChoices($db, 'park', $access, $unit);
  foreach (LEDGER_CLASSES as $key => $column) $options[$key] = $choices[$column];
  $filters = ledgerFilters($input, 'back_');
  $q = textField($input, 'q', '検索語', 100, false);
  $parks = listParks($db, $user, 'park', $unit, $q, $filters, $options);
  $labels = PARK_CSV_KEYS + LEDGER_ATTRIBUTES + ['department' => '所管'];
  foreach (PARK_CLASSIFICATIONS as $key => [, $label]) $labels[$key . '_name'] = $label;

  // 台帳詳細と同様に無効化済みの項目も過去の値を参照できる。設備の項目は含めない。
  $history = $db->prepare("SELECT DISTINCT v.field_id FROM custom_field_values v
    JOIN facilities f ON f.id=v.facility_id WHERE f.domain='park' AND f.department_id=?");
  $history->execute([$unit]);
  $retained = array_fill_keys($history->fetchAll(PDO::FETCH_COLUMN), true);
  $definitions = [];
  $query = $db->query("SELECT id,label,is_active,target_type_id,data_type,value_state_mode
    FROM custom_field_definitions WHERE domain='park' AND target_entity='facility' ORDER BY sort_order,id");
  foreach ($query as $field) {
    if ($field['target_type_id'] !== null && !isset($choices['type_master_id'][$field['target_type_id']])
      && !isset($retained[$field['id']])) continue;
    $key = 'field_' . $field['id'];
    $definitions[$key] = $field;
    $labels[$key] = $field['label'];
  }
  $query = $db->prepare('SELECT columns_json,revision FROM park_report_columns WHERE user_id=? AND department_id=?');
  $query->execute([$user, $unit]);
  $saved = $query->fetch();
  $columns = $saved ? json_decode($saved['columns_json'], true, flags: JSON_THROW_ON_ERROR)
    : ['management_no' => '管理番号', 'name' => '公園名'];
  $revision = $saved['revision'] ?? '';
  return compact('unit', 'department', 'parks', 'filters', 'q', 'labels', 'definitions', 'columns', 'revision')
    + parkLedgerReturn($input, $unit);
}

function parkReportColumns(array $state, array $input): array
{
  $ordered = [];
  foreach ($input as $field => $number) {
    if (!str_starts_with((string) $field, 'order_') || $number === '') continue;
    $key = substr($field, 6);
    if (!isset($state['labels'][$key])) throw new HttpError(403, '指定した列は出力できません。');
    if (!preg_match('/\A[1-9][0-9]{0,5}\z/', $number) || isset($ordered[$number])) {
      throw new HttpError(422, '列順には重複しない正の整数を指定してください。');
    }
    $ordered[$number] = $key;
  }
  if (!$ordered) throw new HttpError(422, '出力する列に列順を指定してください。');
  ksort($ordered, SORT_NUMERIC);
  $columns = [];
  foreach ($ordered as $key) {
    $columns[$key] = textField($input, 'heading_' . $key, '出力列名');
  }
  return $columns;
}

function parkReportRows(array $parks, array $input): array
{
  $selected = [];
  foreach ($input as $field => $value) {
    if (!str_starts_with((string) $field, 'row_')) continue;
    $selected[positiveId(substr($field, 4))] = true;
  }
  $available = array_column($parks, null, 'id');
  if (array_diff_key($selected, $available)) throw new HttpError(403, '一覧にない公園は出力できません。');
  if ($selected && ($input['scope'] ?? '') === 'all') {
    throw new HttpError(422, '選択した公園があります。「下で選んだ公園のみ」を選ぶか、選択を解除してください。');
  }
  $rows = match ($input['scope'] ?? '') {
    'all' => $available,
    'selected' => array_intersect_key($available, $selected),
    default => throw new HttpError(422, '出力範囲を選択してください。'),
  };
  if (!$rows) throw new HttpError(422, '出力対象の公園がありません。');
  return $rows;
}

function parkReportText(string $value, bool $extended = false): string
{
  if ($extended && in_array($value, ['不明', 'なし'], true)) return "'" . $value;
  return workCsvCell($value);
}

function parkReportValue(array $field, ?array $value): string
{
  if (!$value) return '';
  if ($value['value_state'] === 'unknown') return '不明';
  if ($value['value_state'] === 'none') return 'なし';
  $raw = $value['option_id'] === null ? $value['value_raw']
    : $value['option_label'] . '（選択肢ID ' . $value['option_id'] . '）';
  if (in_array($field['data_type'], ['integer', 'number'], true) && preg_match('/\A-[0-9]+(?:\.[0-9]+)?\z/', $raw)) {
    return $raw;
  }
  return parkReportText($raw, $field['value_state_mode'] === 'extended');
}

function parkReportFile(PDO $db, array $state, array $rows, array $columns)
{
  $file = fopen('php://temp', 'w+b');
  $write = static function (array $cells) use ($file): void {
    if (fputcsv($file, $cells, ',', '"', '', "\r\n") === false) throw new RuntimeException('CSV 作成に失敗しました。');
  };
  $write(array_map('parkReportText', array_values($columns)));
  $values = $db->prepare('SELECT v.field_id,v.value_state,v.value_raw,v.option_id,o.label AS option_label
    FROM custom_field_values v LEFT JOIN custom_field_options o ON o.field_id=v.field_id AND o.id=v.option_id
    WHERE v.facility_id=?');
  foreach ($rows as $id => $_) {
    $park = findPark($db, $state['unit'], $id);
    $park['status'] = LEDGER_STATUSES[$park['status']];
    $park['daily'] = $park['daily'] ? '対象' : '対象外';
    $values->execute([$id]);
    $custom = array_column($values->fetchAll(), null, 'field_id');
    $cells = [];
    foreach ($columns as $key => $heading) {
      $field = $state['definitions'][$key] ?? null;
      $cells[] = $field ? parkReportValue($field, $custom[$field['id']] ?? null)
        : parkReportText((string) $park[$key]);
    }
    $write($cells);
  }
  rewind($file);
  return $file;
}

function parkReportPage(PDO $db, int $user, array $input, array &$view): void
{
  $report = parkReportState($db, $user, $input);
  $view['report'] = $report;
  if (!isset($input['saved'])) return;

  // 再読込や別タブで選択が復元できなくても、全件出力へ切り替えない。
  $view['input'] = ['scope' => 'selected', 'revision' => $report['revision']];
  $saved = $_SESSION['parkReportSaved'] ?? null;
  if (!$saved || $saved['key'] !== $input['saved'] || $saved['unit'] !== $report['unit'] || $saved['user'] !== $user) return;
  unset($_SESSION['parkReportSaved']);
  $view['reportSaved'] = true;
  $view['input']['scope'] = $saved['scope'];
  $view['input']['purpose'] = $saved['purpose'];
  foreach ($report['parks'] as $park) {
    $key = 'row_' . $park['id'];
    if (isset($saved['rows'][$key])) $view['input'][$key] = '1';
  }
}

function parkReportPost(PDO $db, array $input, array &$view): never
{
  $file = transaction($db, function () use ($db, $input, &$view) {
    $user = currentUser($db, true)['id'];
    $state = parkReportState($db, $user, $input);
    $view['report'] = $state;
    $view['input'] = $input;
    $unit = $state['unit'];
    $columns = parkReportColumns($state, $input);
    $details = ['domain' => 'park', 'department_id' => $unit, 'columns' => array_keys($columns)];
    if (($input['action'] ?? '') === 'save') {
      if (($input['revision'] ?? null) !== $state['revision']) {
        throw new HttpError(409, '列設定が変わりました。画面を開き直してください。');
      }
      $save = $db->prepare('INSERT INTO park_report_columns(user_id,department_id,columns_json,revision) VALUES (?,?,?,?)
        ON CONFLICT(user_id,department_id) DO UPDATE SET columns_json=excluded.columns_json, revision=excluded.revision');
      $save->execute([$user, $unit, json_encode($columns, JSON_THROW_ON_ERROR), newKey()]);
      if ($save->rowCount() !== 1) throw new RuntimeException('列設定を保存できませんでした。');
      audit($db, $user, 'park.report_columns', $unit, $details);
      return null;
    }
    if (($input['action'] ?? '') !== 'export') throw new HttpError(422, '操作を選び直してください。');
    $purpose = textField($input, 'purpose', '出力目的');
    $rows = parkReportRows($state['parks'], $input);
    $file = parkReportFile($db, $state, $rows, $columns);
    audit($db, $user, 'park.report_export', $unit, $details + [
      'scope' => $input['scope'], 'count' => count($rows), 'purpose' => $purpose, 'ids' => array_keys($rows),
    ]);
    return $file;
  });
  if ($file === null) {
    $rows = [];
    foreach ($input as $key => $_) {
      if (str_starts_with((string) $key, 'row_')) $rows[$key] = true;
    }
    $saved = newKey();
    $_SESSION['parkReportSaved'] = [
      'key' => $saved, 'unit' => $view['report']['unit'], 'user' => $view['user']['id'],
      'scope' => !$rows && ($input['scope'] ?? '') === 'all' ? 'all' : 'selected',
      'rows' => $rows, 'purpose' => $input['purpose'] ?? '',
    ];
    redirectTo('park-report' . ledgerSuffix($view['report']['back'] + ['saved' => $saved]));
  }
  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="parks.csv"');
  fpassthru($file);
  fclose($file);
  exit;
}
