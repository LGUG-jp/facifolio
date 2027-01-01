<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function utilityMigrationCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('光熱費の移行検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

function utilityReject(PDO $db, string $sql, string $reason): void
{
  try {
    $db->exec($sql);
    throw new RuntimeException('制約違反を拒否できませんでした。' . $sql);
  } catch (PDOException $e) {
    utilityMigrationCheck($e->getCode() === '23000' && str_contains($e->getMessage(), $reason));
  }
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0017') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'facility','staff');
  UPDATE facility_import_grants SET allowed=1;
  INSERT INTO facility_import_mappings(user_id,department_id,type_id,columns_json,revision) VALUES (1,1,0,'{}','old');
  INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('park',1,'中央','中央',1,'2020-04-01'),('facility',1,'中央','中央',1,'2020-04-01');
  INSERT INTO feature_limits VALUES ('park','equipment',1),('park','inspection',NULL),('park','work_log',1),
    ('facility','ledger',1),('facility','repair',NULL),('facility','repair',1)");
$scopes = 'SELECT domain,feature,department_id FROM feature_limits ORDER BY domain,feature,department_id';
$limits = $db->query($scopes)->fetchAll(PDO::FETCH_NUM);
$backup = tempnam(sys_get_temp_dir(), 'utility-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_utility BEFORE INSERT ON schema_migrations WHEN NEW.version='0017_utility_contracts.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    utilityMigrationCheck(str_contains($e->getMessage(), 'stop'));
  }
  utilityMigrationCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name GLOB 'utility_*'")->fetchColumn());
  utilityMigrationCheck($db->query($scopes)->fetchAll(PDO::FETCH_NUM) === $limits);
  utilityReject($db, "INSERT INTO feature_limits VALUES ('park','utility',NULL)", 'CHECK');

  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  utilityMigrationCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  utilityMigrationCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0016_facility_import.sql');
  migrate($db);
  $limits[] = ['park','budget',null];
  $limits[] = ['facility','budget',null];
  $limits[] = ['park','maintenance',null];
  $limits[] = ['facility','maintenance',null];
  $limits[] = ['park','projects',null];
  $limits[] = ['facility','projects',null];
  sort($limits);
  utilityMigrationCheck($db->query($scopes)->fetchAll(PDO::FETCH_NUM) === $limits);
  utilityMigrationCheck($db->query('SELECT allowed FROM facility_import_grants')->fetchColumn() === 1);
  utilityMigrationCheck($db->query('SELECT revision FROM facility_import_mappings')->fetchColumn() === 'old');
  utilityMigrationCheck($db->query('SELECT domain,name FROM facilities ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR)
    === ['park' => '中央', 'facility' => '中央']);

  $db->exec("INSERT INTO feature_limits VALUES ('park','utility',NULL),('facility','utility',1);
    INSERT INTO utility_contracts(facility_id,utility_type,manager,effective_from,effective_to,created_by,created_at) VALUES
      (1,'electricity','甲','2026-02-01','2026-02-15',1,'2026-02-01'),
      (1,'electricity','乙','2026-02-01',NULL,1,'2026-02-01'),
      (2,'water','丙','2026-02-15',NULL,1,'2026-02-01');
    INSERT INTO utility_readings VALUES (1,'2026-02','2026-02-14',1,1,'2026-02-15'),
      (2,'2026-02','2026-02-14',1,1,'2026-02-15'),(3,'2026-02','2026-02-15',1,1,'2026-02-15');
    INSERT INTO utility_receipts VALUES (1,'park',1,'key','first',1,1800000000),(1,'facility',1,'key','second',3,1800000000)");
  utilityReject($db, "INSERT INTO feature_limits VALUES ('park','utility',NULL)", 'UNIQUE');
  utilityReject($db, "INSERT INTO feature_limits VALUES ('facility','utility',1)", 'UNIQUE');
  utilityReject($db, "INSERT INTO feature_limits VALUES ('park','unknown',1)", 'CHECK');
  utilityReject($db, 'UPDATE utility_contracts SET id=7 WHERE id=1', 'utility contract id');
  utilityReject($db, "UPDATE utility_contracts SET utility_type='gas' WHERE id=1", 'CHECK');
  utilityReject($db, "UPDATE utility_contracts SET effective_to='2026-02-30' WHERE id=2", 'CHECK');
  utilityReject($db, "INSERT INTO utility_contracts VALUES (4,1,'water','丁','2026-02-15','2026-02-15',1,'2026-02-01')", 'CHECK');
  utilityReject($db, "UPDATE utility_contracts SET effective_to='2026-02-14' WHERE id=1", 'utility reading period');
  utilityReject($db, "INSERT INTO utility_readings VALUES (3,'2026-01','2026-01-31',1,1,'2026-02-01')", 'utility reading period');
  utilityReject($db, "UPDATE utility_readings SET reading_date='2026-02-15' WHERE contract_id=1", 'utility reading period');
  utilityReject($db, "UPDATE utility_readings SET reading_date='2026-02-29' WHERE contract_id=2", 'CHECK');
  utilityReject($db, "UPDATE utility_readings SET billing_ym='2026-03' WHERE contract_id=2", 'CHECK');
  utilityReject($db, 'UPDATE utility_readings SET version=0 WHERE contract_id=2', 'CHECK');
  utilityReject($db, 'INSERT INTO utility_readings SELECT * FROM utility_readings WHERE contract_id=1', 'UNIQUE');
  utilityReject($db, 'UPDATE utility_readings SET contract_id=99 WHERE contract_id=2', 'FOREIGN KEY');
  utilityReject($db, "INSERT INTO utility_receipts VALUES (1,'park',1,'key','other',2,1800000000)", 'UNIQUE');

  migrate($db);
  utilityMigrationCheck($db->query("SELECT count(*) FROM feature_limits WHERE feature='utility'")->fetchColumn() === 2);
  utilityMigrationCheck($db->query('SELECT contract_id,reading_date FROM utility_readings ORDER BY contract_id')->fetchAll(PDO::FETCH_KEY_PAIR)
    === [1 => '2026-02-14', 2 => '2026-02-14', 3 => '2026-02-15']);
  utilityMigrationCheck($db->query('SELECT request_hash FROM utility_receipts ORDER BY contract_id')->fetchAll(PDO::FETCH_COLUMN)
    === ['first','second']);
  utilityMigrationCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "utility-migration: $checks 件検証\n";
