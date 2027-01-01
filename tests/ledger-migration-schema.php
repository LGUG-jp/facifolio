<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function migrationScopeCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('移行権限の検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0025') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0),('viewer',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1),(2,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(1,1,'facility','staff'),(2,1,'facility','viewer');
  UPDATE park_import_grants SET allowed=1;
  UPDATE facility_import_grants SET allowed=1;
  INSERT INTO facility_import_mappings(user_id,department_id,type_id,columns_json,revision) VALUES (1,1,0,'{}','create')");
$backup = tempnam(sys_get_temp_dir(), 'migration-scope-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_scope BEFORE INSERT ON schema_migrations WHEN NEW.version='0025_ledger_migration.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    migrationScopeCheck(str_contains($e->getMessage(), 'stop'));
  }
  migrationScopeCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name LIKE 'facility_csv%' OR name='equipment_import_grants'")->fetchColumn());
  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  migrationScopeCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  $db->exec("CREATE TRIGGER fail_history BEFORE INSERT ON schema_migrations WHEN NEW.version='0026_history_import.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('履歴移行の失敗が検出されませんでした。');
  } catch (PDOException $e) {
    migrationScopeCheck(str_contains($e->getMessage(), 'stop'));
  }
  migrationScopeCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name LIKE 'history_import_%'")->fetchColumn());
  $db->exec('DROP TRIGGER fail_history');
  migrate($db);
  migrationScopeCheck($db->query('SELECT count(*) FROM history_import_grants')->fetchColumn() === 6);
  migrationScopeCheck($db->query('SELECT sum(allowed) FROM history_import_grants')->fetchColumn() === 0);
  $db->exec("UPDATE history_import_grants SET allowed=1 WHERE feature='repair'");
  migrationScopeCheck($db->query('SELECT sum(allowed) FROM history_import_grants')->fetchColumn() === 2);
  foreach (['facility_csv_grants', 'equipment_import_grants'] as $table) {
    migrationScopeCheck($db->query("SELECT user_id,allowed FROM $table")->fetchAll(PDO::FETCH_KEY_PAIR) === [1 => 0]);
    $db->exec("UPDATE $table SET allowed=1");
  }
  migrationScopeCheck($db->query('SELECT revision FROM facility_import_mappings')->fetchColumn() === 'create');
  migrationScopeCheck(!$db->query('SELECT 1 FROM facility_csv_mappings')->fetchColumn());
  $db->exec("INSERT INTO facility_csv_mappings(user_id,department_id,type_id,columns_json,revision) VALUES (1,1,0,'{}','update');
    INSERT INTO facility_csv_updates(created_by,department_id,idempotency_key,request_hash,updated,created_at)
      VALUES (1,1,'test','hash',1,'2026-01-01')");
  migrate($db);
  migrationScopeCheck($db->query('SELECT revision FROM facility_csv_mappings')->fetchColumn() === 'update');
  $db->exec("UPDATE user_department_roles SET role='viewer' WHERE user_id=1");
  migrationScopeCheck(!$db->query('SELECT 1 FROM facility_csv_mappings')->fetchColumn());
  $db->exec("UPDATE user_department_roles SET role='staff' WHERE user_id=1");
  foreach (['facility_csv_grants', 'equipment_import_grants'] as $table) {
    migrationScopeCheck($db->query("SELECT allowed FROM $table")->fetchColumn() === 0);
  }
  migrationScopeCheck($db->query('SELECT sum(allowed) FROM history_import_grants')->fetchColumn() === 0);
  migrationScopeCheck($db->query('SELECT updated FROM facility_csv_updates')->fetchColumn() === 1);
  migrationScopeCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "ledger-migration-schema: $checks 件検証\n";
