<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function migrationCheck(bool $result): void
{
  global $checks;
  if (!$result) throw new RuntimeException('修繕履歴の移行に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0011') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'架空会館','架空会館',1,'2020-04-01');
  INSERT INTO feature_limits VALUES ('park','inspection',NULL),('facility','ledger',1),
    ('park','work_log',NULL),('park','work_log',1);
  CREATE TRIGGER fail_repairs BEFORE INSERT ON schema_migrations WHEN NEW.version='0011_repairs.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
$scopes = 'SELECT domain,feature,department_id FROM feature_limits ORDER BY domain,feature,department_id';
$limits = $db->query($scopes)->fetchAll(PDO::FETCH_NUM);
try {
  migrate($db);
  throw new RuntimeException('移行の途中失敗を検出できません。');
} catch (PDOException $e) {
  migrationCheck(str_contains($e->getMessage(), 'stop'));
}
migrationCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name='repairs'")->fetchColumn());
migrationCheck($limits === $db->query($scopes)->fetchAll(PDO::FETCH_NUM));
$db->exec('DROP TRIGGER fail_repairs');
migrate($db);
$limits[] = ['park','budget',null];
$limits[] = ['facility','budget',null];
$limits[] = ['park','maintenance',null];
$limits[] = ['facility','maintenance',null];
$limits[] = ['park','projects',null];
$limits[] = ['facility','projects',null];
sort($limits);
migrationCheck($limits === $db->query($scopes)->fetchAll(PDO::FETCH_NUM));
migrationCheck($db->query('SELECT facility_name FROM repair_facility_history')->fetchColumn() === '架空会館');
$db->exec("INSERT INTO feature_limits VALUES ('park','repair',1)");
migrate($db);
$limits[] = ['park','repair',1];
sort($limits);
migrationCheck($limits === $db->query($scopes)->fetchAll(PDO::FETCH_NUM));
migrationCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
try {
  $db->exec("INSERT INTO feature_limits VALUES ('park','repair',1)");
  throw new RuntimeException('機能制限の重複を拒否できません。');
} catch (PDOException $e) {
  migrationCheck(str_contains($e->getMessage(), 'UNIQUE'));
}
echo "repair-migration: $checks 件検証\n";
