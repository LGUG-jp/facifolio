<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function facilityImportCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('施設取込の移行検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0016') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0),('viewer',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1),(2,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(1,1,'facility','staff'),(2,1,'facility','viewer');
  UPDATE park_import_grants SET allowed=1;
  UPDATE facility_report_grants SET allowed=1;
  INSERT INTO park_import_mappings(user_id,department_id,columns_json,revision) VALUES (1,1,'{}','import');
  INSERT INTO park_report_columns(user_id,department_id,columns_json,revision) VALUES (1,1,'{}','park');
  INSERT INTO facility_report_columns(user_id,department_id,columns_json,revision) VALUES (1,1,'{}','facility')");
$backup = tempnam(sys_get_temp_dir(), 'facility-import-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_import BEFORE INSERT ON schema_migrations WHEN NEW.version='0016_facility_import.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    facilityImportCheck(str_contains($e->getMessage(), 'stop'));
  }
  facilityImportCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name GLOB '*facility_import*'")->fetchColumn());
  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  facilityImportCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  facilityImportCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0015_facility_report.sql');
  migrate($db);
  facilityImportCheck($db->query('SELECT user_id,allowed FROM facility_import_grants')->fetchAll(PDO::FETCH_KEY_PAIR) === [1 => 0]);
  $db->exec("UPDATE facility_import_grants SET allowed=1;
    INSERT INTO facility_import_mappings(user_id,department_id,type_id,columns_json,revision)
      VALUES (1,1,0,'{}','none'),(1,1,1,'{}','first');
    INSERT INTO facility_imports(created_by,department_id,idempotency_key,request_hash,ids_json,created_at)
      VALUES (1,1,'key','receipt','[7]','2026-01-02')");
  migrate($db);
  facilityImportCheck($db->query('SELECT count(*) FROM facility_import_mappings')->fetchColumn() === 2);
  facilityImportCheck($db->query('SELECT allowed FROM facility_import_grants')->fetchColumn() === 1);
  facilityImportCheck($db->query('SELECT allowed FROM facility_report_grants')->fetchColumn() === 1);
  facilityImportCheck($db->query('SELECT revision FROM facility_report_columns')->fetchColumn() === 'facility');
  facilityImportCheck($db->query('SELECT revision FROM park_report_columns')->fetchColumn() === 'park');
  $db->exec("UPDATE user_department_roles SET role='viewer' WHERE user_id=1 AND domain='facility'");
  facilityImportCheck(!$db->query('SELECT 1 FROM facility_import_mappings')->fetchColumn());
  facilityImportCheck(!$db->query('SELECT 1 FROM facility_import_grants')->fetchColumn());
  $db->exec("UPDATE user_department_roles SET role='staff' WHERE user_id=1 AND domain='facility'");
  facilityImportCheck($db->query('SELECT allowed FROM facility_import_grants')->fetchColumn() === 0);
  facilityImportCheck($db->query('SELECT ids_json FROM facility_imports')->fetchColumn() === '[7]');
  facilityImportCheck($db->query('SELECT revision FROM park_import_mappings')->fetchColumn() === 'import');
  facilityImportCheck($db->query('SELECT allowed FROM park_import_grants')->fetchColumn() === 1);
  facilityImportCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "facility-import-migration: $checks 件検証\n";
