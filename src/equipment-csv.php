<?php
declare(strict_types=1);

const EQUIPMENT_CSV_KEYS = [
  'park_id' => '公園ID', 'management_no' => '管理番号', 'name' => '設備名',
  'type_master_id' => '設備種別ID', 'quantity' => '数量', 'installed_on' => '当初設置日', 'note' => '備考',
];

function equipmentCsvGrant(PDO $db, int $user, int $department): ?array
{
  $park = ledgerCsvGrant($db, $user, $department, true, 'park');
  $query = $db->prepare('SELECT revision FROM equipment_import_grants WHERE user_id=? AND department_id=? AND allowed=1');
  $query->execute([$user, $department]);
  $equipment = $query->fetchColumn();
  return $park && $equipment ? [$park, $equipment] : null;
}

function equipmentCsvRows(string $csv): array
{
  if (strlen($csv) > 262144 || !mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
    throw new HttpError(422, 'UTF-8のCSVを256 KiB以内で指定してください。', 'csv');
  }
  $lines = parkCsvRecords(normalizeParkCsv($csv));
  $headers = parkCsvHeaders($lines[0]);
  $keys = [];
  foreach ($headers as $header) {
    $key = array_search($header, EQUIPMENT_CSV_KEYS, true);
    if ($key === false && !preg_match('/\Afield_[1-9][0-9]*\z/', $header)) {
      throw new HttpError(422, "「{$header}」は設備新設の列ではありません。", 'csv');
    }
    $keys[] = $key === false ? $header : $key;
  }
  $missing = array_diff(array_slice(EQUIPMENT_CSV_KEYS, 0, 5), $headers);
  if ($missing) throw new HttpError(422, '必要な見出しがありません。' . implode('、', $missing), 'csv');
  $rows = [];
  foreach (parkCsvRows($lines, count($keys)) as $cells) $rows[] = array_combine($keys, $cells);
  return $rows;
}

// 受付済み再送でも全設置先を再認可し、権限確認前には解析エラーを返さない。
function equipmentCsvDestinations(PDO $db, int $user, int $department, array|HttpError $rows): array
{
  $grant = equipmentCsvGrant($db, $user, $department)
    ?? throw new HttpError(403, '公園と設備のCSV新規登録権限が必要です。');
  if ($rows instanceof HttpError) throw $rows;
  $access = domainAccess($db, $user, 'park', 'equipment');
  $parks = $errors = [];
  foreach ($rows as $index => $row) {
    $line = $index + 2;
    try {
      $id = equipmentNumber($row, 'park_id', '公園ID');
      $parks[$id] ??= editablePark($db, $access, $department, $id);
    } catch (HttpError $error) {
      $errors[] = "{$line}行目の公園IDを確認してください。";
      if (!isset($failure) || $error->status < $failure->status) $failure = $error;
    }
  }
  if ($errors) throw new HttpError($failure->status, implode("\n", $errors), 'csv', $failure->reason);
  return compact('parks', 'rows', 'grant');
}

function equipmentCsvRow(array $row, array $types, array $definitions): array
{
  $type = equipmentNumber($row, 'type_master_id', '設備種別ID');
  if (!isset($types[$type])) throw new HttpError(422, '利用できる設備種別IDを指定してください。', 'type_master_id');
  foreach (array_diff_key($row, EQUIPMENT_CSV_KEYS) as $key => $_) {
    $field = $definitions[substr($key, 6)] ?? null;
    if (!$field || ($field['target_type_id'] !== null && $field['target_type_id'] !== $type)) {
      throw new HttpError(422, "{$key} はこの設備種別で利用できません。", 'csv');
    }
  }
  $input = ledgerImportInput($row, $definitions, EQUIPMENT_CSV_KEYS);
  textField($input, 'management_no', '管理番号');
  return $input;
}

function equipmentCsvSummary(array $item, array $park, array $master, array $definitions): array
{
  $fields = [];
  foreach ($item['changes'] as $id => $value) {
    $definition = $definitions[$id];
    $text = match ($value['value_state']) {
      'unknown' => '不明', 'none' => 'なし',
      default => $value['option_id'] !== null
        ? $definition['options'][$value['option_id']]['label'] . '（ID ' . $value['option_id'] . '）'
        : '入力値「' . (in_array($definition['data_type'], ['integer', 'number'], true)
          ? groupDigits($value['value_raw']) : $value['value_raw']) . '」',
    };
    $fields[] = $definition['label'] . "（field_{$id}）" . $text;
  }
  return [
    'parkId' => (string) $park['id'], 'park' => $park['name'] . '（ID ' . $park['id'] . '）',
    'cells' => [$item['number'], $item['name'], $master['name'] . '（ID ' . $item['type'] . '）',
      (string) $item['quantity'], $item['installed'], $item['note'], implode(' ／ ', $fields)],
  ];
}
