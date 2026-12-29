<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function batchMigrationCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('光熱費一括登録の移行検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

function previousBatchData(PDO $db): array
{
  return [
    $db->query('SELECT * FROM utility_records ORDER BY id')->fetchAll(PDO::FETCH_NUM),
    $db->query('SELECT * FROM user_department_roles ORDER BY user_id,department_id,domain')->fetchAll(PDO::FETCH_NUM),
    $db->query('SELECT * FROM work_batch_grants ORDER BY user_id,department_id')->fetchAll(PDO::FETCH_NUM),
  ];
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0020') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0),('viewer',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01'),('別課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1),(2,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(1,1,'facility','staff'),(2,1,'park','viewer');
  UPDATE work_batch_grants SET allowed=1;
  INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('park',1,'中央','中央',1,'2020-04-01');
  INSERT INTO utility_contracts(facility_id,utility_type,manager,effective_from,created_by,created_at)
    VALUES (1,'electricity','甲','2026-03-01',1,'2026-03-01');
  INSERT INTO utility_readings VALUES (1,'2026-03','2026-03-31',1,1,'2026-04-01');
  INSERT INTO utility_records(facility_id,utility_type,contract_id,billing_ym,reading_date,
    usage_state,usage_amount,amount_yen,manager,facility_name,department_id_at_event,department_name_at_event,
    type_unset_at_event,snapshot_source,created_by,created_at)
    VALUES (1,'electricity',1,'2026-03','2026-03-31','measured','0.5',0,'甲','中央',1,'架空課',1,'historical',1,'2026-04-01')");
$before = previousBatchData($db);
$backup = tempnam(sys_get_temp_dir(), 'utility-batch-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_batch BEFORE INSERT ON schema_migrations WHEN NEW.version='0020_utility_batches.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    batchMigrationCheck(str_contains($e->getMessage(), 'stop'));
  }
  batchMigrationCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name IN
    ('utility_batch_grants','utility_batches','start_utility_batch_scope','change_utility_batch_scope')")->fetchColumn());
  batchMigrationCheck(previousBatchData($db) === $before);

  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  batchMigrationCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  batchMigrationCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0019_utility_records.sql');
  batchMigrationCheck(previousBatchData($db) === $before);
  migrate($db);
  batchMigrationCheck(previousBatchData($db) === $before);
  batchMigrationCheck($db->query('SELECT user_id,department_id,domain,allowed FROM utility_batch_grants ORDER BY domain')
    ->fetchAll(PDO::FETCH_NUM) === [[1,1,'facility',0],[1,1,'park',0]]);
  batchMigrationCheck($db->query('SELECT count(*) FROM utility_batches')->fetchColumn() === 0);
  $insert = 'INSERT INTO utility_batches(created_by,domain,department_id,idempotency_key,request_hash,saved,created_at,targets_json) VALUES ';
  $db->exec($insert . "(1,'park',1,'key','a',2,'2026-04-01','{}'),(1,'facility',1,'key','b',1,'2026-04-01','{}'),
    (1,'park',2,'key','c',1,'2026-04-01','{}'),(2,'park',1,'key','d',1,'2026-04-01','{}')");
  try {
    $db->exec($insert . "(1,'park',1,'key','different',3,'2026-04-02','{}')");
    throw new RuntimeException('同一範囲の受付キーの重複を拒否できませんでした。');
  } catch (PDOException $e) {
    batchMigrationCheck($e->getCode() === '23000' && str_contains($e->getMessage(), 'UNIQUE'));
  }
  $db->exec("UPDATE utility_batch_grants SET allowed=1 WHERE domain='facility';
    DELETE FROM user_department_roles WHERE user_id=1 AND domain='park'");
  migrate($db);
  batchMigrationCheck($db->query('SELECT domain,allowed FROM utility_batch_grants')->fetchAll(PDO::FETCH_NUM) === [['facility',1]]);
  batchMigrationCheck($db->query('SELECT request_hash,saved FROM utility_batches ORDER BY id')->fetchAll(PDO::FETCH_NUM)
    === [['a',2],['b',1],['c',1],['d',1]]);
  batchMigrationCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "utility-batch-migration: $checks 件検証\n";
