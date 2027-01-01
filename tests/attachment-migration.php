<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function attachmentMigrationCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('公園添付の移行検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

function attachmentMigrationReject(PDO $db, string $sql, string $reason): void
{
  try {
    $db->exec($sql);
    throw new RuntimeException('制約違反を拒否できませんでした。' . $sql);
  } catch (PDOException $e) {
    attachmentMigrationCheck($e->getCode() === '23000' && str_contains($e->getMessage(), $reason));
  }
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
  if (basename($file) >= '0018') break;
  $db->exec(file_get_contents($file));
  $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
}
$db->exec("INSERT INTO users(login,is_admin) VALUES ('staff',0);
  INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(1,1,'facility','staff');
  INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('park',1,'中央','中央',1,'2020-04-01'),('facility',1,'中央','中央',1,'2020-04-01');
  INSERT INTO feature_limits VALUES ('park','utility',1),('facility','utility',NULL),('park','repair',NULL),
    ('facility','ledger',1),('park','inspection',1),('facility','equipment',NULL),('park','work_log',1)");
$scopes = 'SELECT domain,feature,department_id FROM feature_limits ORDER BY domain,feature,department_id';
$limits = $db->query($scopes)->fetchAll(PDO::FETCH_NUM);
$backup = tempnam(sys_get_temp_dir(), 'attachment-');
try {
  $db->exec('VACUUM INTO ' . $db->quote($backup));
  $db->exec("CREATE TRIGGER fail_attachment BEFORE INSERT ON schema_migrations WHEN NEW.version='0018_park_attachments.sql'
    BEGIN SELECT RAISE(ABORT,'stop'); END");
  try {
    migrate($db);
    throw new RuntimeException('移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    attachmentMigrationCheck(str_contains($e->getMessage(), 'stop'));
  }
  attachmentMigrationCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name GLOB 'attachment*'")->fetchColumn());
  attachmentMigrationCheck($db->query($scopes)->fetchAll(PDO::FETCH_NUM) === $limits);
  attachmentMigrationReject($db, "INSERT INTO feature_limits VALUES ('park','attachment',NULL)", 'CHECK');

  $db = new PDO('sqlite:' . $backup);
  $db->exec('PRAGMA foreign_keys=ON');
  attachmentMigrationCheck($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
  attachmentMigrationCheck($db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0017_utility_contracts.sql');
  foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
    if (basename($file) < '0018') continue;
    if (basename($file) >= '0022') break;
    $db->exec(file_get_contents($file));
    $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
  }
  attachmentMigrationCheck($db->query($scopes)->fetchAll(PDO::FETCH_NUM) === $limits);
  $db->exec("INSERT INTO feature_limits VALUES ('park','attachment',NULL),('park','attachment',1)");
  attachmentMigrationReject($db, "INSERT INTO feature_limits VALUES ('park','attachment',NULL)", 'UNIQUE');
  attachmentMigrationReject($db, "INSERT INTO feature_limits VALUES ('park','attachment',1)", 'UNIQUE');
  attachmentMigrationReject($db, "INSERT INTO feature_limits VALUES ('facility','attachment',1)", 'CHECK');
  attachmentMigrationCheck($db->query('SELECT photo_bytes,drawing_bytes,version FROM attachment_limits WHERE id=1')
    ->fetch(PDO::FETCH_NUM) === [10000000,30000000,1]);
  attachmentMigrationReject($db, 'UPDATE attachment_limits SET photo_bytes=0', 'CHECK');
  attachmentMigrationReject($db, 'UPDATE attachment_limits SET drawing_bytes=1.5', 'CHECK');

  $parent = 'INSERT INTO attachments(facility_id,attachment_kind,created_by,created_at) VALUES';
  attachmentMigrationReject($db, "$parent (2,'photo',1,'2026-04-01')", 'attachment park');
  $db->exec("BEGIN IMMEDIATE; $parent (1,'photo',1,'2026-04-01')");
  attachmentMigrationReject($db, 'COMMIT', 'FOREIGN KEY');
  $db->exec('ROLLBACK');
  $key = str_repeat('a', 32);
  $next = str_repeat('b', 32);
  $hash = str_repeat('c', 64);
  $db->exec("BEGIN IMMEDIATE;
    $parent (1,'photo',1,'2026-04-01');
    INSERT INTO attachment_versions VALUES (1,1,'$key','公園.png','image/png',100,'$hash','$hash',1,'2026-04-01');
    INSERT INTO attachment_receipts VALUES (1,1,'$key','$hash',1,1800000000);
    COMMIT");
  attachmentMigrationReject($db, 'INSERT INTO attachment_receipts SELECT * FROM attachment_receipts', 'UNIQUE');
  attachmentMigrationReject($db, 'UPDATE attachments SET facility_id=2', 'attachment identity');
  attachmentMigrationReject($db, "UPDATE attachments SET deleted_at='2026-04-02',deleted_by=1,version=2", 'CHECK');
  $insert = 'INSERT INTO attachment_versions VALUES';
  attachmentMigrationReject($db, "$insert (1,2,'$key','別.png','image/png',200,'$hash','$hash',1,'2026-04-02')", 'UNIQUE');
  attachmentMigrationReject($db, "$insert (1,2,'../x','別.png','image/png',200,'$hash','$hash',1,'2026-04-02')", 'CHECK');
  attachmentMigrationReject($db, "$insert (1,2,'$next','別.pdf','application/pdf',200,'$hash',NULL,1,'2026-04-02')", 'attachment photo');
  $db->exec("BEGIN IMMEDIATE;
    $insert (1,2,'$next','別.png','image/png',200,'$hash','$hash',1,'2026-04-02');
    UPDATE attachments SET version=2,current_revision=2 WHERE id=1;
    COMMIT;
    UPDATE attachments SET version=3,deleted_at='2026-04-03',deleted_by=1,delete_reason='誤登録' WHERE id=1;
    UPDATE attachment_limits SET photo_bytes=50,version=2");

  $grant = "INSERT INTO attachment_delete_grants VALUES (1,1,1,'2026-04-01')";
  $db->exec("$grant; DELETE FROM user_department_roles WHERE domain='facility'");
  attachmentMigrationCheck($db->query('SELECT count(*) FROM attachment_delete_grants')->fetchColumn() === 1);
  $db->exec("UPDATE user_department_roles SET role='viewer'; UPDATE user_department_roles SET role='staff'");
  attachmentMigrationCheck(!$db->query('SELECT 1 FROM attachment_delete_grants')->fetchColumn());
  foreach (['DELETE FROM user_department_roles', 'UPDATE memberships SET active=0', 'UPDATE users SET active=0'] as $remove) {
    $db->exec("$grant; $remove; UPDATE users SET active=1; UPDATE memberships SET active=1;
      INSERT INTO user_department_roles VALUES (1,1,'park','staff')");
    attachmentMigrationCheck(!$db->query('SELECT 1 FROM attachment_delete_grants')->fetchColumn());
  }

  $limits = $db->query($scopes)->fetchAll(PDO::FETCH_NUM);
  $db->exec("$grant; CREATE TRIGGER stop_targets BEFORE INSERT ON schema_migrations WHEN NEW.version='0022_attachment_targets.sql'
    BEGIN SELECT RAISE(ABORT,'stop targets'); END");
  try {
    migrate($db);
    throw new RuntimeException('添付先の移行失敗が検出されませんでした。');
  } catch (PDOException $e) {
    attachmentMigrationCheck(str_contains($e->getMessage(), 'stop targets'));
  }
  attachmentMigrationCheck(!$db->query("SELECT 1 FROM pragma_table_info('attachments') WHERE name='target_type'")->fetchColumn());
  attachmentMigrationCheck($db->query('SELECT * FROM attachment_delete_grants')->fetch(PDO::FETCH_NUM) === [1,1,1,'2026-04-01']);
  $db->exec('DROP TRIGGER stop_targets');
  migrate($db);
  migrate($db);
  $limits[] = ['park','budget',null];
  $limits[] = ['facility','budget',null];
  $limits[] = ['park','maintenance',null];
  $limits[] = ['facility','maintenance',null];
  $limits[] = ['park','projects',null];
  $limits[] = ['facility','projects',null];
  sort($limits);
  attachmentMigrationCheck($db->query($scopes)->fetchAll(PDO::FETCH_NUM) === $limits);
  attachmentMigrationCheck($db->query('SELECT domain FROM attachment_delete_grants')->fetchAll(PDO::FETCH_COLUMN) === ['park']);
  attachmentMigrationCheck($db->query('SELECT target_type,target_id FROM attachments')->fetch(PDO::FETCH_NUM) === ['ledger',null]);
  attachmentMigrationCheck($db->query('SELECT revision,storage_key FROM attachment_versions ORDER BY revision')
    ->fetchAll(PDO::FETCH_KEY_PAIR) === [1 => $key, 2 => $next]);
  attachmentMigrationCheck($db->query('SELECT version,current_revision,delete_reason FROM attachments WHERE id=1')
    ->fetch(PDO::FETCH_NUM) === [3,2,'誤登録']);
  attachmentMigrationCheck($db->query('SELECT photo_bytes FROM attachment_limits')->fetchColumn() === 50);
  $db->exec("INSERT INTO feature_limits VALUES ('facility','attachment',1);
    INSERT INTO user_department_roles VALUES (1,1,'facility','staff');
    INSERT INTO attachment_delete_grants VALUES (1,1,'facility',1,'2026-04-01');
    DELETE FROM user_department_roles WHERE domain='park'");
  attachmentMigrationCheck($db->query('SELECT domain FROM attachment_delete_grants')->fetchAll(PDO::FETCH_COLUMN) === ['facility']);
  $db->exec("UPDATE user_department_roles SET role='viewer' WHERE domain='facility'");
  attachmentMigrationCheck(!$db->query('SELECT 1 FROM attachment_delete_grants')->fetchColumn());
  $db->exec("INSERT INTO repairs(facility_id,repaired_on,target_name,reason,content,amount_yen,facility_name,
    type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    VALUES (2,'2026-04-01','入口','故障','交換',100,'中央',1,'unknown','active',1,'2026-04-01',1)");
  $add = "INSERT INTO attachments(facility_id,attachment_kind,created_by,created_at,target_type,target_id) VALUES";
  attachmentMigrationReject($db, "$add (1,'photo',1,'2026-04-02','ledger',1)", 'CHECK');
  foreach (['equipment','inspection','work_log','repair_before','repair_after'] as $type) {
    attachmentMigrationReject($db, "$add (1,'photo',1,'2026-04-02','$type',1)", 'attachment target');
    attachmentMigrationReject($db, "$add (2,'photo',1,'2026-04-02','$type',NULL)", 'attachment target');
  }
  $repair = "$add (2,'photo',1,'2026-04-02','repair_before',1)";
  $db->exec("BEGIN IMMEDIATE; $repair;
    $insert (2,1,lower(hex(randomblob(16))),'修繕前.png','image/png',100,'$hash','$hash',1,'2026-04-02');
    COMMIT");
  attachmentMigrationReject($db, "UPDATE attachments SET target_type='repair_after' WHERE id=2", 'attachment identity');
  attachmentMigrationReject($db, 'UPDATE attachments SET target_id=2 WHERE id=2', 'attachment identity');
  attachmentMigrationReject($db, 'UPDATE repairs SET facility_id=1', 'attached repair');
  attachmentMigrationReject($db, 'DELETE FROM repairs', 'attached repair');
  $db->exec("UPDATE repairs SET record_status='void',voided_at='2026-04-03',void_reason='重複'");
  attachmentMigrationReject($db, $repair, 'attachment target');
  attachmentMigrationReject($db, 'UPDATE attachment_versions SET attachment_id=2,revision=2 WHERE attachment_id=1 AND revision=1', 'immutable attachment version');
  attachmentMigrationReject($db, 'DELETE FROM attachment_versions WHERE attachment_id=1 AND revision=1', 'immutable attachment version');
  attachmentMigrationReject($db, 'UPDATE attachments SET version=2 WHERE id=2', 'attachment readonly');
  attachmentMigrationReject($db, "$insert (2,2,lower(hex(randomblob(16))),'新.png','image/png',100,'$hash','$hash',1,'2026-04-03')", 'attachment readonly');
  attachmentMigrationCheck(!$db->query('PRAGMA foreign_key_check')->fetch());
} finally {
  $db = null;
  unlink($backup);
}
echo "attachment-migration: $checks 件検証\n";
