<?php
declare(strict_types=1);

const PARK_CSV_KEYS = ['id' => '台帳ID', 'version' => '出力時の版', 'management_no' => '管理番号', 'name' => '公園名'];

function parkCsvGrant(PDO $db, int $user, int $unit): ?string
{
  $query = $db->prepare('SELECT revision FROM park_csv_grants WHERE user_id=? AND department_id=? AND allowed=1');
  $query->execute([$user, $unit]);
  return $query->fetchColumn() ?: null;
}

function parkCsvAccess(PDO $db, int $user, int $unit): array
{
  $department = parkAccess($db, $user)[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  $grant = parkCsvGrant($db, $user, $unit);
  if ($department['role'] !== 'staff' || !$grant) {
    throw new HttpError(403, 'この部署の公園をCSVで更新する権限がありません。');
  }
  return $department + ['revision' => $grant];
}

// 対象は単一行の台帳項目だけ。閉じ忘れた引用符で次の行を取り込まない。
function parkCsvLine(string $line, int $number): array
{
  $offset = 0;
  $cells = [];
  do {
    if (count($cells) >= 50 || !preg_match('/\G(?:"(?:[^"]++|"")*+"|[^",]*+)(?:,|\z)/', $line, $match, 0, $offset)) {
      throw new HttpError(422, "{$number}行目の引用符と列数（最大50列）を確認してください。", 'csv');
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
  return preg_match("/\A[=+@'\t\r-]/", $raw) || $raw === '__CLEAR__' || ($extended && in_array($raw, ['不明','なし'], true))
    ? $raw : $cell;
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

function parkCsvPreset(PDO $db, int $user, int $unit): array
{
  $query = $db->prepare('SELECT columns_json, revision FROM park_csv_mappings WHERE user_id=? AND department_id=?');
  $query->execute([$user, $unit]);
  $row = $query->fetch();
  return $row ? [json_decode($row['columns_json'], true, flags: JSON_THROW_ON_ERROR), $row['revision']] : [[], ''];
}

function parkCsvPreview(PDO $db, array $access, array $request): array
{
  ['user' => $user, 'unit' => $unit, 'mapping' => $mapping, 'rows' => $rows] = $request;
  $definitions = parkFieldForm($db, [$unit => $access], ['department_id' => $unit])['definitions'];
  $schema = [];
  foreach ($mapping as $header => $key) {
    if (isset(PARK_CSV_KEYS[$key])) continue;
    if (!preg_match('/\Afield_([1-9][0-9]*)\z/', $key, $match) || !isset($definitions[$match[1]])) {
      throw new HttpError(422, "「{$header}」の取込先を確認してください。", 'columns');
    }
    $schema[$key] = $definitions[$match[1]];
  }
  if (!$schema || array_diff(array_keys(PARK_CSV_KEYS), $mapping) || count(array_unique($mapping)) !== count($mapping)) {
    throw new HttpError(422, '照合用の4列と追加項目を、重複しないように指定してください。', 'columns');
  }
  $plan = parkCsvPlan($db, $user, $unit, $mapping, $rows);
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
      $access = parkCsvAccess($db, $user, $unit);
      $query = $db->prepare('SELECT request_hash,updated FROM park_csv_updates
        WHERE created_by=? AND department_id=? AND idempotency_key=?');
      $query->execute($scope);
      if ($prior = $query->fetch()) {
        if ($prior['request_hash'] !== $hash) {
          throw new HttpError(409, '受付済みの操作です。台帳を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
        }
        // 保存で版は進んでいる。再送時は全対象の現在の所管と操作権限だけを再照合する。
        $index = array_search('id', array_values($mapping), true);
        foreach ($rows as $row) editablePark($db, [$unit => $access], $unit, positiveId($row[$index]));
        return $prior['updated'];
      }
      $preview = $_SESSION['park_csv'][$key] ?? null;
      if (!$preview || $preview['hash'] !== $hash) {
        throw new HttpError(409, '入力と列の対応をもう一度確認してください。', reason: 'VERSION_CONFLICT');
      }
      if ($remember && $request['revision'] !== parkCsvPreset($db, $user, $unit)[1]) {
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
    if ($remember) {
      $db->prepare('INSERT INTO park_csv_mappings(user_id,department_id,columns_json,revision) VALUES (?,?,?,?)
        ON CONFLICT(user_id,department_id) DO UPDATE SET columns_json=excluded.columns_json,revision=excluded.revision')
        ->execute([$user, $unit, json_encode($mapping, JSON_THROW_ON_ERROR), newKey()]);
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
  $unit = positiveId(($post ? $_POST : $_GET)['department_id'] ?? '');
  $user = $actor['id'];
  $access = parkCsvAccess($db, $user, $unit);
  $view += parkLedgerReturn($post ? $_POST : $_GET, $unit);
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
  $lines = explode("\n", preg_replace('/\n\z/', '', $csv), 52);
  $headers = parkCsvHeaders($lines[0]);
  $remember = ($_POST['remember'] ?? '') === '1';
  $mapping = [];
  foreach ($headers as $label) {
    $mapping[$label] = $_POST['column_' . hash('sha256', $label)] ?? '';
  }
  $revision = $_POST['revision'] ?? '';
  try {
    $rows = parkCsvRows($lines, count($headers));
    $request = compact('user', 'unit', 'mapping', 'rows', 'remember', 'revision');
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
    $access = parkCsvAccess($db, currentUser($db)['id'], $unit);
    $view['csvUnit'] = $access;
    [$preset, $currentRevision] = parkCsvPreset($db, $user, $unit);
    if ($action === 'columns') {
      $revision = $currentRevision;
      $defaults = array_flip(PARK_CSV_KEYS);
      foreach ($headers as $label) $mapping[$label] = $preset[$label] ?? $defaults[$label] ?? '';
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
