<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

// F-15 の取込例を既存の公園編集処理に照合する。外部ファイルや実環境の DB は受け付けない。
$checks = 0;
function csvExampleCheck(bool $ok, string $message): void
{
  global $checks;
  if (!$ok) throw new RuntimeException($message);
  ++$checks;
}

function exampleRows(string $file, array $mapping): array
{
  $stream = fopen(__DIR__ . "/csv-ledger/$file.csv", 'rb');
  $headers = fgetcsv($stream, escape: '');
  csvExampleCheck(count($headers) === count($mapping) && !array_diff(array_keys($mapping), $headers),
    "$file の見出しに重複または不足があります。");
  $columns = array_map(fn($label) => $mapping[$label], $headers);
  $rows = [];
  while (($cells = fgetcsv($stream, escape: '')) !== false) {
    $rows[] = array_combine($columns, $cells);
  }
  fclose($stream);
  return $rows;
}

// この例では固定列は照合専用。追加項目のセルだけを既存の入力形式に展開する。
function exampleChanges(PDO $db, array $row): array
{
  $existing = ledgerFields($db, ['id' => 1], ['department_id' => '1', 'id' => $row['id']]);
  $park = $existing['park'];
  foreach (['version', 'management_no', 'name'] as $key) {
    if ($row[$key] !== (string) $park[$key]) {
      throw new HttpError($key === 'version' ? 409 : 422, '台帳と一致しません。', $key);
    }
  }
  $input = [];
  foreach ($row as $id => $cell) {
    if (!is_int($id)) continue;
    $d = $existing['definitions'][$id] ?? throw new HttpError(422, '対象外の項目です。', "field_$id");
    if ($cell === '') continue;
    $input["revision_$id"] = (string) $d['version'];
    $input["state_$id"] = match ($cell) {
      '__CLEAR__' => 'clear',
      '不明' => $d['value_state_mode'] === 'extended' ? 'unknown' : 'entered',
      'なし' => $d['value_state_mode'] === 'extended' ? 'none' : 'entered',
      default => 'entered',
    };
    if ($input["state_$id"] === 'entered') {
      $input["field_$id"] = $cell === "'__CLEAR__" ? '__CLEAR__' : $cell;
    }
  }
  $changes = ledgerChanges($db, 1, $existing['definitions'], $park['type_master_id'], $input, $existing);
  if ($changes instanceof HttpError) throw $changes;
  return $changes;
}

$db = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
migrate($db);
$db->exec("INSERT INTO app_settings VALUES (1,'架空市',1,1,'fixture');
  INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture');
  INSERT INTO departments(name,effective_from) VALUES ('東課','2020-01-01'),('西課','2020-01-01');
  INSERT INTO users(login,is_admin) VALUES ('staff',0);
  INSERT INTO memberships VALUES (1,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff');
  INSERT INTO facilities(id,domain,department_id,name,search_name,version,management_no,created_by,created_at) VALUES
    (101,'park',1,'中央公園','中央公園',3,'0012',1,'2025-04-01'),
    (205,'park',1,'中央公園','中央公園',3,'12',1,'2025-04-01'),
    (306,'park',2,'中央公園','中央公園',3,'0013',1,'2025-04-01');
  INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type,value_state_mode) VALUES
    (17,'code','facility','旧台帳コード','text','standard'),
    (23,'bench','facility','ベンチ数','integer','extended'),
    (31,'sign','facility','旧案内板','text','standard');
  INSERT INTO custom_field_values(facility_id,field_id,value_state,value_raw) VALUES
    (101,17,'entered','0001'),(205,17,'entered','0002');
  UPDATE custom_field_definitions SET label='案内表示',version=version+1 WHERE id=31;
  INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type)
    VALUES (45,'other','facility','旧案内板','text')");

$values = static fn() => $db->query('SELECT * FROM custom_field_values ORDER BY facility_id, field_id')->fetchAll();
$before = $values();
$mapping = json_decode(file_get_contents(__DIR__ . '/csv-ledger/columns.json'), true, flags: JSON_THROW_ON_ERROR);
csvExampleCheck(count(array_unique($mapping)) === count($mapping), '複数の列が同じ項目を指しています。');
$rows = exampleRows('update', $mapping);
csvExampleCheck(array_column($rows, 'id') === ['101','205'], '同名公園を内部IDで区別する。');
csvExampleCheck(array_column($rows, 'management_no') === ['0012','12'], '管理番号は文字列として扱う。');
$first = exampleChanges($db, $rows[0]);
$second = exampleChanges($db, $rows[1]);
csvExampleCheck(!array_key_exists(17, $first), '空欄では既存のコードを変更しない。');
csvExampleCheck(array_key_exists(17, $second) && $second[17] === null, '明示したコードだけを消去する。');
csvExampleCheck($first[23]['value_raw'] === '0' && $first[23]['value_state'] === 'entered', '0基を未入力にしない。');
csvExampleCheck($second[23]['value_state'] === 'unknown' && $second[23]['value_raw'] === null, '不明を数値にしない。');
csvExampleCheck($first[31]['value_raw'] === '東口, "緑"', '項目改名後もIDを維持し引用符を復元する。');
csvExampleCheck(!array_key_exists(45, $first) && !array_key_exists(45, $second), 'どちらの行も旧名称の別項目を更新・消去しない。');
csvExampleCheck($second[31]['value_raw'] === '__CLEAR__', '保護した消去トークンを値として扱う。');

$states = exampleChanges($db, [23 => 'なし', 31 => '不明'] + $rows[0]);
csvExampleCheck($states[23]['value_state'] === 'none' && $states[31]['value_raw'] === '不明',
  '状態を使う項目と通常の文字列項目で予約語の扱いを区別する。');

$invalid = exampleRows('reject', $mapping);
$errors = [];
foreach ($invalid as $i => $row) {
  try {
    exampleChanges($db, $row);
  } catch (HttpError $error) {
    $errors[$i + 2] = [$error->status, $error->field];
  }
}
csvExampleCheck($errors === [2 => [422,'management_no'], 3 => [409,'version'], 4 => [404,''], 5 => [422,'field_23']],
  '管理番号不一致、古い版、他所管、型不一致を各行で検出する。');
csvExampleCheck(count($invalid) === 4 && exampleChanges($db, ['management_no' => '0012'] + $invalid[0]) === [23 => $first[23]],
  '列順が変わっても管理番号を修正した行は同じベンチ数の変更になる。');
$db->exec('UPDATE custom_field_definitions SET is_active=0,version=version+1 WHERE id=31');
try {
  exampleChanges($db, $rows[0]);
  throw new RuntimeException('無効な列を同名項目に付け替えてはならない。');
} catch (HttpError $error) {
  csvExampleCheck($error->status === 422 && $error->field === 'field_31', '無効化した項目IDを特定する。');
}
$db->exec('UPDATE memberships SET active=0 WHERE user_id=1');
try {
  exampleChanges($db, $rows[0]);
  throw new RuntimeException('権限失効後に照合できてはならない。');
} catch (HttpError $error) {
  csvExampleCheck($error->status === 404, '入力後の権限失効では対象を開示しない。');
}
csvExampleCheck(count($before) === 2 && $values() === $before, '照合だけで登録値を変更しない。');
echo "csv-ledger: $checks 件検証\n";
