<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function recordMigrationCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('光熱費明細の移行検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

function rejectRecordChange(PDO $db, string $sql, string $reason): void
{
  try {
    $db->exec($sql);
    throw new RuntimeException('制約違反を拒否できませんでした。' . $sql);
  } catch (PDOException $e) {
    recordMigrationCheck($e->getCode() === '23000' && str_contains($e->getMessage(), $reason));
  }
}

function previousUtilityData(PDO $db): array
{
  return [
    $db->query('SELECT * FROM utility_contracts ORDER BY id')->fetchAll(PDO::FETCH_NUM),
    $db->query('SELECT * FROM utility_readings ORDER BY contract_id,billing_ym')->fetchAll(PDO::FETCH_NUM),
    $db->query('SELECT * FROM utility_receipts ORDER BY contract_id')->fetchAll(PDO::FETCH_NUM),
    $db->query('SELECT * FROM repair_facility_history ORDER BY facility_id,effective_from')->fetchAll(PDO::FETCH_NUM),
  ];
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0019') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at) VALUES
    ('park',1,'中央','中央',1,'2020-04-01'),('facility',1,'中央','中央',1,'2020-04-01');
  INSERT INTO utility_contracts(facility_id,utility_type,manager,effective_from,created_by,created_at) VALUES
    (1,'electricity','甲','2026-03-01',1,'2026-03-01'),(1,'electricity','乙','2026-03-01',1,'2026-03-01'),
    (2,'water','丙','2026-03-01',1,'2026-03-01'),(1,'electricity','丁','2026-03-01',1,'2026-03-01');
  INSERT INTO utility_readings VALUES (1,'2026-03','2026-03-31',2,1,'2026-04-01'),
    (1,'2026-04','2026-04-01',1,1,'2026-04-01'),(2,'2026-03','2026-03-31',1,1,'2026-04-01'),
    (3,'2026-03','2026-03-31',1,1,'2026-04-01');
  INSERT INTO utility_receipts VALUES (1,'park',1,'key','first',1,1800000000),(1,'facility',1,'key','second',3,1800000000)");
$before = previousUtilityData($db);
$backup = tempnam(sys_get_temp_dir(), 'utility-record-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_record BEFORE INSERT ON schema_migrations WHEN NEW.version='0019_utility_records.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    recordMigrationCheck(str_contains($e->getMessage(), 'stop'));
  }
  recordMigrationCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name IN
    ('utility_records','utility_contract_target','utility_reading_date')")->fetchColumn());
  recordMigrationCheck(previousUtilityData($db) === $before);

  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  recordMigrationCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  recordMigrationCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0018_park_attachments.sql');
  recordMigrationCheck(previousUtilityData($db) === $before);
  migrate($db);
  recordMigrationCheck(previousUtilityData($db) === $before);
  recordMigrationCheck($db->query('SELECT count(*) FROM utility_records')->fetchColumn() === 0);

  $insert = 'INSERT INTO utility_records(facility_id,utility_type,contract_id,billing_ym,reading_date,
    usage_state,usage_amount,amount_yen,manager,facility_name,department_id_at_event,department_name_at_event,
    type_unset_at_event,snapshot_source,created_by,created_at) VALUES ';
  $decimal = '1.' . str_repeat('0', 97) . '7';
  $march = "(1,'electricity',1,'2026-03','2026-03-31','measured','$decimal',NULL,'甲','中央',1,'架空課',1,'historical',1,'2026-04-01')";
  $db->exec($insert . $march . ",
    (1,'electricity',1,'2026-04','2026-04-01','measured','0',0,'甲','中央',1,'架空課',1,'historical',1,'2026-04-01'),
    (1,'electricity',2,'2026-03','2026-03-31','unknown',NULL,500,'乙','中央',NULL,NULL,0,'unknown',1,'2026-04-01'),
    (2,'water',3,'2026-03','2026-03-31','no_bill',NULL,NULL,'丙','中央',1,'架空課',1,'historical',1,'2026-04-01')");
  rejectRecordChange($db, $insert . $march, 'UNIQUE');
  foreach (['facility_id=2', "utility_type='water'", 'contract_id=4', "billing_ym='2026-05'",
    "reading_date='2026-03-30'", 'created_by=99', 'department_id_at_event=99'] as $change) {
    rejectRecordChange($db, "UPDATE utility_records SET $change WHERE id=1", 'FOREIGN KEY');
  }
  foreach (['NULL', "''", "'-1'", "'.1'", "'1.'", "'1.2.3'", "'1e2'", "'1'||char(0)||'2'", "'{$decimal}0'", "X'31'"] as $value) {
    rejectRecordChange($db, "UPDATE utility_records SET usage_amount=$value WHERE id=1", 'CHECK');
  }
  foreach (["usage_state='other'", "usage_state='unknown'", "usage_state='no_bill'", 'amount_yen=-1',
    'amount_yen=1.5', "snapshot_source='other'", "type_name_at_event='矛盾'", "record_status='other'", 'version=0'] as $change) {
    rejectRecordChange($db, "UPDATE utility_records SET $change WHERE id=1", 'CHECK');
  }
  rejectRecordChange($db, 'UPDATE utility_records SET amount_yen=0 WHERE id=4', 'CHECK');
  rejectRecordChange($db, "UPDATE utility_contracts SET utility_type='water' WHERE id=1", 'FOREIGN KEY');
  rejectRecordChange($db, 'UPDATE utility_contracts SET facility_id=2 WHERE id=1', 'FOREIGN KEY');
  $reading = "WHERE contract_id=1 AND billing_ym='2026-03'";
  rejectRecordChange($db, "DELETE FROM utility_readings $reading", 'FOREIGN KEY');
  rejectRecordChange($db, "UPDATE utility_readings SET reading_date='2026-03-30' $reading", 'FOREIGN KEY');

  $db->exec("UPDATE facilities SET name='改称後' WHERE id=1;
    UPDATE departments SET name='新課' WHERE id=1;
    UPDATE utility_contracts SET manager='新管理者' WHERE id=1");
  migrate($db);
  recordMigrationCheck($db->query('SELECT usage_state,usage_amount,amount_yen FROM utility_records ORDER BY id')->fetchAll(PDO::FETCH_NUM)
    === [['measured',$decimal,null],['measured','0',0],['unknown',null,500],['no_bill',null,null]]);
  recordMigrationCheck($db->query('SELECT facility_name,department_name_at_event,manager,snapshot_source FROM utility_records WHERE id=1')
    ->fetch(PDO::FETCH_NUM) === ['中央','架空課','甲','historical']);
  $db->exec("UPDATE utility_records SET record_status='void' WHERE id=1");
  $db->exec($insert . $march);
  rejectRecordChange($db, "UPDATE utility_records SET record_status='active' WHERE id=1", 'UNIQUE');
  recordMigrationCheck($db->query("SELECT record_status FROM utility_records $reading ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)
    === ['void','active']);
  recordMigrationCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "utility-record-migration: $checks 件検証\n";
