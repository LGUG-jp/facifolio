<?php
declare(strict_types=1);

const PARK_CSV_KEYS = ['id' => '台帳ID', 'version' => '出力時の版', 'management_no' => '管理番号', 'name' => '公園名'];

function parkCsvGrant(PDO $db, int $user, int $unit, bool $create = false): ?string
{
  $table = $create ? 'park_import_grants' : 'park_csv_grants';
  $query = $db->prepare("SELECT revision FROM $table WHERE user_id=? AND department_id=? AND allowed=1");
  $query->execute([$user, $unit]);
  return $query->fetchColumn() ?: null;
}

function parkCsvAccess(PDO $db, int $user, int $unit, bool $create): array
{
  $department = parkAccess($db, $user)[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  $grant = parkCsvGrant($db, $user, $unit, $create);
  if ($department['role'] !== 'staff' || !$grant) {
    $operation = $create ? '新規登録' : '更新';
    throw new HttpError(403, "この部署の公園をCSVで{$operation}する権限がありません。");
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
  if ($park['status'] === 'retired') throw new HttpError(409, '廃止済みの公園は更新できません。', 'id', 'DELETED_CONFLICT');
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
      throw new HttpError(422, 'この公園で利用できない項目です。', $key);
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

function parkCsvPlan(PDO $db, int $user, int $unit, array $mapping, array $rows): array
{
  $plan = [];
  $seen = [];
  $errors = [];
  $columns = array_flip($mapping);
  foreach ($rows as $line => $cells) {
    $row = array_combine(array_values($mapping), $cells);
    try {
      $id = positiveId($row['id']);
      if (isset($seen[$id])) throw new HttpError(422, $seen[$id] . '行目と重複しています。', 'id', 'BUSINESS_DUPLICATE');
      $seen[$id] = $line;
      $form = ledgerFields($db, ['id' => $user], ['id' => $row['id'], 'department_id' => (string) $unit]);
      $park = $form['park'];
      if ($plan && $park['type_master_id'] !== $firstType) {
        throw new HttpError(422, '公園種別が異なります。種別ごとにCSVを分けてください。', 'id');
      }
      $firstType = $park['type_master_id'];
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
      $label = $columns[$e->field ?: 'id'] ?? '台帳ID';
      $errors[] = "{$line}行目「{$label}」：" . $e->getMessage();
      // 複数のエラーがあるときは権限・対象外、版の競合、入力形式の順に応答する。
      if (!isset($failure) || $e->status < $failure->status) $failure = $e;
    }
  }
  if ($errors) {
    throw new HttpError($failure->status, implode(' ', $errors), 'csv', $failure->reason);
  }
  if (!array_filter(array_column($plan, 'changes'))) throw new HttpError(422, '変更する値がありません。', 'csv');
  return $plan;
}

function parkCsvPreset(PDO $db, int $user, int $unit, bool $create): array
{
  $table = $create ? 'park_import_mappings' : 'park_csv_mappings';
  $query = $db->prepare("SELECT columns_json, revision FROM $table WHERE user_id=? AND department_id=?");
  $query->execute([$user, $unit]);
  $row = $query->fetch();
  return $row ? [json_decode($row['columns_json'], true, flags: JSON_THROW_ON_ERROR), $row['revision']] : [[], ''];
}

function parkCsvPreview(PDO $db, array $access, array $request): array
{
  ['user' => $user, 'unit' => $unit, 'mapping' => $mapping, 'rows' => $rows] = $request;
  $create = isset($request['create']);
  $fixed = $create ? PARK_IMPORT_KEYS : PARK_CSV_KEYS;
  $definitions = parkFieldForm($db, [$unit => $access], ['department_id' => $unit])['definitions'];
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
      throw new HttpError(422, '公園名を含め、取込先を重複しないように指定してください。', 'columns');
    }
    $plan = parkImportPlan($db, $user, $unit, $mapping, $rows, $definitions);
  } else {
    if (!$schema || array_diff(array_keys(PARK_CSV_KEYS), $mapping) || $duplicate) {
      throw new HttpError(422, '照合用の4列と追加項目を、重複しないように指定してください。', 'columns');
    }
    $plan = parkCsvPlan($db, $user, $unit, $mapping, $rows);
  }
  $proof = hash('sha256', serialize([$request, $access, $schema, $plan]));
  return compact('plan', 'proof');
}

function saveParkCsv(PDO $db, array $request, string $key): int
{
  $result = transaction($db, function () use ($db, $request, $key) {
    ['user' => $user, 'unit' => $unit, 'rows' => $rows, 'mapping' => $mapping, 'remember' => $remember] = $request;
    if ($user !== currentUser($db)['id']) throw new HttpError(403, '職員を確認してください。');
    $hash = hash('sha256', serialize($request));
    $scope = [$user, $unit, $key];
    try {
      $create = isset($request['create']);
      $access = parkCsvAccess($db, $user, $unit, $create);
      $receipt = $create ? 'ids_json FROM park_imports' : 'updated FROM park_csv_updates';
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
          foreach ($ids as $id) findPark($db, $unit, $id);
          return count($ids);
        }
        $index = array_search('id', array_values($mapping), true);
        foreach ($rows as $row) editablePark($db, [$unit => $access], $unit, positiveId($row[$index]));
        return $prior['updated'];
      }
      $preview = $_SESSION['park_csv'][$key] ?? null;
      if (!$preview || $preview['hash'] !== $hash) {
        throw new HttpError(409, '入力と列の対応をもう一度確認してください。', reason: 'VERSION_CONFLICT');
      }
      if ($remember && $request['revision'] !== parkCsvPreset($db, $user, $unit, $create)[1]) {
        throw new HttpError(409, '保存済みの列対応が変わりました。列を読み直してください。', reason: 'VERSION_CONFLICT');
      }
      ['plan' => $plan, 'proof' => $proof] = parkCsvPreview($db, $access, $request);
      if ($preview['proof'] !== $proof) {
        throw new HttpError(409, '権限、台帳または項目の設定が変わりました。差分を確認し直してください。', reason: 'VERSION_CONFLICT');
      }
    } catch (HttpError $error) {
      audit($db, $user, 'park.csv_rejected', null, ['department_id' => $unit, 'status' => $error->status, 'reason' => $error->reason]);
      return $error;
    }

    if ($remember) {
      $table = $create ? 'park_import_mappings' : 'park_csv_mappings';
      $db->prepare("INSERT INTO $table(user_id,department_id,columns_json,revision) VALUES (?,?,?,?)
        ON CONFLICT(user_id,department_id) DO UPDATE SET columns_json=excluded.columns_json,revision=excluded.revision")
        ->execute([$user, $unit, json_encode($mapping, JSON_THROW_ON_ERROR), newKey()]);
    }
    if ($create) {
      $ids = [];
      foreach ($plan as $item) {
        $ids[] = insertLedger($db, $user, $unit, 'park', $item['name'], $item['attributes'], $item['classes'], $item['changes']);
      }
      $db->prepare('INSERT INTO park_imports(created_by,department_id,idempotency_key,request_hash,ids_json,created_at)
        VALUES (?,?,?,?,?,?)')->execute([...$scope, $hash, json_encode($ids, JSON_THROW_ON_ERROR), nowJst()]);
      audit($db, $user, 'park.csv_create', (int) $db->lastInsertId(), [
        'department_id' => $unit, 'rows' => count($ids), 'mapping_saved' => $remember,
      ]);
      return count($ids);
    }
    $updated = 0;
    $update = $db->prepare("UPDATE facilities SET version=version+1
      WHERE domain='park' AND department_id=? AND id=? AND version=? AND status<>'retired'");
    foreach ($plan as $item) {
      if (!$item['changes']) continue;
      $id = $item['id'];
      $version = $item['version'];
      $update->execute([$unit, $id, $version]);
      if (!$update->rowCount()) throw new HttpError(409, '台帳の版を確認してください。', reason: 'VERSION_CONFLICT');
      writeLedgerValues($db, 'facility', $id, $item['changes']);
      audit($db, $user, 'fields.update', $id, [
        'entity' => 'facility', 'department_id' => $unit, 'facility_id' => $id,
        'before' => ['version' => $version], 'after' => ['version' => $version + 1],
        'field_ids' => array_keys($item['changes']), 'source' => 'csv',
      ]);
      ++$updated;
    }
    $db->prepare('INSERT INTO park_csv_updates(created_by,department_id,idempotency_key,request_hash,updated,created_at)
      VALUES (?,?,?,?,?,?)')->execute([...$scope, $hash, $updated, nowJst()]);
    audit($db, $user, 'park.csv_update', (int) $db->lastInsertId(), [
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

function parkCsvPage(PDO $db, array $actor, bool $post, array &$view): void
{
  if ($post) $actor = currentUser($db, true);
  $input = $post ? $_POST : $_GET;
  $unit = positiveId($input['department_id'] ?? '');
  if (($input['domain'] ?? 'park') !== 'park' || (isset($input['create']) && $input['create'] !== '1')) {
    throw new HttpError(400, '公園の取込方法を確認してください。');
  }
  $create = isset($input['create']);
  $user = $actor['id'];
  $access = parkCsvAccess($db, $user, $unit, $create);
  $view += parkLedgerReturn($input, $unit);
  $view['csvCreate'] = $create;
  if ($create) $view['back']['create'] = '1';
  $view['csvUnit'] = $access;
  if (!$post) return;
  $action = $_POST['action'] ?? '';
  if (!in_array($action, ['columns', 'preview', 'edit', 'cancel', 'save'], true)) throw new HttpError(400, '操作を確認してください。');
  if ($action === 'cancel' || $action === 'edit') {
    unset($_SESSION['park_csv'][saveKey($_POST)]);
    if ($action === 'cancel') redirectTo($view['detail']);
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
  try {
    if ($create) {
      foreach ($headers as $header) {
        $normalized = strtolower(mb_convert_kana($header, 'as'));
        if (in_array($normalized, ['id', 'version', 'department', 'department_id', 'domain', '台帳id', '公園id',
            '出力時の版', '版', '領域', '業務領域', '利用領域', '部署', '部署id', '所管', '所管id', '所管部署', '所管部署id'], true)) {
          throw new HttpError(422, "「{$header}」は新規登録用の列ではありません。所管ごとに新規行だけを指定してください。", 'csv');
        }
      }
    }
    $rows = parkCsvRows($lines, count($headers));
    $request = compact('user', 'unit', 'mapping', 'rows', 'remember', 'revision');
    // 既存更新の受付済みハッシュは変えない。
    if ($create) $request['create'] = true;
    if ($action === 'save') {
      $view['csvSaved'] = saveParkCsv($db, $request, saveKey($_POST));
      return;
    }
  } catch (HttpError $error) {
    if (!in_array($error->status, [409, 422], true) && $error->field !== 'csv') throw $error;
    // 入力エラーや競合時も、送信時に指定した列対応とその版は維持する。
    $failure = $error;
  }
  $db->beginTransaction();
  try {
    $access = parkCsvAccess($db, currentUser($db)['id'], $unit, $create);
    $view['csvUnit'] = $access;
    [$preset, $currentRevision] = parkCsvPreset($db, $user, $unit, $create);
    if ($action === 'columns') {
      $changed = $create && isset($_POST['revision']) && $revision !== $currentRevision;
      if ($changed) {
        $remember = false;
        $view['mappingReloaded'] = true;
      }
      $revision = $currentRevision;
      $defaults = array_flip($create ? PARK_IMPORT_KEYS : PARK_CSV_KEYS);
      foreach ($headers as $label) {
        if ($create && !$changed && isset($_POST['column_' . hash('sha256', $label)])) continue;
        $mapping[$label] = $preset[$label] ?? $defaults[$label] ?? '';
      }
    }
    $definitions = parkFieldForm($db, [$unit => $access], ['department_id' => $unit])['definitions'];
    $view += compact('mapping', 'definitions', 'remember', 'revision');
    if (isset($failure)) throw $failure;
    if ($remember && $revision !== $currentRevision) {
      throw new HttpError(409, '保存済みの列対応が変わりました。列を読み直してください。', reason: 'VERSION_CONFLICT');
    }
    if ($action !== 'preview') return;
    ['plan' => $plan, 'proof' => $proof] = parkCsvPreview($db, $access, $request);
    $key = newKey();
    $_SESSION['park_csv'][$key] = ['hash' => hash('sha256', serialize($request)), 'proof' => $proof];
    $_SESSION['park_csv'] = array_slice($_SESSION['park_csv'], -10, null, true);
    $view += compact('plan', 'key');
  } finally {
    $db->rollBack();
  }
}
