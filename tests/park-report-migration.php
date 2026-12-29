<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function reportCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('帳票CSVの検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0013') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0),('viewer',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1),(2,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(2,1,'park','viewer');
  UPDATE park_csv_grants SET allowed=1;
  INSERT INTO park_csv_mappings(user_id,department_id,columns_json,revision) VALUES (1,1,'{}','original')");
$backup = tempnam(sys_get_temp_dir(), 'report-db-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_report BEFORE INSERT ON schema_migrations WHEN NEW.version='0013_park_report.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    reportCheck(str_contains($e->getMessage(), 'stop'));
  }
  reportCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name LIKE 'park_report_%'")->fetchColumn());
  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  reportCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  reportCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0012_park_csv.sql');
  migrate($db);
  migrate($db);
  reportCheck($db->query('SELECT revision FROM park_csv_mappings')->fetchColumn() === 'original');
  reportCheck($db->query('SELECT allowed FROM park_csv_grants')->fetchColumn() === 1);
  reportCheck($db->query('SELECT user_id,allowed FROM park_report_grants')->fetchAll(PDO::FETCH_KEY_PAIR) === [2 => 0]);
  $db->exec("UPDATE park_report_grants SET allowed=1;
    UPDATE user_department_roles SET role='staff' WHERE user_id=2;
    UPDATE user_department_roles SET role='viewer' WHERE user_id=2");
  reportCheck(!ledgerReportAllowed($db, 2, 1, 'viewer', 'park'));
  reportCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}

foreach (["'abc", '=1', '＝1', '　＋1', "\u{200B}@test", '+2', '-10', '@name', "\t文字", "\r文字", '__CLEAR__', '不明', 'なし'] as $value) {
  $encoded = parkReportText($value, true);
  reportCheck($encoded === "'" . $value && parkCsvLiteral($encoded, true) === $value);
}
echo "park-report-migration: $checks 件検証\n";
