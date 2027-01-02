<?php
declare(strict_types=1);

const HISTORY_BASE_COLUMNS = ['source_id' => '移行元履歴ID', 'facility_id' => '台帳ID', 'version' => '版', 'operation' => '操作'];

function historyGrants(PDO $db, int $user, int $unit, string $domain): array
{
  $query = $db->prepare('SELECT feature, revision FROM history_import_grants
    WHERE user_id=? AND department_id=? AND domain=? AND allowed=1 ORDER BY feature');
  $query->execute([$user, $unit, $domain]);
  return array_filter($query->fetchAll(PDO::FETCH_KEY_PAIR),
    fn($kind) => featureEnabled($db, $unit, $domain, $kind), ARRAY_FILTER_USE_KEY);
}

function historyAccess(PDO $db, int $user, int $unit, string $domain, string $kind): array
{
  $access = domainAccess($db, $user, $domain, $kind);
  $department = $access[$unit] ?? throw new HttpError(404, '対象が見つかりません。');
  $revision = historyGrants($db, $user, $unit, $domain)[$kind] ?? null;
  if ($department['role'] !== 'staff' || !$revision) throw new HttpError(403, 'この業務の履歴を移行する権限がありません。');
  return $department + ['revision' => $revision];
}

function historyRows(string $csv, array $columns): array
{
  $lines = parkCsvRecords($csv);
  $headers = parkCsvHeaders($lines[0]);
  $required = array_slice($columns, 0, array_search('当時情報の根拠', array_values($columns), true) ?: null);
  if (array_diff($headers, $columns) || array_diff($required, $headers)
      || !in_array(count($headers), [count($required), count($columns)], true)) {
    throw new HttpError(422, '見出しを確認してください。当時情報の4列はまとめて指定または省略します。', 'csv');
  }
  $keys = array_map(fn($header) => array_search($header, $columns, true), $headers);
  $rows = [];
  $seen = [];
  foreach (parkCsvRows($lines, count($keys)) as $number => $cells) {
    $row = array_replace(array_fill_keys(array_keys($columns), ''), array_combine($keys, $cells));
    foreach ($row as $field => $value) {
      if ($value === '__CLEAR__') throw new HttpError(422, "{$number}行目の{$columns[$field]}に消去指定は使えません。", 'csv');
      $row[$field] = parkCsvLiteral($value);
      if (preg_match('/\p{Cc}/u', $value)) throw new HttpError(422, "{$number}行目の{$columns[$field]}に制御文字は使えません。", 'csv');
    }
    $source = $row['source_id'];
    if ($source === '' || mb_trim($source) !== $source || mb_strlen($source) > 100) {
      throw new HttpError(422, "{$number}行目の移行元履歴IDを前後の空白なしで1～100文字にしてください。", 'csv');
    }
    foreach (['facility_id', 'version'] as $field) {
      if ((int) $row[$field] < 1 || (string) (int) $row[$field] !== $row[$field]) {
        throw new HttpError(422, "{$number}行目の{$columns[$field]}は正の整数にしてください。", 'csv');
      }
    }
    if (isset($seen[$source]) && $seen[$source] >= (int) $row['version']) {
      throw new HttpError(422, "{$number}行目の版が重複または逆順です。", 'csv');
    }
    $seen[$source] = (int) $row['version'];
    $rows[$number] = $row;
  }
  return $rows;
}

function historyHash(array $data): string
{
  return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
}

function historyRow(PDO $db, array $context, array $row, bool $replay): array
{
  ['unit' => $unit, 'domain' => $domain, 'kind' => $kind, 'department' => $department] = $context;
  $facility = editablePark($db, [$unit => $department], $unit, (int) $row['facility_id'], $domain);
  $version = (int) $row['version'];
  $operation = $row['operation'];
  $scope = [$unit, $domain, $kind, $row['source_id']];
  $query = $db->prepare('SELECT * FROM history_import_links WHERE department_id=? AND domain=? AND feature=?
    AND source_id=? ORDER BY version DESC LIMIT 1');
  $query->execute($scope);
  $latest = $query->fetch();
  $lookup = $db->prepare('SELECT * FROM history_import_links WHERE department_id=? AND domain=? AND feature=?
    AND source_id=? AND version=?');
  $lookup->execute([...$scope, $version]);
  $existing = $lookup->fetch();
  $hash = historyHash($row);
  if ($existing && $existing['row_hash'] !== $hash) {
    throw new HttpError(409, '同じ移行元履歴ID・版に異なる内容が登録されています。', 'source_id', 'VERSION_CONFLICT');
  }
  if (!$existing && ($latest || $replay) && ($replay || $kind !== 'repair' || $latest['operation'] === '取消'
      || $latest['facility_id'] !== $facility['id'] || $version !== $latest['version'] + 1)) {
    throw new HttpError(409, '移行済みの台帳・版・取消状態と一致しません。', 'version', 'VERSION_CONFLICT');
  }
  $operations = $kind === 'repair' && $version > 1 ? ['訂正', '取消'] : ['登録'];
  if (!in_array($operation, $operations, true) || ($kind === 'repair' && !$latest && $version !== 1)) {
    throw new HttpError(422, '操作と版を確認してください。修繕は版1の登録から始めます。', 'operation');
  }
  $previous = null;
  if ($kind === 'repair' && $version > 1) {
    $lookup->execute([...$scope, $version - 1]);
    $previous = $lookup->fetch() ?: throw new HttpError(409, '直前の版がありません。', 'version', 'VERSION_CONFLICT');
  }
  $handler = match ($kind) {
    'inspection' => 'historyInspection', 'work_log' => 'historyWork', 'repair' => 'historyRepair', 'utility' => 'historyUtility',
  };
  $result = $handler($db, $context + compact('facility', 'previous') + [
    'key' => newKey(), 'repeat' => (bool) $existing, 'target_id' => $existing['target_id'] ?? null,
  ], $row);
  if (!$existing) {
    $db->prepare('INSERT INTO history_import_links
      (department_id,domain,feature,source_id,version,operation,facility_id,target_id,repair_date,row_hash)
      VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([...$scope, $version, $operation, $facility['id'], $result['id'],
        $result['repair_date'] ?? null, $hash]);
  }
  return [
    'name' => $facility['name'], 'revision' => $facility['version'], 'skip' => (bool) $existing,
    'summary' => $existing ? '移行済み（履歴ID ' . $existing['target_id'] . '）' : $result['summary'],
    'proof' => $result['proof'] ?? [],
  ];
}

// プレビューも同じ検証・書込を通し、同じCSV内の直前の版や重複を照合してから全件戻す。
function historyBatch(PDO $db, array $scope, array $columns, string $csv, ?string $key): array
{
  [$actor, $unit, $domain, $kind] = $scope;
  $request = historyHash([$scope, $csv]);
  // 解析はロックの外で行い、拒否の記録は再認可・受付照合後に行う。
  try {
    $rows = historyRows($csv, $columns);
  } catch (HttpError $error) {
    $rows = $error;
  }
  $result = transaction($db, function () use ($db, $actor, $unit, $domain, $kind, $columns, $rows, $key, $request) {
    $user = currentUser($db)['id'];
    if ($actor !== $user) throw new HttpError(403, '利用者を確認してください。');
    $info = ['domain' => $domain, 'department_id' => $unit, 'feature' => $kind];
    $db->exec('SAVEPOINT history_batch');
    try {
      $department = historyAccess($db, $user, $unit, $domain, $kind);
      $receipt = null;
      if ($key !== null) {
        $query = $db->prepare('SELECT request_hash, inserted, skipped FROM history_import_receipts WHERE created_by=? AND idempotency_key=?');
        $query->execute([$user, $key]);
        $receipt = $query->fetch();
        if (($receipt['request_hash'] ?? $_SESSION['history_import'][$key]['request'] ?? null) !== $request) {
          throw new HttpError(409, '確認した内容と一致しません。再度確認してください。', 'csv', 'IDEMPOTENCY_CONFLICT');
        }
      }
      if ($rows instanceof HttpError) throw $rows;
      $plan = [];
      $context = compact('user', 'unit', 'domain', 'kind', 'department');
      foreach ($rows as $number => $row) {
        try {
          $plan[$number] = historyRow($db, $context, $row, (bool) $receipt);
        } catch (HttpError $error) {
          $column = $columns[$error->field] ?? '';
          throw new HttpError($error->status, "{$number}行目 {$column}：" . $error->getMessage(), 'csv', $error->reason);
        }
      }
      $proof = historyHash([$department, $plan]);
      if ($key === null || $receipt) {
        $db->exec('ROLLBACK TO history_batch');
        $db->exec('RELEASE history_batch');
        return $receipt ? $receipt + ['replay' => true] : compact('rows', 'plan', 'request', 'proof');
      }
      if ($_SESSION['history_import'][$key]['proof'] !== $proof) {
        throw new HttpError(409, '権限・移行先または履歴が変わりました。再度確認してください。', 'csv', 'VERSION_CONFLICT');
      }
      $skipped = count(array_filter(array_column($plan, 'skip')));
      $inserted = count($rows) - $skipped;
      $db->prepare('INSERT INTO history_import_receipts(created_by,idempotency_key,request_hash,inserted,skipped,created_at)
        VALUES (?,?,?,?,?,?)')->execute([$user, $key, $request, $inserted, $skipped, nowJst()]);
      audit($db, $user, 'history.import', null, $info + compact('inserted', 'skipped'));
      $db->exec('RELEASE history_batch');
      return compact('inserted', 'skipped');
    } catch (HttpError $error) {
      $db->exec('ROLLBACK TO history_batch');
      $db->exec('RELEASE history_batch');
      audit($db, $user, 'history.import_rejected', null, $info + ['status' => $error->status]);
      return $error;
    }
  });
  if ($result instanceof HttpError) throw $result;
  return $result;
}

function processHistoryImport(PDO $db, array $actor, bool $post, array &$view, string $domain): void
{
  $kind = $_GET['kind'] ?? '';
  $unit = positiveId($_GET['department_id'] ?? '');
  if (($_GET['domain'] ?? '') !== $domain || !isset(DOMAIN_FEATURES[$domain][$kind])) throw new HttpError(404, '対象が見つかりません。');
  $columns = HISTORY_BASE_COLUMNS + match ($kind) {
    'inspection' => HISTORY_INSPECTION_COLUMNS, 'work_log' => HISTORY_WORK_COLUMNS,
    'repair' => HISTORY_REPAIR_COLUMNS, 'utility' => HISTORY_UTILITY_COLUMNS,
    default => throw new HttpError(404, '対象が見つかりません。'),
  };
  $user = $actor['id'];
  $view['csvUnit'] = historyAccess($db, $user, $unit, $domain, $kind);
  $view += parkLedgerReturn($_GET, $unit, $domain);
  $view['historyKind'] = $kind;
  $view['columns'] = $columns;
  if (!$post) return;
  $action = $_POST['action'] ?? '';
  if (!in_array($action, ['preview','save','edit','cancel'], true)) throw new HttpError(400, '操作を確認してください。');
  if ($action !== 'preview') $key = saveKey($_POST);
  if ($action === 'cancel' || $action === 'edit') {
    unset($_SESSION['history_import'][$key]);
    if ($action === 'cancel') return;
  }
  $csv = $_POST['csv'] ?? '';
  if (!mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) throw new HttpError(422, 'UTF-8のCSVを指定してください。', 'csv');
  $view['csv'] = normalizeParkCsv($csv);
  if (strlen($csv) > 262144) throw new HttpError(422, 'CSVは256 KiB以内にしてください。', 'csv');
  if ($action === 'edit') return;
  $result = historyBatch($db, [$user, $unit, $domain, $kind], $columns, $view['csv'], $key ?? null);
  if ($action === 'save') {
    unset($_SESSION['history_import'][$key]);
    $view['savedHistory'] = $result;
    return;
  }
  $view['historyPreview'] = $result;
  $view['key'] = newKey();
  $_SESSION['history_import'][$view['key']] = array_intersect_key($result, array_flip(['proof', 'request']));
  $_SESSION['history_import'] = array_slice($_SESSION['history_import'], -10, null, true);
}
