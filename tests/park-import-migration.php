<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function importCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('公園CSV新規取込の移行検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0014') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0),('viewer',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1),(2,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(2,1,'park','viewer');
  UPDATE park_csv_grants SET allowed=1;
  UPDATE park_report_grants SET allowed=1;
  INSERT INTO park_csv_mappings(user_id,department_id,columns_json,revision) VALUES (1,1,'{}','update');
  INSERT INTO park_report_columns(user_id,department_id,columns_json,revision) VALUES (1,1,'[]','report');
  INSERT INTO park_csv_updates(created_by,department_id,idempotency_key,request_hash,updated,created_at)
    VALUES (1,1,'key','update-hash',1,'2026-01-01')");
$backup = tempnam(sys_get_temp_dir(), 'import-db-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_import BEFORE INSERT ON schema_migrations WHEN NEW.version='0014_park_import.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    importCheck(str_contains($e->getMessage(), 'stop'));
  }
  importCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name GLOB '*park_import*'")->fetchColumn());
  importCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0013_park_report.sql');
  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  importCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  importCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0013_park_report.sql');
  migrate($db);
  importCheck($db->query('SELECT user_id,allowed FROM park_import_grants')->fetchAll(PDO::FETCH_KEY_PAIR) === [1 => 0]);
  importCheck(!$db->query('SELECT 1 FROM park_import_mappings')->fetchColumn());
  $revision = $db->query('SELECT revision FROM park_import_grants')->fetchColumn();
  $db->exec("UPDATE park_import_grants SET allowed=1;
    INSERT INTO park_import_mappings(user_id,department_id,columns_json,revision) VALUES (1,1,'{}','import');
    INSERT INTO park_imports(created_by,department_id,idempotency_key,request_hash,ids_json,created_at)
      VALUES (1,1,'key','import-hash','[3,7]','2026-01-02')");
  migrate($db);
  $db->exec("UPDATE user_department_roles SET role='staff' WHERE user_id=1");
  importCheck($db->query('SELECT allowed FROM park_import_grants')->fetchColumn() === 1);
  importCheck($db->query('SELECT revision FROM park_import_mappings')->fetchColumn() === 'import');
  importCheck($db->query('SELECT revision FROM park_csv_mappings')->fetchColumn() === 'update');
  importCheck($db->query('SELECT revision FROM park_report_columns')->fetchColumn() === 'report');
  importCheck($db->query('SELECT allowed FROM park_csv_grants')->fetchColumn() === 1);
  importCheck($db->query('SELECT allowed FROM park_report_grants')->fetchColumn() === 1);
  importCheck($db->query('SELECT request_hash FROM park_csv_updates')->fetchColumn() === 'update-hash');

  $db->exec("UPDATE user_department_roles SET role='viewer' WHERE user_id=1");
  importCheck(!$db->query('SELECT 1 FROM park_import_grants')->fetchColumn());
  importCheck(!$db->query('SELECT 1 FROM park_import_mappings')->fetchColumn());
  $db->exec("UPDATE user_department_roles SET role='staff' WHERE user_id=1");
  importCheck($db->query('SELECT allowed FROM park_import_grants')->fetchColumn() === 0);
  importCheck($db->query('SELECT revision FROM park_import_grants')->fetchColumn() !== $revision);
  $db->exec('UPDATE park_import_grants SET allowed=1; UPDATE memberships SET active=0 WHERE user_id=1');
  importCheck(!$db->query('SELECT 1 FROM park_import_grants')->fetchColumn());
  $db->exec("UPDATE memberships SET active=1 WHERE user_id=1;
    INSERT INTO user_department_roles VALUES (1,1,'park','staff')");
  importCheck($db->query('SELECT allowed FROM park_import_grants')->fetchColumn() === 0);
  importCheck($db->query("SELECT ids_json FROM park_imports WHERE idempotency_key='key'")->fetchColumn() === '[3,7]');
  try {
    $db->exec("INSERT INTO park_imports(created_by,department_id,idempotency_key,request_hash,ids_json,created_at)
      VALUES (1,1,'key','other-hash','[9]','2026-01-03')");
    throw new RuntimeException('同じ受付キーで二重登録されました。');
  } catch (PDOException $e) {
    importCheck(str_contains($e->getMessage(), 'UNIQUE constraint failed: park_imports.'));
  }
  importCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "park-import-migration: $checks 件検証\n";
