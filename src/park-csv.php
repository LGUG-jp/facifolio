<?php
declare(strict_types=1);

const PARK_CSV_KEYS = ['id' => '台帳ID', 'version' => '出力時の版', 'management_no' => '管理番号', 'name' => '公園名'];

const IMPORT_TABLES = ['park' => 'park_import', 'facility' => 'facility_import'];

const UPDATE_TABLES = ['park' => 'park_csv', 'facility' => 'facility_csv'];

function ledgerUpdateKeys(string $domain): array
{
  return ['name' => DOMAIN_NAMES[$domain] . '名'] + PARK_CSV_KEYS;
}

function ledgerCsvGrant(PDO $db, int $user, int $unit, bool $create, string $domain): ?string
{
  $table = $create ? IMPORT_TABLES[$domain] . '_grants' : UPDATE_TABLES[$domain] . '_grants';
  $query = $db->prepare("SELECT revision FROM $table WHERE user_id=? AND department_id=? AND allowed=1");
  $query->execute([$user, $unit]);
  return $query->fetchColumn() ?: null;
}

function ledgerCsvAccess(PDO $db, int $user, int $unit, bool $create, string $domain): array
{
  $department = domainAccess($db, $user, $domain)[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  $grant = ledgerCsvGrant($db, $user, $unit, $create, $domain);
  if ($department['role'] !== 'staff' || !$grant) {
    $operation = $create ? '新規登録' : '更新';
    throw new HttpError(403, 'この部署の' . DOMAIN_NAMES[$domain] . "をCSVで{$operation}する権限がありません。");
  }
  return $department + ['revision' => $grant];
}

// 引用符内の改行を行の区切りと誤認せず、該当セルの入力エラーとして示す。
function parkCsvRecords(string $csv): array
{
  $records = [];
  $start = $offset = 0;
  $quoted = false;
  while (($end = strpos($csv, "\n", $offset)) !== false) {
    if (substr_count($csv, '"', $offset, $end - $offset) % 2) $quoted = !$quoted;
    $offset = $end + 1;
    if ($quoted) continue;
    $records[] = substr($csv, $start, $end - $start);
    $start = $offset;
    if (count($records) > 51) break;
  }
  if ($start < strlen($csv)) $records[] = substr($csv, $start);
  return $records ?: [''];
}

function parkCsvLine(string $line, int $number): array
{
  $offset = 0;
  $cells = [];
  do {
    if (count($cells) >= 50 || !preg_match('/\G(?:"(?:[^"]++|"")*+"|[^",]*+)(?:,|\z)/', $line, $match, 0, $offset)) {
      $column = count($cells) + 1;
      throw new HttpError(422, "{$number}行目の{$column}列目を確認してください。セル内の改行は使えません。引用符を閉じ、50列以内にしてください。", 'csv');
    }
    $offset += strlen($match[0]);
    $more = str_ends_with($match[0], ',');
    $cell = $more ? substr($match[0], 0, -1) : $match[0];
    $cells[] = str_starts_with($cell, '"') ? str_replace('""', '"', substr($cell, 1, -1)) : $cell;
  } while ($more);
  return $cells;
}

function parkCsvHeaders(string $line): array
{
  $headers = parkCsvLine($line, 1);
  if (count(array_unique($headers)) !== count($headers)) {
    throw new HttpError(422, '見出しが重複しています。', 'csv');
  }
  foreach ($headers as $label) {
    if ($label === '' || $label !== mb_trim($label) || mb_strlen($label) > 100 || preg_match('/\p{Cc}/u', $label)) {
      throw new HttpError(422, '各列の見出しを前後の空白なしで1～100文字にしてください。', 'csv');
    }
  }
  return $headers;
}

function parkCsvRows(array $lines, int $width): array
{
  if (count($lines) < 2 || count($lines) > 51) {
    throw new HttpError(422, '見出しに続けて1～50行のデータを入力してください。', 'csv');
  }
  $rows = [];
  foreach ($lines as $index => $line) {
    if (!$index) continue;
    $number = $index + 1;
    $cells = parkCsvLine($line, $number);
    if (count($cells) !== $width) {
      throw new HttpError(422, "{$number}行目の列数が見出しと一致しません。", 'csv');
    }
    $rows[$number] = $cells;
  }
  return $rows;
}

function parkCsvLiteral(string $cell, bool $extended = false): string
{
  if (!str_starts_with($cell, "'")) return $cell;
  $raw = substr($cell, 1);
  return parkReportText($raw, $extended) === $cell ? $raw : $cell;
}

function parkCsvChanges(PDO $db, int $user, array $form, array $row): array
{
  $park = $form['park'];
  if ($park['status'] === 'retired') throw new HttpError(409, '廃止済みの台帳は更新できません。', 'id', 'DELETED_CONFLICT');
  if ((string) $park['version'] !== $row['version']) {
    throw new HttpError(409, '現在の版と異なります。台帳の最新の内容を確認してください。', 'version', 'VERSION_CONFLICT');
  }
  foreach (['management_no', 'name'] as $key) {
    if (parkCsvLiteral($row[$key]) !== (string) $park[$key]) {
      throw new HttpError(422, '台帳IDと一致しません。', $key);
    }
  }
  $input = [];
  foreach ($row as $key => $cell) {
    if (isset(PARK_CSV_KEYS[$key])) continue;
    $id = substr($key, 6);
    $d = $form['definitions'][$id] ?? null;
    if (!$d || ($d['target_type_id'] !== null && $d['target_type_id'] !== $park['type_master_id'])) {
      throw new HttpError(422, 'この台帳で利用できない項目です。', $key);
    }
    if ($cell === '') continue;
    $extended = $d['value_state_mode'] === 'extended';
    $input["revision_$id"] = (string) $d['version'];
    $input["state_$id"] = match ($cell) {
      '__CLEAR__' => 'clear',
      '不明' => $extended ? 'unknown' : 'entered',
      'なし' => $extended ? 'none' : 'entered',
      default => 'entered',
    };
    if ($input["state_$id"] === 'entered') $input[$key] = parkCsvLiteral($cell, $extended);
  }
  $changes = ledgerChanges($db, $user, $form['definitions'], $park['type_master_id'], $input, $form);
  if ($changes instanceof HttpError) throw $changes;
  return $changes;
}

function parkCsvPlan(PDO $db, int $user, int $unit, array $mapping, array $rows, array $access,
  string $domain = 'park', ?int $type = null): array
{
  $plan = [];
  $seen = [];
  $errors = [];
  $keys = array_values($mapping);
  $headers = array_keys($mapping);
  $values = $db->prepare('SELECT field_id, value_state, value_raw, option_id FROM custom_field_values WHERE facility_id=?');
  foreach ($rows as $line => $cells) {
    $row = array_combine($keys, $cells);
    try {
      $id = positiveId($row['id']);
      if (isset($seen[$id])) throw new HttpError(422, $seen[$id] . '行目と重複しています。', 'id', 'BUSINESS_DUPLICATE');
      $seen[$id] = $line;
      // 同一の所管・種別だけを扱う。権限と定義はプレビュー、確定のそれぞれで取得し直す。
      $park = editablePark($db, [$unit => $access], $unit, $id, $domain);
      if ($domain === 'facility' ? $park['type_master_id'] !== $type : $plan && $park['type_master_id'] !== $firstType) {
        throw new HttpError(422, DOMAIN_NAMES[$domain] . '種別が異なります。種別ごとにCSVを分けてください。', 'id');
      }
      if (!$plan) {
        $firstType = $park['type_master_id'];
        $definitions = parkFieldForm($db, [$unit => $access], [], $park, domain: $domain)['definitions'];
      }
      $values->execute([$id]);
      $form = ['park' => $park, 'row' => $park, 'definitions' => $definitions,
        'values' => array_column($values->fetchAll(), null, 'field_id')];
      $changes = parkCsvChanges($db, $user, $form, $row);
      $missing = [];
      foreach ($form['definitions'] as $field => $d) {
        if ($d['is_required']
            && !isset($changes[$field]) && !isset($form['values'][$field])
            && ($d['target_type_id'] === null || $d['target_type_id'] === $park['type_master_id'])) {
          $missing[] = $d['label'];
        }
      }
      $plan[$line] = [
        'missing' => $missing,
        'id' => $id, 'name' => $park['name'], 'number' => (string) $park['management_no'], 'version' => $park['version'],
        'changes' => $changes, 'before' => array_intersect_key($form['values'], $changes),
      ];
    } catch (HttpError $e) {
      $index = array_search($e->field ?: 'id', $keys, true);
      $errors[] = $index === false ? "{$line}行目：" . $e->getMessage()
        : "{$line}行目の" . ($index + 1) . "列目「{$headers[$index]}」：" . $e->getMessage();
      // 複数のエラーがあるときは権限・対象外、版の競合、入力形式の順に応答する。
      if (!isset($failure) || $e->status < $failure->status) $failure = $e;
    }
  }
  if ($errors) {
    throw new HttpError($failure->status, implode("\n", $errors), 'csv', $failure->reason);
  }
  if (!array_filter(array_column($plan, 'changes'))) throw new HttpError(422, '変更する値がありません。', 'csv');
  return $plan;
}

function ledgerCsvPreset(PDO $db, int $user, int $unit, bool $create, string $domain, ?int $type): array
{
  $table = $create ? IMPORT_TABLES[$domain] . '_mappings' : UPDATE_TABLES[$domain] . '_mappings';
  $scope = $domain === 'facility' ? ' AND type_id=?' : '';
  $query = $db->prepare("SELECT columns_json, revision FROM $table WHERE user_id=? AND department_id=?$scope");
  $query->execute($domain === 'facility' ? [$user, $unit, $type ?? 0] : [$user, $unit]);
  $row = $query->fetch();
  return $row ? [json_decode($row['columns_json'], true, flags: JSON_THROW_ON_ERROR), $row['revision']] : [[], ''];
}

function ledgerCsvDefinitions(PDO $db, string $domain, int $unit, array $access, ?int $type): array
{
  if ($domain === 'park') return parkFieldForm($db, [$unit => $access], ['department_id' => $unit])['definitions'];
  $types = masterCandidates($db, 'facility_type', $unit, $domain);
  if ($type !== null && !isset($types[$type])) {
    throw new HttpError(422, '利用できる施設種別を選び直してください。', 'import_type');
  }
  return fieldForm($db, 'facility', $type === null ? [] : [$type => $types[$type]], domain: $domain)['definitions'];
}

function ledgerCsvPreview(PDO $db, array $access, array $request): array
{
  ['user' => $user, 'unit' => $unit, 'mapping' => $mapping, 'rows' => $rows] = $request;
  $create = isset($request['create']);
  $domain = $request['domain'] ?? 'park';
  $type = $request['type'] ?? null;
  $fixed = $create ? ledgerImportKeys($domain) : ledgerUpdateKeys($domain);
  $definitions = ledgerCsvDefinitions($db, $domain, $unit, $access, $type);
  $schema = [];
  foreach ($mapping as $header => $key) {
    if (isset($fixed[$key])) continue;
    if (!preg_match('/\Afield_([1-9][0-9]*)\z/', $key, $match) || !isset($definitions[$match[1]])) {
      throw new HttpError(422, "「{$header}」の取込先を確認してください。", 'columns');
    }
    $schema[$key] = $definitions[$match[1]];
  }
  $duplicate = count(array_unique($mapping)) !== count($mapping);
  if ($create) {
    if ($duplicate || !in_array('name', $mapping, true)) {
      throw new HttpError(422, DOMAIN_NAMES[$domain] . '名を含め、取込先を重複しないように指定してください。', 'columns');
    }
    $plan = ledgerImportPlan($db, $request, $definitions, $fixed);
  } else {
    if (!$schema || array_diff(array_keys(PARK_CSV_KEYS), $mapping) || $duplicate) {
      throw new HttpError(422, '照合用の4列と追加項目を、重複しないように指定してください。', 'columns');
    }
    $plan = parkCsvPlan($db, $user, $unit, $mapping, $rows, $access, $domain, $type);
  }
  $proof = hash('sha256', serialize([$request, $access, $schema, $plan]));
  return compact('plan', 'proof');
}

function saveLedgerCsv(PDO $db, array $request, string $key): int
{
  $hash = hash('sha256', serialize($request));
  $result = transaction($db, function () use ($db, $request, $key, $hash) {
    ['user' => $user, 'unit' => $unit, 'rows' => $rows, 'mapping' => $mapping, 'remember' => $remember] = $request;
    if ($user !== currentUser($db)['id']) throw new HttpError(403, '職員を確認してください。');
    $scope = [$user, $unit, $key];
    try {
      $domain = $request['domain'] ?? 'park';
      $type = $request['type'] ?? null;
      $create = isset($request['create']);
      $access = ledgerCsvAccess($db, $user, $unit, $create, $domain);
      $imports = IMPORT_TABLES[$domain] . 's';
      $updates = UPDATE_TABLES[$domain] . '_updates';
      $receipt = $create ? "ids_json FROM $imports" : "updated FROM $updates";
      $query = $db->prepare("SELECT request_hash,$receipt
        WHERE created_by=? AND department_id=? AND idempotency_key=?");
      $query->execute($scope);
      if ($prior = $query->fetch()) {
        if ($prior['request_hash'] !== $hash) {
          throw new HttpError(409, '受付済みの操作です。台帳を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
        }
        // 保存で版は進んでいる。再送時は全対象の現在の所管と操作権限だけを再照合する。
        if ($create) {
          $ids = json_decode($prior['ids_json'], true, flags: JSON_THROW_ON_ERROR);
          foreach ($ids as $id) findPark($db, $unit, $id, $domain);
          return count($ids);
        }
        $index = array_search('id', array_values($mapping), true);
        foreach ($rows as $row) editablePark($db, [$unit => $access], $unit, positiveId($row[$index]), $domain);
        return $prior['updated'];
      }
      $preview = $_SESSION['park_csv'][$key] ?? null;
      if (!$preview || $preview['hash'] !== $hash) {
        throw new HttpError(409, '入力と列の対応をもう一度確認してください。', reason: 'VERSION_CONFLICT');
      }
      if ($remember && $request['revision'] !== ledgerCsvPreset($db, $user, $unit, $create, $domain, $type)[1]) {
        throw new HttpError(409, '保存済みの列対応が変わりました。列を読み直してください。', reason: 'VERSION_CONFLICT');
      }
      ['plan' => $plan, 'proof' => $proof] = ledgerCsvPreview($db, $access, $request);
      if ($preview['proof'] !== $proof) {
        throw new HttpError(409, '権限、台帳または項目の設定が変わりました。差分を確認し直してください。', reason: 'VERSION_CONFLICT');
      }
    } catch (HttpError $error) {
      audit($db, $user, $domain . '.csv_rejected', null, ['department_id' => $unit, 'status' => $error->status, 'reason' => $error->reason]);
      return $error;
    }

    if ($remember) {
      $table = $create ? IMPORT_TABLES[$domain] . '_mappings' : UPDATE_TABLES[$domain] . '_mappings';
      $presetScope = ['user_id' => $user, 'department_id' => $unit];
      if ($domain === 'facility') $presetScope['type_id'] = $type ?? 0;
      $columns = implode(',', array_keys($presetScope));
      $params = ':' . implode(',:', array_keys($presetScope));
      $save = $db->prepare("INSERT INTO $table($columns,columns_json,revision) VALUES ($params,:mapping,:revision)
        ON CONFLICT($columns) DO UPDATE SET columns_json=excluded.columns_json,revision=excluded.revision");
      $save->execute($presetScope + ['mapping' => json_encode($mapping, JSON_THROW_ON_ERROR), 'revision' => newKey()]);
      if ($save->rowCount() !== 1) throw new RuntimeException('列対応を保存できませんでした。');
    }
    if ($create) {
      $ids = [];
      foreach ($plan as $item) {
        $ids[] = insertLedger($db, $user, $unit, $domain, $item['name'], $item['attributes'], $item['classes'], $item['changes']);
      }
      $record = $db->prepare("INSERT INTO $imports(created_by,department_id,idempotency_key,request_hash,ids_json,created_at)
        VALUES (?,?,?,?,?,?)");
      $record->execute([...$scope, $hash, json_encode($ids, JSON_THROW_ON_ERROR), nowJst()]);
      if ($record->rowCount() !== 1) throw new RuntimeException('受付履歴を保存できませんでした。');
      audit($db, $user, $domain . '.csv_create', (int) $db->lastInsertId(), [
        'department_id' => $unit, 'rows' => count($ids), 'mapping_saved' => $remember,
      ]);
      return count($ids);
    }
    $updated = 0;
    $update = $db->prepare("UPDATE facilities SET version=version+1
      WHERE domain=? AND department_id=? AND id=? AND version=? AND status<>'retired'");
    foreach ($plan as $item) {
      if (!$item['changes']) continue;
      $id = $item['id'];
      $version = $item['version'];
      $update->execute([$domain, $unit, $id, $version]);
      if (!$update->rowCount()) throw new HttpError(409, '台帳の版を確認してください。', reason: 'VERSION_CONFLICT');
      writeLedgerValues($db, 'facility', $id, $item['changes']);
      audit($db, $user, 'fields.update', $id, [
        'entity' => 'facility', 'department_id' => $unit, 'facility_id' => $id,
        'before' => ['version' => $version], 'after' => ['version' => $version + 1],
        'field_ids' => array_keys($item['changes']), 'source' => 'csv',
      ]);
      ++$updated;
    }
    $db->prepare("INSERT INTO $updates(created_by,department_id,idempotency_key,request_hash,updated,created_at)
      VALUES (?,?,?,?,?,?)")->execute([...$scope, $hash, $updated, nowJst()]);
    audit($db, $user, $domain . '.csv_update', (int) $db->lastInsertId(), [
      'department_id' => $unit, 'rows' => count($rows), 'updated' => $updated, 'mapping_saved' => $remember,
    ]);
    return $updated;
  });
  unset($_SESSION['park_csv'][$key]);
  if ($result instanceof HttpError) throw $result;
  return $result;
}

function normalizeParkCsv(string $csv): string
{
  return str_replace(["\r\n", "\r"], "\n", preg_replace('/\A\xEF\xBB\xBF/', '', $csv));
}

// 失効後も、送信した見出しと取込先だけを控えられるようにする。定義や所管は再取得しない。
function submittedFacilityMapping(array $input, string $csv): array
{
  try {
    $headers = parkCsvHeaders(substr($csv, 0, strcspn($csv, "\n")));
  } catch (HttpError) {
    return [];
  }
  $labels = isset($input['create']) ? ledgerImportKeys('facility') : ledgerUpdateKeys('facility');
  $mapping = [];
  foreach ($headers as $header) {
    $key = $input['column_' . hash('sha256', $header)] ?? '';
    if (!is_string($key)) continue;
    if (isset($labels[$key])) $mapping[$header] = $labels[$key];
    elseif (preg_match('/\Afield_([1-9][0-9]*)\z/', $key, $match)) $mapping[$header] = '項目ID ' . $match[1];
  }
  return $mapping;
}

function processLedgerCsv(PDO $db, array $actor, bool $post, array &$view, string $domain): void
{
  if ($post) $actor = currentUser($db, true);
  $input = $post ? $_POST : $_GET;
  $unit = positiveId($input['department_id'] ?? '');
  if (($_GET['domain'] ?? $domain) !== $domain || ($input['domain'] ?? $domain) !== $domain
    || (isset($input['create']) && $input['create'] !== '1')) {
    throw new HttpError(400, DOMAIN_NAMES[$domain] . 'の取込方法を確認してください。');
  }
  $create = isset($input['create']);
  $user = $actor['id'];
  $access = ledgerCsvAccess($db, $user, $unit, $create, $domain);
  $view += parkLedgerReturn($input, $unit, $domain);
  $view['csvCreate'] = $create;
  if ($create) $view['back']['create'] = '1';
  $view['csvUnit'] = $access;
  $type = null;
  if ($domain === 'facility') {
    $view['importTypes'] = masterCandidates($db, 'facility_type', $unit, $domain);
    $rawType = $input['import_type'] ?? '';
    if ($rawType !== '') $type = positiveId($rawType);
    $view['importType'] = $type;
  }
  if (!$post) return;
  $action = $_POST['action'] ?? '';
  if (!in_array($action, ['columns', 'preview', 'edit', 'cancel', 'save'], true)) throw new HttpError(400, '操作を確認してください。');
  if ($action === 'cancel' || $action === 'edit') {
    unset($_SESSION['park_csv'][saveKey($_POST)]);
    if ($action === 'cancel') return;
  }
  $csv = $_POST['csv'] ?? '';
  if (!is_string($csv) || !mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
    throw new HttpError(422, 'UTF-8のCSVを256 KiB以内で指定してください。', 'csv');
  }
  $csv = normalizeParkCsv($csv);
  $view['csv'] = $csv;
  if (strlen($csv) > 262144) throw new HttpError(422, 'CSVを256 KiB以内に分けてください。', 'csv');
  $lines = $create ? parkCsvRecords($csv) : explode("\n", preg_replace('/\n\z/', '', $csv), 52);
  $headers = parkCsvHeaders($lines[0]);
  $remember = ($_POST['remember'] ?? '') === '1';
  $mapping = [];
  foreach ($headers as $label) {
    $mapping[$label] = $_POST['column_' . hash('sha256', $label)] ?? '';
  }
  $revision = $_POST['revision'] ?? '';
  $failure = $request = null;
  try {
    if ($create) {
      $reserved = ['id', 'version', 'department', 'department_id', 'domain', '台帳id', '公園id',
        '出力時の版', '版', '領域', '業務領域', '利用領域', '部署', '部署id', '所管', '所管id', '所管部署', '所管部署id'];
      // 公園の保存済み列対応や受付済みの再送で使える元見出しは変えない。
      if ($domain === 'facility') array_push($reserved, '施設id', 'facility_id', 'park_id');
      foreach ($headers as $header) {
        $normalized = strtolower(mb_convert_kana($header, 'as'));
        if (in_array($normalized, $reserved, true)) {
          throw new HttpError(422, "「{$header}」は新規登録用の列ではありません。所管ごとに新規行だけを指定してください。", 'csv');
        }
      }
    }
    $rows = parkCsvRows($lines, count($headers));
    $request = compact('user', 'unit', 'mapping', 'rows', 'remember', 'revision');
    // 既存更新の受付済みハッシュは変えない。
    if ($create) $request['create'] = true;
    if ($domain === 'facility') $request += compact('domain', 'type');
    if ($action === 'save') {
      $view['csvSaved'] = saveLedgerCsv($db, $request, saveKey($_POST));
      return;
    }
  } catch (HttpError $error) {
    if (!in_array($error->status, [409, 422], true) && $error->field !== 'csv') throw $error;
    // 入力エラーや競合時も、送信時に指定した列対応とその版は維持する。
    $failure = $error;
  }
  readSnapshot($db, function () use ($db, &$view, $user, $unit, $create, $domain, $type, $action,
    $headers, $mapping, $remember, $revision, $failure, $request) {
    $access = ledgerCsvAccess($db, currentUser($db)['id'], $unit, $create, $domain);
    $view['csvUnit'] = $access;
    [$preset, $currentRevision] = ledgerCsvPreset($db, $user, $unit, $create, $domain, $type);
    $typeChanged = $domain === 'facility' && isset($_POST['mapping_type']) && $_POST['mapping_type'] !== (string) $type;
    if ($action === 'columns' || $typeChanged) {
      $changed = $typeChanged || ($create && isset($_POST['revision']) && $revision !== $currentRevision);
      if ($changed) {
        $remember = false;
        $view['mappingReloaded'] = true;
      }
      $revision = $currentRevision;
      $defaults = array_flip($create ? ledgerImportKeys($domain) : ledgerUpdateKeys($domain));
      foreach ($headers as $label) {
        if ($create && !$changed && isset($_POST['column_' . hash('sha256', $label)])) continue;
        $mapping[$label] = $preset[$label] ?? $defaults[$label] ?? '';
      }
    }
    $definitions = ledgerCsvDefinitions($db, $domain, $unit, $access, $type);
    $view += compact('mapping', 'definitions', 'remember', 'revision');
    if (isset($failure)) throw $failure;
    if ($typeChanged) return;
    if ($remember && $revision !== $currentRevision) {
      throw new HttpError(409, '保存済みの列対応が変わりました。列を読み直してください。', reason: 'VERSION_CONFLICT');
    }
    if ($action !== 'preview') return;
    ['plan' => $plan, 'proof' => $proof] = ledgerCsvPreview($db, $access, $request);
    $key = newKey();
    $_SESSION['park_csv'][$key] = ['hash' => hash('sha256', serialize($request)), 'proof' => $proof];
    $_SESSION['park_csv'] = array_slice($_SESSION['park_csv'], -10, null, true);
    $view += compact('plan', 'key');
  });
}
