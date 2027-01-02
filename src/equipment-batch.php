<?php
declare(strict_types=1);

require_once __DIR__ . '/equipment-csv.php';

function equipmentBatchRows(array $input): array
{
  $allowed = ['page', 'csrf', 'key', 'department_id', 'id', 'q', 'layout', 'action', isset($input['csv']) ? 'csv' : 'rows'];
  foreach ($input as $key => $value) {
    if (!in_array($key, $allowed, true) || !is_string($value)) {
      throw new HttpError(422, '新設の表入力に必要な項目だけを送信してください。');
    }
  }
  if (isset($input['csv'])) return ['csv' => $input['csv']];
  $rows = json_decode($input['rows'] ?? '', false, 5);
  if (!is_array($rows) || !$rows || count($rows) > 50) {
    throw new HttpError(422, '新設する設備を1～50行で入力してください。', 'rows');
  }
  $fields = ['name', 'quantity', 'type_master_id', 'type_version', 'management_no', 'note', 'installed_on'];
  foreach ($rows as $index => $object) {
    $line = $index + 1;
    if (!is_object($object)) {
      throw new HttpError(422, "{$line}行目：設備の入力形式を確認してください。", "row_{$line}_name");
    }
    $row = (array) $object;
    foreach ($row as $key => $value) {
      if (!in_array($key, $fields, true) && !preg_match('/\A(field|state|revision|datatype)_[1-9][0-9]*\z/', (string) $key)) {
        throw new HttpError(422, "{$line}行目：新設で指定できない項目があります。", "row_{$line}_name");
      }
      if (!is_string($value)) {
        throw new HttpError(422, "{$line}行目：入力値の形式を確認してください。", "row_{$line}_$key");
      }
    }
    ksort($row);
    $rows[$index] = $row;
  }
  return $rows;
}

function equipmentBatchFields(PDO $db, int $user, array $definitions, int $type, array $row): array
{
  // 単件の非JSフォームと異なり、別種別の空欄や版情報も受け付けない。
  foreach ($row as $key => $value) {
    if (!preg_match('/\A(field|state|revision|datatype)_([0-9]+)\z/', $key, $match)) continue;
    $id = $match[2];
    $definition = $definitions[$id] ?? null;
    if (!$definition) {
      throw new HttpError(409, '追加項目が利用できなくなりました。最新の設定を確認してください。', "field_$id", 'VERSION_CONFLICT');
    }
    if ($definition['target_type_id'] !== null && $definition['target_type_id'] !== $type) {
      throw new HttpError(422, 'この設備種別で使えない追加項目です。', "field_$id");
    }
  }
  // 表を開いた後に追加された必須列は、旧画面の入力漏れと区別する。
  foreach ($definitions as $id => $definition) {
    if ($definition['target_type_id'] !== null && $definition['target_type_id'] !== $type) continue;
    if (!$definition['is_required'] && !isset($row["revision_$id"]) && !isset($row["datatype_$id"])
        && !isset($row["field_$id"]) && !isset($row["state_$id"])) continue;
    if (($row["revision_$id"] ?? '') !== (string) $definition['version']
      || ($row["datatype_$id"] ?? '') !== $definition['data_type']) {
      throw new HttpError(409, '追加項目の設定を確認し直してください。', "field_$id", 'VERSION_CONFLICT',
        ['message' => $definition['label'] . '（' . MASTER_FIELD_TYPES[$definition['data_type']] . ' ' . $definition['unit'] . '、版 ' . $definition['version'] . '）']);
    }
  }
  $changes = ledgerChanges($db, $user, $definitions, $type, $row);
  if ($changes instanceof HttpError) throw $changes;
  return $changes;
}

