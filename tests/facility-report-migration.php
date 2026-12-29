<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function facilityReportCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('施設帳票の移行検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0015') break;
  $db->exec(file_get_contents($file));
  $previous = basename($file);
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([$previous, nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('viewer',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','viewer'),(1,1,'facility','viewer');
  UPDATE park_report_grants SET allowed=1;
  INSERT INTO park_report_columns(user_id,department_id,columns_json,revision)
    VALUES (1,1,'{\"name\":\"公園用\"}','original')");
$backup = tempnam(sys_get_temp_dir(), 'facility-report-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER stop_migration BEFORE INSERT ON schema_migrations WHEN NEW.version='0015_facility_report.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行の失敗を検出できませんでした。');
  } catch (PDOException $e) {
    facilityReportCheck(str_contains($e->getMessage(), 'stop'));
  }
  facilityReportCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name LIKE 'facility_report_%'")->fetchColumn());
  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  facilityReportCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  facilityReportCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === $previous);
  migrate($db);
  migrate($db);
  facilityReportCheck($db->query('SELECT revision,columns_json FROM park_report_columns')->fetch(PDO::FETCH_NUM)
    === ['original', '{"name":"公園用"}']);
  facilityReportCheck($db->query('SELECT allowed FROM park_report_grants')->fetchColumn() === 1);
  facilityReportCheck($db->query('SELECT count(*) FROM facility_report_columns')->fetchColumn() === 0);
  facilityReportCheck($db->query('SELECT allowed FROM facility_report_grants')->fetchColumn() === 0);
  $db->exec("UPDATE facility_report_grants SET allowed=1;
    UPDATE user_department_roles SET role='staff' WHERE domain='facility';
    UPDATE user_department_roles SET role='viewer' WHERE domain='facility'");
  facilityReportCheck($db->query('SELECT allowed FROM facility_report_grants')->fetchColumn() === 0);
  facilityReportCheck($db->query('SELECT allowed FROM park_report_grants')->fetchColumn() === 1);
  facilityReportCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "facility-report-migration: $checks 件検証\n";
