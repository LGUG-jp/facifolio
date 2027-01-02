<?php
declare(strict_types=1);

// 設定共有とは別の業務データ。移行元のIDは対応の一貫性だけを検査し、DBの検索には利用しない。
const MIGRATION_COLUMNS = [
  'domain' => '領域', 'source' => '元台帳ID', 'id' => '台帳ID', 'version' => '台帳版', 'name' => '台帳名',
  'source_type' => '元種別ID', 'type' => '種別ID', 'type_name' => '種別名',
  'source_field' => '元項目ID', 'field' => '項目ID', 'revision' => '項目版', 'label' => '項目名',
  'datatype' => '型', 'unit' => '単位', 'active' => '項目有効',
  'source_option' => '元選択肢ID', 'option' => '選択肢ID', 'option_label' => '選択肢名', 'state' => '状態', 'raw' => '値',
];

function migrationScopes(PDO $db, array $actor): array
{
  requireMasterAdmin($db, $actor);
  $scopes = [];
  foreach (DOMAIN_NAMES as $domain => $name) {
    foreach (domainAccess($db, $actor['id'], $domain) as $unit => $access) {
      if ($access['role'] === 'staff' && ledgerCsvGrant($db, $actor['id'], $unit, false, $domain)) {
        $scopes["$domain:$unit"] = "$name ／ " . $access['name'];
      }
    }
  }
  return $scopes;
}