function processEquipmentBatch(PDO $db, array $input, array $rows, bool $save, array|HttpError|null $parsed): array
{
  $user = currentUser($db)['id'];
  [$park] = equipmentContext($db, $user, ['mode' => 'new'] + $input);
  $department = $park['department_id'];
  $key = $input['key'];
  $scope = [$user, $department, $key];
  $hash = hash('sha256', serialize([$scope, $park['id'], $rows]));
  $csv = $parsed !== null ? equipmentCsvDestinations($db, $user, $department, $parsed) : null;
  $query = $db->prepare('SELECT facility_id, request_hash, saved FROM equipment_batches
    WHERE created_by=? AND department_id=? AND idempotency_key=?');
  $query->execute($scope);
  if ($prior = $query->fetch()) {
    if ($prior['facility_id'] !== $park['id']) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    if (!$save || $prior['request_hash'] !== $hash) {
      throw new HttpError(409, '受付済みの操作です。公園詳細を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    return ['saved' => $prior['saved']];
  }

  requireEquipmentDestination($park);
  $proof = ['request' => $hash, 'park' => hash('sha256', serialize($park)), 'types' => []];
  $preview = $_SESSION['equipment_previews'][$key] ?? null;
  if ($save && ($preview['request'] ?? null) !== $hash) {
    throw new HttpError(409, '登録する全行を確認し直してください。', reason: 'VERSION_CONFLICT');
  }
  if ($save && $preview['park'] !== $proof['park']) {
    throw new HttpError(409, '公園の情報が変わりました。登録先を確認し直してください。', reason: 'VERSION_CONFLICT',
      latest: ['message' => $park['department'] . ' ／ ' . $park['name']]);
  }
  $summary = [];
  if ($csv) {
    $rows = $csv['rows'];
    $proof['csv'] = hash('sha256', serialize([$csv['parks'], $csv['grant']]));
    if ($save && $preview['csv'] !== $proof['csv']) {
      throw new HttpError(409, '設置先またはCSV登録権限が変わりました。再確認してください。', 'csv', 'VERSION_CONFLICT');
    }
  }
  $types = masterCandidates($db, 'equipment_type', $department);
  $definitions = ledgerDefinitions($db, 'equipment');
  $numbers = [];
  $items = [];
  foreach ($rows as $index => $row) {
    $line = $index + ($csv ? 2 : 1);
    try {
      $destination = $park;
      if ($csv) {
        $destination = $csv['parks'][$row['park_id']];
        requireEquipmentDestination($destination);
        if ($index && $row['type_master_id'] !== $rows[0]['type_master_id']) {
          throw new HttpError(422, '設備種別ごとにCSVを分けてください。', 'type_master_id');
        }
      }
      if ($save && !isset($types[$row['type_master_id']])) {
        throw new HttpError(409, '設備種別を選び直してください。', 'type_master_id', 'VERSION_CONFLICT',
          ['message' => 'この種別は利用できません。']);
      }
      if ($csv) $row = equipmentCsvRow($row, $types, $definitions);
      $data = newEquipmentData($row, $types, false);
      $type = $data['type'];
      $master = $types[$type];
      if (!$csv && $master['version'] !== equipmentNumber($row, 'type_version', '設備種別の版')) {
        throw new HttpError(409, '設備種別が変更されました。選び直してください。', 'type_master_id', 'VERSION_CONFLICT',
          ['message' => $master['name'] . '（版 ' . $master['version'] . '）']);
      }
      if (!isset($proof['types'][$type])) {
        $schema = ['type_master_id' => hash('sha256', serialize($master))];
        foreach ($definitions as $id => $definition) {
          if ($definition['target_type_id'] === null || $definition['target_type_id'] === $type) {
            $schema["field_$id"] = hash('sha256', serialize($definition));
          }
        }
        $proof['types'][$type] = $schema;
        if ($save) {
          // 消えた列や新設された必須列は旧画面では直せない。入力検証より先に版を照合する。
          $before = $preview['types'][$type];
          $field = array_key_first(array_diff_assoc($schema, $before) + array_diff_key($before, $schema));
          if ($field !== null) {
            $latest = $master['name'];
            if ($field !== 'type_master_id') {
              // 変更後の対象種別が候補外なら、その種別に移った列名も返さない。
              $latest = isset($schema[$field]) ? $definitions[substr($field, 6)]['label'] : 'この列は利用できません。';
            }
            throw new HttpError(409, '設備種別または追加項目の設定が変わりました。最新の設定を確認してください。',
              $field, 'VERSION_CONFLICT', ['message' => $latest]);
          }
        }
      }
      $data['changes'] = $csv ? ledgerChanges($db, $user, $definitions, $type, $row)
        : equipmentBatchFields($db, $user, $definitions, $type, $row);
      if ($data['changes'] instanceof HttpError) throw $data['changes'];
      $target = $destination['id'];
      $data += equipmentDetails($db, $target, $row);
      $number = $data['number'];
      if ($number !== '') {
        if (isset($numbers[$target][$number])) {
          throw new HttpError(422, "{$numbers[$target][$number]}行目と管理番号が重複しています。", 'management_no', 'BUSINESS_DUPLICATE');
        }
        $numbers[$target][$number] = $line;
      }
      if ($save) $items[] = [$target, $data];
      elseif ($csv) $summary[] = equipmentCsvSummary($data, $destination, $master, $definitions);
    } catch (HttpError $error) {
      if ($csv) {
        $column = EQUIPMENT_CSV_KEYS[$error->field] ?? ($error->field ?: '設置先');
        $errors[] = "{$line}行目「{$column}」：" . $error->getMessage();
        if (!isset($failure) || $error->status < $failure->status) $failure = $error;
        continue;
      }
      throw new HttpError($error->status, "{$line}行目：" . $error->getMessage(), "row_{$line}_" . $error->field,
        $error->reason, $error->latest);
    }
  }
  if (isset($failure)) throw new HttpError($failure->status, implode("\n", $errors), 'csv', $failure->reason);
  if (!$save) {
    $_SESSION['equipment_previews'][$key] = $proof;
    $_SESSION['equipment_previews'] = array_slice($_SESSION['equipment_previews'], -10, null, true);
    return ['summary' => $summary, 'checked' => count($rows), 'park' => $park['name'], 'department' => $park['department']];
  }
  foreach ($items as [$target, $item]) {
    insertEquipment($db, $user, $department, $target, $item, 'new');
  }
  $db->prepare('INSERT INTO equipment_batches(created_by, department_id, idempotency_key, facility_id, request_hash, saved, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([...$scope, $park['id'], $hash, count($items), nowJst()]);
  $details = ['department_id' => $department, 'saved' => count($items)];
  // 受付の facility_id は操作の起点。複数公園への新設先は行ごとに設備の監査にも記録する。
  if ($csv) $details['facility_ids'] = array_keys($csv['parks']);
  else $details['facility_id'] = $park['id'];
  audit($db, $user, $csv ? 'equipment.csv_create' : 'equipment.batch_create', (int) $db->lastInsertId(), $details);
  return ['saved' => count($items)];
}

function equipmentBatchRequest(PDO $db, array $input): array
{
  $action = $input['action'] ?? '';
  if ($action === 'cancel' && isset($input['csv'])) {
    equipmentBatchRows($input);
    unset($_SESSION['equipment_previews'][saveKey($input)]);
    return ['cancelled' => true];
  }
  if (!in_array($action, ['preview', 'save'], true)) {
    throw new HttpError(400, '操作を確認してください。');
  }
  $rows = equipmentBatchRows($input);
  $key = saveKey($input);
  try {
    $parsed = isset($rows['csv']) ? equipmentCsvRows($rows['csv']) : null;
  } catch (HttpError $error) {
    $parsed = $error;
  }
  if ($action === 'preview') {
    unset($_SESSION['equipment_previews'][$key]);
    return readSnapshot($db, fn() => processEquipmentBatch($db, $input, $rows, false, $parsed));
  }
  $result = transaction($db, function () use ($db, $input, $rows, $parsed) {
    $db->exec('SAVEPOINT equipment_rows');
    try {
      return processEquipmentBatch($db, $input, $rows, true, $parsed);
    } catch (HttpError $error) {
      if (!in_array($error->status, [403, 404, 409, 422], true)) throw $error;
      $db->exec('ROLLBACK TO equipment_rows');
      if ($error->status === 422) return $error;
      $parkId = positiveId($input['id']);
      audit($db, currentUser($db)['id'], $error->status === 409 ? 'equipment.batch_conflict' : 'equipment.batch_denied', $parkId, [
        'domain' => 'park', 'department_id' => positiveId($input['department_id']), 'facility_id' => $parkId,
        'status' => $error->status, 'reason' => $error->reason, 'field' => $error->field,
      ]);
      return $error;
    }
  });
  unset($_SESSION['equipment_previews'][$key]);
  if ($result instanceof HttpError) throw $result;
  return $result;
}
