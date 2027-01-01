<?php
declare(strict_types=1);

// 領域はルートから決め、SQL のテーブル名はこの対応表に限定する。
const REPORT_TABLES = ['park' => 'park_report', 'facility' => 'facility_report'];

function ledgerReportAllowed(PDO $db, int $user, int $unit, string $role, string $domain): bool
{
  if ($role === 'staff') return true;
  if ($role !== 'viewer') return false;
  $table = REPORT_TABLES[$domain];
  $query = $db->prepare("SELECT allowed FROM {$table}_grants WHERE user_id=? AND department_id=?");
  $query->execute([$user, $unit]);
  return (bool) $query->fetchColumn();
}

function ledgerReportState(PDO $db, int $user, array $input, string $domain): array
{
  $unit = positiveId($input['department_id'] ?? '');
  $access = domainAccess($db, $user, $domain);
  $department = $access[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  if (($input['domain'] ?? $domain) !== $domain || !ledgerReportAllowed($db, $user, $unit, $department['role'], $domain)) {
    throw new HttpError(403, 'この所管の' . DOMAIN_NAMES[$domain] . '台帳を出力できません。');
  }
  $choices = ledgerChoices($db, $domain, $access, $unit);
  foreach (LEDGER_CLASSES as $key => $column) $options[$key] = $choices[$column];
  $filters = ledgerFilters($input, 'back_');
  $q = textField($input, 'q', '検索語', 100, false);
  $parks = listParks($db, $user, $domain, $unit, $q, $filters, $options);
  $labels = ['name' => DOMAIN_NAMES[$domain] . '名'] + PARK_CSV_KEYS + LEDGER_ATTRIBUTES + ['department' => '所管'];
  foreach (PARK_CLASSIFICATIONS as $key => [, $label]) {
    $labels[$key . '_name'] = $key === 'type_master_id' ? DOMAIN_NAMES[$domain] . '種別' : $label;
  }

  // 無効化済みの項目も過去の値を参照できる。設備の項目は含めない。
  $history = $db->prepare("SELECT DISTINCT v.field_id FROM custom_field_values v
    JOIN facilities f ON f.id=v.facility_id WHERE f.domain=? AND f.department_id=?");
  $history->execute([$domain, $unit]);
  $retained = array_fill_keys($history->fetchAll(PDO::FETCH_COLUMN), true);
  $definitions = [];
  $query = $db->prepare("SELECT id,label,is_active,target_type_id,data_type,value_state_mode
    FROM custom_field_definitions WHERE domain=? AND target_entity='facility' ORDER BY sort_order,id");
  $query->execute([$domain]);
  foreach ($query as $field) {
    if ($field['target_type_id'] !== null && !isset($choices['type_master_id'][$field['target_type_id']])
      && !isset($retained[$field['id']])) continue;
    $key = 'field_' . $field['id'];
    $definitions[$key] = $field;
    $labels[$key] = $field['label'];
  }
  $table = REPORT_TABLES[$domain];
  $query = $db->prepare("SELECT columns_json,revision FROM {$table}_columns WHERE user_id=? AND department_id=?");
  $query->execute([$user, $unit]);
  $saved = $query->fetch();
  $columns = $saved ? json_decode($saved['columns_json'], true, flags: JSON_THROW_ON_ERROR)
    : ['management_no' => '管理番号', 'name' => $labels['name']];
  $revision = $saved['revision'] ?? '';
  return compact('domain', 'unit', 'department', 'parks', 'filters', 'q', 'labels', 'definitions', 'columns', 'revision')
    + parkLedgerReturn($input, $unit, $domain);
}

function ledgerReportColumns(array $state, array $input): array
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

function ledgerReportRows(array $parks, array $input, string $label): array
{
  $selected = [];
  foreach ($input as $field => $value) {
    if (!str_starts_with((string) $field, 'row_')) continue;
    $selected[positiveId(substr($field, 4))] = true;
  }
  $available = array_column($parks, null, 'id');
  if (array_diff_key($selected, $available)) {
    throw new HttpError(403, "一覧にない{$label}が選ばれています。現在の一覧で対象を確認し直してください。", 'report-scope');
  }
  // 列だけの保存では行選択を必須にしない。選択済みの行は保存前にも照合する。
  if (($input['action'] ?? '') === 'save') return $selected;
  if ($selected && ($input['scope'] ?? '') === 'all') {
    throw new HttpError(422, "選択した{$label}があります。「下で選んだ{$label}のみ」を選ぶか、選択を解除してください。");
  }
  $rows = match ($input['scope'] ?? '') {
    'all' => $available,
    'selected' => array_intersect_key($available, $selected),
    default => throw new HttpError(422, '出力範囲を選択してください。'),
  };
  if (!$rows) throw new HttpError(422, "出力対象の{$label}がありません。");
  return $rows;
}

function parkReportText(string $value, bool $extended = false): string
{
  if ($extended && in_array($value, ['不明', 'なし'], true)) return "'" . $value;
  return workCsvCell($value);
}

function ledgerReportValue(array $field, ?array $value): string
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

function writeReportRow($file, array $cells): void
{
  // 一時ファイルの容量不足による短い書き込みも、成功として監査しない。
  $line = fopen('php://memory', 'w+b');
  try {
    if (fputcsv($line, $cells, ',', '"', '', "\r\n") === false || !rewind($line)) {
      throw new RuntimeException('CSV 作成に失敗しました。');
    }
    $bytes = stream_get_contents($line);
    if ($bytes === false || fwrite($file, $bytes) !== strlen($bytes)) {
      throw new RuntimeException('CSV 書き込みに失敗しました。');
    }
  } finally {
    fclose($line);
  }
}

function writeLedgerReport(PDO $db, $file, array $state, array $rows, array $columns): void
{
  writeReportRow($file, array_map('parkReportText', array_values($columns)));
  // 一覧にない属性と、選択した追加項目だけを同じ読取時点で補う。
  $extra = $db->prepare('SELECT version,reading,alias,area_sqm,installed_on,note FROM facilities
    WHERE domain=? AND department_id=? AND id=?');
  $fields = array_intersect_key($state['definitions'], $columns);
  $values = $db->prepare('SELECT v.field_id,v.value_state,v.value_raw,v.option_id,o.label AS option_label
    FROM custom_field_values v LEFT JOIN custom_field_options o ON o.field_id=v.field_id AND o.id=v.option_id
    WHERE v.facility_id=? AND v.field_id IN (SELECT value FROM json_each(?))');
  $ids = json_encode(array_column($fields, 'id'), JSON_THROW_ON_ERROR);
  foreach ($rows as $id => $park) {
    if (array_diff_key($columns, $park, $fields)) {
      $extra->execute([$state['domain'], $state['unit'], $id]);
      $park += $extra->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
    }
    $park['status'] = LEDGER_STATUSES[$park['status']];
    $park['daily'] = $park['daily'] ? '対象' : '対象外';
    if ($fields) {
      $values->execute([$id, $ids]);
      $custom = array_column($values->fetchAll(), null, 'field_id');
    }
    $cells = [];
    foreach ($columns as $key => $heading) {
      $field = $fields[$key] ?? null;
      $cells[] = $field ? ledgerReportValue($field, $custom[$field['id']] ?? null)
        : parkReportText((string) $park[$key]);
    }
    writeReportRow($file, $cells);
  }
  if (!fflush($file) || !rewind($file)) throw new RuntimeException('CSV 作成に失敗しました。');
}

function ledgerReportPage(PDO $db, int $user, array $input, array &$view, string $domain): void
{
  $report = ledgerReportState($db, $user, $input, $domain);
  $view['report'] = $report;
  if (!isset($input['saved'])) return;

  // 再読込や別タブで選択が復元できなくても、全件出力へ切り替えない。
  $view['input'] = ['scope' => 'selected', 'revision' => $report['revision']];
  $saved = $_SESSION['ledgerReportSaved'][$domain] ?? null;
  if (!$saved || $saved['key'] !== $input['saved'] || $saved['unit'] !== $report['unit'] || $saved['user'] !== $user) return;
  unset($_SESSION['ledgerReportSaved'][$domain]);
  $view['reportSaved'] = true;
  $view['input']['scope'] = $saved['scope'];
  $view['input']['purpose'] = $saved['purpose'];
  foreach ($report['parks'] as $park) {
    $key = 'row_' . $park['id'];
    if (isset($saved['rows'][$park['id']])) $view['input'][$key] = '1';
  }
}

function exportLedgerReport(PDO $db, array $input, array &$view, string $domain): never
{
  $file = fopen('php://temp', 'w+b');
  if (!$file) throw new RuntimeException('CSV 作成に失敗しました。');
  try {
    $db->beginTransaction();
    try {
      $user = currentUser($db)['id'];
      $state = ledgerReportState($db, $user, $input, $domain);
      $view['report'] = $state;
      $view['input'] = $input;
      $columns = ledgerReportColumns($state, $input);
      $rows = ledgerReportRows($state['parks'], $input, DOMAIN_NAMES[$domain]);
      $purpose = textField($input, 'purpose', '出力目的');
      // ここから先の失敗時に、旧所管の一覧をエラー画面へ戻さない。
      unset($view['report']);
      writeLedgerReport($db, $file, $state, $rows, $columns);
    } finally {
      $db->rollBack();
    }

    // 読取終了後に権限や所管が変わり得る。生成済みの全対象と列を再認可してから監査する。
    transaction($db, function () use ($db, $user, $domain, $input, $columns, $rows, $purpose) {
      if (currentUser($db, true)['id'] !== $user) throw new HttpError(403, '職員を確認してください。');
      $current = ledgerReportState($db, $user, $input, $domain);
      ledgerReportColumns($current, $input);
      if (array_diff_key($rows, array_column($current['parks'], null, 'id'))) {
        throw new HttpError(409, '出力対象が変わりました。一覧を確認し直してください。');
      }
      $unit = $current['unit'];
      audit($db, $user, $domain . '.report_export', $unit, [
        'domain' => $domain, 'department_id' => $unit, 'columns' => array_keys($columns),
        'scope' => $input['scope'], 'count' => count($rows), 'purpose' => $purpose, 'ids' => array_keys($rows),
      ]);
    });
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . LEDGERS[$domain] . '.csv"');
    fpassthru($file);
  } catch (Throwable $error) {
    if (isset($purpose) && (!($error instanceof HttpError) || in_array($error->status, [409, 503], true))) {
      // 生成中の所管変更や書込待ちの後も、入力は現在の権限で見える一覧にだけ戻す。
      $db->beginTransaction();
      try {
        $view['report'] = ledgerReportState($db, currentUser($db)['id'], $input, $domain);
      } finally {
        $db->rollBack();
      }
    }
    throw $error;
  } finally {
    fclose($file);
  }
  exit;
}

function ledgerReportPost(PDO $db, array $input, array &$view, string $domain): never
{
  if (($input['action'] ?? '') === 'export') exportLedgerReport($db, $input, $view, $domain);
  $rows = transaction($db, function () use ($db, $input, &$view, $domain) {
    $user = currentUser($db, true)['id'];
    $state = ledgerReportState($db, $user, $input, $domain);
    $view['report'] = $state;
    $view['input'] = $input;
    $unit = $state['unit'];
    $columns = ledgerReportColumns($state, $input);
    $rows = ledgerReportRows($state['parks'], $input, DOMAIN_NAMES[$domain]);
    if (($input['action'] ?? '') !== 'save') throw new HttpError(422, '操作を選び直してください。');
    if (($input['revision'] ?? null) !== $state['revision']) {
      throw new HttpError(409, '列設定が変わりました。画面を開き直してください。');
    }
    $table = REPORT_TABLES[$domain];
    $save = $db->prepare("INSERT INTO {$table}_columns(user_id,department_id,columns_json,revision) VALUES (?,?,?,?)
      ON CONFLICT(user_id,department_id) DO UPDATE SET columns_json=excluded.columns_json, revision=excluded.revision");
    $save->execute([$user, $unit, json_encode($columns, JSON_THROW_ON_ERROR), newKey()]);
    if ($save->rowCount() !== 1) throw new RuntimeException('列設定を保存できませんでした。');
    audit($db, $user, $domain . '.report_columns', $unit, [
      'domain' => $domain, 'department_id' => $unit, 'columns' => array_keys($columns),
    ]);
    return $rows;
  });
  $saved = newKey();
  $_SESSION['ledgerReportSaved'][$domain] = [
    'key' => $saved, 'unit' => $view['report']['unit'], 'user' => $view['user']['id'],
    'scope' => !$rows && ($input['scope'] ?? '') === 'all' ? 'all' : 'selected',
    'rows' => $rows, 'purpose' => $input['purpose'] ?? '',
  ];
  redirectTo($domain . '-report' . ledgerSuffix($view['report']['back'] + ['saved' => $saved]));
}