function migrationExport(PDO $db, string $domain, int $unit, bool $catalog): array
{
  $file = fopen('php://temp', 'w+b');
  $count = 0;
  fwrite($file, "\xEF\xBB\xBF");
  if ($catalog) {
    writeReportRow($file, ['領域', '種別ID', '種別名', '種別版', '項目ID', '項目版', '項目名', '型', '単位', '値区分', '必須', '有効', '選択肢ID', '選択肢名', '選択肢有効']);
    $masters = $db->prepare("SELECT m.domain,m.id,m.name,m.version
      FROM master_items m WHERE m.domain=? AND m.category='facility_type'
      AND NOT EXISTS (SELECT 1 FROM master_hidden h WHERE h.master_id=m.id AND h.department_id=?)
      ORDER BY m.id");
    $masters->execute([$domain, $unit]);
    while ($master = $masters->fetch(PDO::FETCH_NUM)) {
      ++$count;
      writeReportRow($file, array_pad(array_map('workCsvCell', $master), 15, ''));
    }
    $query = $db->prepare("SELECT d.domain,m.id,m.name,m.version,d.id,d.version,d.label,d.data_type,d.unit,
      d.value_state_mode,d.is_required,d.is_active,o.id,o.label,o.is_active
      FROM custom_field_definitions d LEFT JOIN master_items m ON m.id=d.target_type_id
      LEFT JOIN custom_field_options o ON o.field_id=d.id
      WHERE d.domain=? AND d.target_entity='facility'
      AND (d.target_type_id IS NULL OR (m.domain=d.domain AND m.category='facility_type'
        AND NOT EXISTS (SELECT 1 FROM master_hidden h WHERE h.master_id=m.id AND h.department_id=?)))
      ORDER BY d.id,o.id");
  } else {
    writeReportRow($file, array_values(MIGRATION_COLUMNS));
    $query = $db->prepare("SELECT f.domain,f.id,f.id,f.version,f.name,m.id,m.id,m.name,
      d.id,d.id,d.version,d.label,d.data_type,d.unit,d.is_active,o.id,o.id,o.label,v.value_state,v.value_raw,d.value_state_mode
      FROM facilities f JOIN custom_field_values v ON v.facility_id=f.id
      JOIN custom_field_definitions d ON d.id=v.field_id AND d.domain=f.domain AND d.target_entity='facility'
      LEFT JOIN custom_field_options o ON o.id=v.option_id AND o.field_id=d.id
      LEFT JOIN master_items m ON m.id=f.type_master_id AND m.domain=f.domain AND m.category='facility_type'
      WHERE f.domain=? AND f.department_id=?
      AND NOT EXISTS (SELECT 1 FROM master_hidden h WHERE h.department_id=f.department_id
        AND h.master_id IN (f.type_master_id,d.target_type_id))
      ORDER BY f.id,d.id");
  }
  $query->execute([$domain, $unit]);
  while ($row = $query->fetch(PDO::FETCH_NUM)) {
    ++$count;
    if ($catalog) {
      writeReportRow($file, array_map('workCsvCell', $row));
      continue;
    }
    $mode = array_pop($row);
    $record = array_combine(array_keys(MIGRATION_COLUMNS), $row);
    $cells = array_map('workCsvCell', $record);
    if ($record['raw'] !== null) {
      $cells['raw'] = ledgerReportValue(['data_type' => $record['datatype'], 'value_state_mode' => $mode],
        ['value_state' => 'entered', 'option_id' => null, 'value_raw' => $record['raw']]);
    }
    writeReportRow($file, array_values($cells));
  }
  if (!rewind($file)) throw new RuntimeException('CSVの準備に失敗しました。');
  return [$file, $count];
}

function ledgerMigrationCheck(bool $valid, string $column): void
{
  if (!$valid) throw new HttpError(422, '「' . MIGRATION_COLUMNS[$column] . '」の対応を確認してください。', 'csv');
}

function migrationRows(string $csv): array
{
  $lines = parkCsvRecords(rtrim(normalizeParkCsv($csv), "\n"));
  if (parkCsvHeaders($lines[0]) !== array_values(MIGRATION_COLUMNS)) {
    throw new HttpError(422, '台帳値の移行CSVの見出しを変更せずに指定してください。', 'csv');
  }
  return parkCsvRows($lines, count(MIGRATION_COLUMNS));
}

function migrationPlan(PDO $db, string $domain, array $access, array $rows): array
{
  $fields = ledgerDefinitions($db, 'facility', $domain);
  $types = masterCandidates($db, 'facility_type', $access['id'], $domain);
  $lookup = $db->prepare('SELECT field_id,value_state,value_raw,option_id FROM custom_field_values WHERE facility_id=? AND field_id=?');
  $sources = $targets = $seen = $plan = [];
  foreach ($rows as $line => $cells) {
    $row = array_combine(array_keys(MIGRATION_COLUMNS), array_map('parkCsvLiteral', $cells));
    try {
      ledgerMigrationCheck($row['domain'] === $domain, 'domain');
      foreach (['id' => 'source', 'type' => 'source_type', 'field' => 'source_field', 'option' => 'source_option'] as $dest => $source) {
        $from = $row[$source];
        $to = $row[$dest];
        if ($from === '' && $to === '' && in_array($dest, ['type', 'option'], true)) continue;
        ledgerMigrationCheck($from !== '' && mb_strlen($from) <= 100 && !preg_match('/\p{Cc}/u', $from), $source);
        ledgerMigrationCheck((int) $to > 0 && (string) (int) $to === $to, $dest);
        ledgerMigrationCheck(($sources[$dest][$from] ?? $to) === $to && ($targets[$dest][$to] ?? $from) === $from, $dest);
        $sources[$dest][$from] = $to;
        $targets[$dest][$to] = $from;
      }
      $id = (int) $row['id'];
      $fid = (int) $row['field'];
      if (isset($seen[$id][$fid])) throw new HttpError(422, '台帳IDと項目IDが重複しています。', 'csv', 'BUSINESS_DUPLICATE');
      $seen[$id][$fid] = true;
      $ledger = findPark($db, $access['id'], $id, $domain);
      if ($ledger['status'] === 'retired') {
        throw new HttpError(409, '廃止済みの台帳です。', 'csv', 'DELETED_CONFLICT');
      }
      if ($row['version'] !== (string) $ledger['version']) {
        throw new HttpError(409, '台帳版を確認してください。', 'csv', 'VERSION_CONFLICT');
      }
      ledgerMigrationCheck($row['name'] === $ledger['name'], 'name');
      $type = $ledger['type_master_id'];
      ledgerMigrationCheck($row['type'] === (string) $type && ($type === null || isset($types[$type])), 'type');
      ledgerMigrationCheck($row['type_name'] === ($types[$type]['name'] ?? ''), 'type_name');
      $d = $fields[$fid] ?? null;
      ledgerMigrationCheck($d && ($d['target_type_id'] === null || $d['target_type_id'] === $type), 'field');
      if ($row['revision'] !== (string) $d['version']) throw new HttpError(409, '項目版が異なります。', 'csv', 'VERSION_CONFLICT');
      ledgerMigrationCheck($row['active'] === '1', 'active');
      ledgerMigrationCheck($row['label'] === $d['label'], 'label');
      ledgerMigrationCheck($row['datatype'] === $d['data_type'], 'datatype');
      ledgerMigrationCheck($row['unit'] === $d['unit'], 'unit');
      ledgerMigrationCheck(in_array($row['state'], ['entered', 'unknown', 'none'], true), 'state');
      // 予約語を判定してから可逆安全化を戻す。状態を重複指定する行は拒否する。
      $raw = end($cells);
      $extended = $d['value_state_mode'] === 'extended';
      ledgerMigrationCheck($row['state'] === 'entered' || $raw === '', 'raw');
      $row['state'] = match ($raw) {
        '__CLEAR__' => 'clear',
        '不明' => $extended ? 'unknown' : $row['state'],
        'なし' => $extended ? 'none' : $row['state'],
        default => $row['state'],
      };
      $row['raw'] = $row['state'] === 'entered' ? parkCsvLiteral($raw, $extended) : '';
      $select = $d['data_type'] === 'select' && $row['state'] === 'entered';
      if ($select && $row['option'] === '' && $row['option_label'] === '' && $row['raw'] === '') continue;
      if ($select) {
        $option = $d['options'][$row['option']] ?? null;
        ledgerMigrationCheck($option && $option['active'] && $row['option_label'] === $option['label'], 'option');
        ledgerMigrationCheck($row['raw'] === '', 'raw');
      } else {
        ledgerMigrationCheck($row['option'] === '' && $row['option_label'] === '', 'option');
      }
      $lookup->execute([$id, $fid]);
      $old = $lookup->fetch() ?: null;
      $value = $select ? $row['option'] : $row['raw'];
      if ($value === '' && $row['state'] === 'entered') continue;
      ledgerMigrationCheck($value === mb_trim($value), 'raw');
      $new = validateField(["field_$fid"=>$value, "state_$fid"=>$row['state']], $d, $old, true);
      $typeVersion = $types[$type]['version'] ?? null;
      $plan[$line] = compact('id', 'fid', 'row', 'old', 'new', 'typeVersion');
    } catch (HttpError $error) {
      $message = $error->status === 404 ? '台帳IDの対応を確認してください。' : $error->getMessage();
      throw new HttpError($error->status === 404 ? 422 : $error->status, "{$line}行目：" . $message, 'csv', $error->reason);
    }
  }
  if (!$plan) throw new HttpError(422, '移行する値を入力してください。', 'csv');
  if (!array_any($plan, fn($item) => $item['old'] !== $item['new'])) {
    throw new HttpError(422, '移行前と異なる値がありません。', 'csv');
  }
  return $plan;
}

function applyMigration(PDO $db, int $actor, string $domain, int $unit, array $plan): void
{
  $changes = $versions = [];
  foreach ($plan as $item) {
    if ($item['old'] === $item['new']) continue;
    $id = $item['id'];
    $changes[$id][$item['fid']] = $item['new'];
    $versions[$id] = (int) $item['row']['version'];
  }
  $update = $db->prepare("UPDATE facilities SET version=version+1 WHERE domain=? AND department_id=? AND id=? AND version=? AND status<>'retired'");
  foreach ($changes as $id => $fields) {
    $version = $versions[$id];
    $update->execute([$domain, $unit, $id, $version]);
    if (!$update->rowCount()) throw new HttpError(409, '台帳版が異なります。', 'csv', 'VERSION_CONFLICT');
    writeLedgerValues($db, 'facility', $id, $fields);
    audit($db, $actor, 'fields.update', $id, [
      'entity' => 'facility', 'department_id' => $unit, 'facility_id' => $id, 'domain' => $domain,
      'before' => ['version' => $version], 'after' => ['version' => $version + 1],
      'field_ids' => array_keys($fields), 'source' => 'migration',
    ]);
  }
}

function processLedgerMigration(PDO $db, bool $post, array $actor, array &$view): mixed
{
  $scopes = migrationScopes($db, $actor);
  if (!$scopes) throw new HttpError(403, '台帳のCSV更新権限が必要です。');
  $view['masterState'] = [];
  $view['migrationScopes'] = $scopes;
  if (!$post) {
    $view['migrationSaved'] = !empty($_SESSION['migrationSaved']);
    unset($_SESSION['migrationSaved']);
    return null;
  }
  $selection = $_POST['scope'] ?? '';
  if (!is_string($selection) || !isset($scopes[$selection])) throw new HttpError(403, 'この所管では利用できません。');
  $view['migrationScope'] = $selection;
  [$domain, $department] = explode(':', $selection);
  $unit = (int) $department;
  $action = $_POST['action'] ?? '';
  $csv = $_POST['csv'] ?? '';
  if (!is_string($csv) || !mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0") || strlen($csv) > 262144) {
    throw new HttpError(422, 'UTF-8のCSVを256 KiB以内で指定してください。', 'csv');
  }
  $view['migrationCsv'] = $csv = normalizeParkCsv($csv);
  $user = $actor['id'];
  $rows = [];
  if (in_array($action, ['preview', 'apply'], true)) {
    try {
      $rows = migrationRows($csv);
    } catch (HttpError $error) {
      $rows = $error;
    }
  }
  $authorize = function () use ($db, $user, $domain, $unit) {
    $actor = currentUser($db);
    requireMasterAdmin($db, $actor);
    if ($actor['id'] !== $user) throw new HttpError(403, '利用者を確認してください。');
    return ledgerCsvAccess($db, $user, $unit, false, $domain);
  };
  if (in_array($action, ['catalog', 'export'], true)) {
    [$file, $count, $version] = readSnapshot($db, function () use ($db, $authorize, $domain, $unit, $action) {
      $authorize();
      return [...migrationExport($db, $domain, $unit, $action === 'catalog'), $db->query('PRAGMA data_version')->fetchColumn()];
    });
    transaction($db, function () use ($db, $authorize, $version, $user, $domain, $unit, $action, $count) {
      $authorize();
      // 別接続からの変更があれば、所管や非表示設定が変わった可能性があるため返さない。
      if ($db->query('PRAGMA data_version')->fetchColumn() !== $version) {
        throw new HttpError(409, '出力中にデータが更新されました。再度出力してください。', reason: 'VERSION_CONFLICT');
      }
      audit($db, $user, 'migration.export', null, ['domain' => $domain, 'department_id' => $unit, 'kind' => $action, 'rows' => $count]);
    });
    return $file;
  }
  $process = function () use ($db, $authorize, $user, $domain, $unit, $action, $csv, $rows, &$view) {
    $access = $authorize();
    if (!in_array($action, ['preview', 'apply', 'revise', 'cancel'], true)) throw new HttpError(400, '操作を確認してください。');
    $hash = hash('sha256', serialize([$user, $domain, $unit, $csv]));
    if ($action !== 'preview') {
      $key = saveKey($_POST);
      $scope = [$user, 'value-migration', $unit, $key];
      if ($action === 'apply' && priorSave($db, $scope, $hash, $domain) !== null) {
        // 保存で版は進んでいるため、受付済みの入力から現在の所管だけを照合する。
        $column = array_search('id', array_keys(MIGRATION_COLUMNS), true);
        if ($rows instanceof HttpError) throw $rows;
        $ids = array_unique(array_column($rows, $column));
        $query = $db->prepare('SELECT count(*) FROM facilities WHERE domain=? AND department_id=? AND id IN (SELECT value FROM json_each(?))');
        $query->execute([$domain, $unit, json_encode(array_values($ids), JSON_THROW_ON_ERROR)]);
        if ((int) $query->fetchColumn() !== count($ids)) throw new HttpError(404, '対象が見つかりません。');
        return null;
      }
      $preview = $_SESSION['migrationPreview'] ?? null;
      if (!$preview || $preview['key'] !== $key || $preview['hash'] !== $hash) {
        throw new HttpError(409, '差分を確認し直してください。', 'csv', 'VERSION_CONFLICT');
      }
      if ($action !== 'apply') {
        unset($_SESSION['migrationPreview']);
        if ($action === 'cancel') $view['migrationCsv'] = '';
        return null;
      }
    }
    try {
      if ($rows instanceof HttpError) throw $rows;
      $plan = migrationPlan($db, $domain, $access, $rows);
      $proof = hash('sha256', serialize([$access, $plan]));
      if ($action === 'preview') {
        $key = $view['migrationKey'] = newKey();
        $view['migrationPlan'] = $plan;
        $_SESSION['migrationPreview'] = compact('key', 'hash', 'proof');
        return null;
      }
      if ($proof !== $preview['proof']) throw new HttpError(409, '権限または移行先が変わりました。差分を確認し直してください。', 'csv', 'VERSION_CONFLICT');
    } catch (HttpError $error) {
      return $error;
    }
    applyMigration($db, $user, $domain, $unit, $plan);
    recordSave($db, $scope, $hash, reset($plan)['id'], $domain);
    return null;
  };
  $result = $action === 'apply' ? transaction($db, $process) : readSnapshot($db, $process);
  if ($result instanceof HttpError) {
    transaction($db, fn() => audit($db, $user, 'migration.rejected', null,
      ['domain' => $domain, 'department_id' => $unit, 'reason' => $result->reason]));
    throw $result;
  }
  if ($action === 'apply') {
    unset($_SESSION['migrationPreview']);
    $_SESSION['migrationSaved'] = true;
  }
  return $result;
}
