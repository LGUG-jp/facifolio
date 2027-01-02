<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function dbCheck(bool $ok, string $message): void
{
  global $checks;
  if (!$ok) {
    throw new RuntimeException($message);
  }
  ++$checks;
}

function expectDbFailure(callable $action, string $message, string $type = RuntimeException::class): void
{
  try {
    $action();
  } catch (Throwable $error) {
    if (!$error instanceof $type) {
      throw $error;
    }
    dbCheck(true, $message);
    return;
  }
  throw new RuntimeException($message);
}

dbCheck(equipmentYears('2024-02-29', '2025-02-28') === 0 && equipmentYears('2024-02-29', '2025-03-01') === 1,
  'うるう日の設置は翌年3月1日で満1年');
dbCheck(equipmentYears('2018-04-01', '2026-03-31') === 7 && equipmentYears('2018-04-01', '2026-04-01') === 8,
  '年度が変わっても当初設置日の応当日までは年数を進めない');
dbCheck(equipmentYears(null, '2026-01-01') === null && equipmentYears('2024-01-01', null) === null
  && equipmentYears('2027-01-01', '2026-01-01') === null, '設置日や撤去日が不明な設備と設置前の設備に年数を付けない');

function testLedgerDisplayMigration(): void
{
  $db = new PDO('sqlite::memory:');
  $db->exec('PRAGMA foreign_keys=ON');
  $db->exec('CREATE TABLE schema_migrations(version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
  foreach (glob(dirname(__DIR__) . '/migrations/*.sql') as $file) {
    if (basename($file) >= '0021') break;
    $db->exec(file_get_contents($file));
    $db->prepare('INSERT INTO schema_migrations VALUES (?,?)')->execute([basename($file), nowJst()]);
  }
  $db->exec("INSERT INTO users(login,is_admin) VALUES ('viewer',0);
    INSERT INTO departments(name,effective_from) VALUES ('架空課','2020-01-01');
    INSERT INTO memberships VALUES (1,1,1);
    INSERT INTO user_department_roles VALUES (1,1,'park','viewer');
    INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
      VALUES ('park',1,'中央','中央',1,'2020-04-01');
    INSERT INTO ledger_preferences VALUES (1,1,1,1,'2026-01-01');
    CREATE TRIGGER stop_display BEFORE INSERT ON schema_migrations WHEN NEW.version='0021_ledger_display.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '台帳表示設定の版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name='ledger_display'")->fetchColumn()
    && $db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0020_utility_batches.sql',
    '失敗時に表示設定の表・版を残さない');
  $db->exec("DROP TRIGGER stop_display;
    CREATE TRIGGER stop_accounts BEFORE INSERT ON schema_migrations WHEN NEW.version='0023_staff_accounts.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '職員管理の版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name IN ('account_states','credential_events','credential_origin')")->fetchColumn(),
    '職員管理の版記録失敗時に表を残さない');
  $db->exec("DROP TRIGGER stop_accounts;
    INSERT INTO feature_limits VALUES ('park','utility',1);
    CREATE TRIGGER stop_budget BEFORE INSERT ON schema_migrations WHEN NEW.version='0024_budgets.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '予算の版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name='budgets'")->fetchColumn()
    && !$db->query("SELECT 1 FROM feature_limits WHERE feature='budget'")->fetchColumn(),
    '移行失敗時に予算テーブルと機能制限を残さない');
  $db->exec("DROP TRIGGER stop_budget;
    CREATE TRIGGER stop_colors BEFORE INSERT ON schema_migrations WHEN NEW.version='0027_color_preferences.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '配色の版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name='color_preferences'")->fetchColumn()
    && colorPreferences($db, 1) === ['base' => 'navy', 'park' => '', 'facility' => '', 'version' => 0],
    '移行失敗時は配色の表を残さず旧版でも初期配色で表示できる');
  $db->exec("DROP TRIGGER stop_colors;
    CREATE TRIGGER stop_markers BEFORE INSERT ON schema_migrations WHEN NEW.version='0028_plan_markers.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '図面位置の版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name='plan_markers'")->fetchColumn()
    && $db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0020_utility_batches.sql',
    '移行失敗時は図面位置の表と版を残さない');
  $db->exec("DROP TRIGGER stop_markers;
    CREATE TRIGGER stop_drafts BEFORE INSERT ON schema_migrations WHEN NEW.version='0029_work_drafts.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '日誌下書きの版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name IN ('work_drafts','work_draft_receipts')")->fetchColumn()
    && $db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0020_utility_batches.sql',
    '移行失敗時は日誌下書き・受付の表と版を残さない');
  $db->exec("DROP TRIGGER stop_drafts;
    CREATE TRIGGER stop_contracts BEFORE INSERT ON schema_migrations WHEN NEW.version='0030_maintenance.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '維持管理の版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name IN ('contracts','maintenance_change_grants')")->fetchColumn()
    && !$db->query("SELECT 1 FROM feature_limits WHERE feature='maintenance'")->fetchColumn()
    && $db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0020_utility_batches.sql',
    '維持管理の移行失敗時は契約・許可・機能設定と版を残さない');
  $db->exec("DROP TRIGGER stop_contracts;
    CREATE TRIGGER stop_projects BEFORE INSERT ON schema_migrations WHEN NEW.version='0031_projects.sql'
      BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($db), '工事案件の版記録失敗', PDOException::class);
  dbCheck(!$db->query("SELECT 1 FROM sqlite_schema WHERE name IN ('work_orders','projects_change_grants')")->fetchColumn()
    && !$db->query("SELECT 1 FROM feature_limits WHERE feature='projects'")->fetchColumn()
    && $db->query('SELECT max(version) FROM schema_migrations')->fetchColumn() === '0020_utility_batches.sql',
    '移行失敗時に工事案件の表・許可・設定を残さない');
  $db->exec('DROP TRIGGER stop_projects');
  migrate($db);
  dbCheck($db->query("SELECT count(*) FROM feature_limits WHERE feature='maintenance' AND department_id IS NULL")->fetchColumn() === 2,
    '維持管理は両領域とも初期無効');
  dbCheck($db->query("SELECT count(*) FROM feature_limits WHERE feature='projects' AND department_id IS NULL")->fetchColumn() === 2,
    '工事案件は両領域とも初期無効');
  dbCheck($db->query("SELECT count(*) FROM feature_limits WHERE feature='budget' AND department_id IS NULL")->fetchColumn() === 2
    && $db->query("SELECT 1 FROM feature_limits WHERE domain='park' AND feature='utility' AND department_id=1")->fetchColumn(),
    '移行後の予算は両領域とも無効で既存の部署制限を保持');
  $origin = $db->query('SELECT id FROM credential_origin')->fetchColumn();
  dbCheck($db->query('SELECT * FROM account_states')->fetchAll(PDO::FETCH_NUM) === [[1,1,0]], '既存職員の初回設定待ちを維持');
  dbCheck(!$db->query('SELECT 1 FROM ledger_display')->fetchColumn()
    && $db->query('SELECT * FROM ledger_preferences')->fetchAll(PDO::FETCH_NUM) === [[1,1,1,1,'2026-01-01']]
    && $db->query('SELECT * FROM user_department_roles')->fetchAll(PDO::FETCH_NUM) === [[1,1,'park','viewer']],
    '移行でお気に入り、最近使用、権限を変更せず、表示設定は未保存');
  $db->exec("INSERT INTO ledger_display VALUES (1,'park',2,'compact',330,1,1,1)");
  expectDbFailure(fn() => $db->exec('UPDATE ledger_display SET width=400.5'), '小数の幅を拒否', PDOException::class);
  expectDbFailure(fn() => $db->exec("UPDATE ledger_display SET user_id=999"), '存在しない職員を拒否', PDOException::class);
  migrate($db);
  dbCheck($origin && $db->query('SELECT id FROM credential_origin')->fetchColumn() === $origin, '再移行で照合元を変えない');
  dbCheck(ledgerDisplay($db, 1, 'park', true) === [
    'panes' => 2, 'density' => 'compact', 'width' => 330, 'motion' => true, 'progress' => true, 'version' => 1,
  ] && !$db->query('PRAGMA foreign_key_check')->fetch(), '再移行後も保存値と参照を維持');
  $db->exec("PRAGMA ignore_check_constraints=ON; UPDATE ledger_display SET density='obsolete'");
  dbCheck($origin && $db->query('SELECT id FROM credential_origin')->fetchColumn() === $origin, '再移行で照合元を変えない');
  dbCheck(ledgerDisplay($db, 1, 'park', true) === ['version' => 1] + LEDGER_DISPLAY_DEFAULTS, '未知の旧値を含む表示設定は初期表示に戻す');
  $db->exec('PRAGMA ignore_check_constraints=OFF');
  testColorPreferences($db);
}

function testColorPreferences(PDO $db): void
{
  $db->exec("INSERT INTO app_settings VALUES (1,'架空市',1,1,'test');
    INSERT INTO users(login,is_admin) VALUES ('another',0);
    DELETE FROM feature_limits WHERE domain='park'");
  $_SESSION['auth'] = newKey();
  $db->prepare('INSERT INTO auth_sessions VALUES (?,1,unixepoch(),unixepoch())')->execute([hash('sha256', $_SESSION['auth'])]);
  $input = ['base' => 'slate', 'park' => 'forest', 'version' => '0'];
  $saved = saveColorPreferences($db, $input);
  migrate($db);
  dbCheck($saved === ['base' => 'slate', 'park' => 'forest', 'facility' => '', 'version' => 1]
    && colorPreferences($db, 1) === $saved && colorPreferences($db, 2) === COLOR_DEFAULTS,
    '閲覧者の配色を再移行後も本人だけに復元する');
  $next = ['base' => 'warm', 'park' => '', 'version' => '1'];
  foreach ([
    [$input, 409], [['facility' => 'blue'] + $next, 403], [['base' => ''] + $next, 422],
    [['park' => ['blue']] + $next, 422], [['base' => 'unknown'] + $next, 422],
    [['base' => 'blue', 'version' => '1'], 422],
  ] as [$invalid, $status]) {
    try {
      saveColorPreferences($db, $invalid);
      throw new RuntimeException('不正な配色を受け付けました。');
    } catch (HttpError $error) {
      dbCheck($error->status === $status, '配色の競合・権限外・不正入力を区別して拒否する');
    }
  }
  $db->exec("CREATE TRIGGER stop_color_audit BEFORE INSERT ON audit_events BEGIN SELECT RAISE(IGNORE); END");
  expectDbFailure(fn() => saveColorPreferences($db, $next), '監査失敗で配色を取り消す');
  dbCheck(colorPreferences($db, 1) === $saved
    && $db->query("SELECT count(*) FROM audit_events WHERE user_id=1 AND action='color.preferences'")->fetchColumn() === 1,
    '失敗した保存で配色と版を進めず監査も増やさない');
  $db->exec('DROP TRIGGER stop_color_audit; UPDATE memberships SET active=0 WHERE user_id=1');
  expectDbFailure(fn() => saveColorPreferences($db, $next), '所属失効後は領域の配色を変更できない', HttpError::class);
  saveColorPreferences($db, ['base' => 'blue', 'version' => '1']);
  $db->exec("UPDATE memberships SET active=1 WHERE user_id=1;
    INSERT INTO user_department_roles VALUES (1,1,'park','viewer')");
  dbCheck(colorPreferences($db, 1) === ['base' => 'blue', 'park' => 'forest', 'facility' => '', 'version' => 2],
    '所属復帰時は基本配色の変更前に指定した領域別配色を保つ');
  expectDbFailure(fn() => $db->exec("UPDATE color_preferences SET park='obsolete'"), '未知の配色を拒否', PDOException::class);
  $db->exec("PRAGMA ignore_check_constraints=ON; UPDATE color_preferences SET base='old',facility='unknown'");
  dbCheck(colorPreferences($db, 1) === ['base' => 'navy', 'park' => 'forest', 'facility' => '', 'version' => 2],
    '不明な項目だけ初期配色に戻し有効な領域指定と版は維持する');
  unset($_SESSION['auth']);
}

function testReadSnapshot(): void
{
  $db = new PDO('sqlite::memory:');
  $db->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
  $result = readSnapshot($db, function () use ($db): array {
    $db->exec('INSERT INTO entries VALUES (1)');
    return $db->query('SELECT id FROM entries')->fetchAll(PDO::FETCH_COLUMN);
  });
  dbCheck($result === [1] && !$db->inTransaction() && !$db->query('SELECT id FROM entries')->fetchColumn(),
    '読取結果を返しても処理中の変更は確定しない');

  $failure = new RuntimeException('読取中断');
  $caught = null;
  try {
    readSnapshot($db, function () use ($db, $failure): void {
      $db->exec('INSERT INTO entries VALUES (2)');
      throw $failure;
    });
  } catch (RuntimeException $error) {
    $caught = $error;
  }
  dbCheck($caught === $failure && !$db->inTransaction(), '読取中の例外をそのまま伝え、トランザクションを閉じる');
  transaction($db, fn() => $db->exec('INSERT INTO entries VALUES (3)'));
  $result = readSnapshot($db, function () use ($db): void {
    dbCheck($db->query('SELECT id FROM entries')->fetchAll(PDO::FETCH_COLUMN) === [3],
      '中断した変更は残らず、同じ接続で後続の書込と読取ができる');
  });
  dbCheck($result === null && !$db->inTransaction(), '戻り値のない読取もトランザクションを閉じる');
}

function testDatabase(string $root): void
{
  // 旧版で初期設定を確定済みの配備と、新規の標準設定に同じ設備種別が揃うこと。
  $legacy = new PDO('sqlite::memory:');
  $legacy->exec('PRAGMA foreign_keys = ON');
  $legacy->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
  foreach (['0001_auth.sql', '0002_parks.sql'] as $migration) {
    $legacy->exec(file_get_contents(dirname(__DIR__) . '/migrations/' . $migration));
    $legacy->prepare('INSERT INTO schema_migrations VALUES (?, ?)')->execute([$migration, nowJst()]);
  }
  $legacy->exec("INSERT INTO app_settings VALUES (1, '架空市', 1, 1, 'legacy');
    INSERT INTO template_applications VALUES ('park', 1, '2026-01-01', 'setup', 1, 'legacy');
    INSERT INTO master_items(domain, template_key, category, name) VALUES ('park', 'park.ftype.block', 'facility_type', '旧公園種別');
    INSERT INTO users(login, is_admin) VALUES ('staff', 0);
    INSERT INTO departments(name, effective_from) VALUES ('公園課', '2020-01-01');
    INSERT INTO memberships VALUES (1, 1, 1);
    INSERT INTO user_department_roles VALUES (1, 1, 'park', 'staff')");
  $legacy->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $legacy->exec("INSERT INTO facilities VALUES(1, 'park', 1, '改名後', '改名後', 2, 1, '2023-04-01T00:00:00+09:00');
    INSERT INTO audit_events VALUES(1, 'legacy', '2023-04-01T00:00:00+09:00', 1, 'park.create', 1,
      json_object('department_id',1,'name','旧名','version',1))");
  $legacy->exec("CREATE TRIGGER stop_inspection BEFORE INSERT ON schema_migrations
    WHEN NEW.version='0005_inspections.sql' BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($legacy), '点検の版記録失敗', PDOException::class);
  dbCheck(!$legacy->query("SELECT 1 FROM sqlite_master WHERE name='inspections'")->fetchColumn()
    && $legacy->query('SELECT count(*) FROM master_items')->fetchColumn() === 1, '点検移行の失敗で分類と表を取り消す');
  $legacy->exec('DROP TRIGGER stop_inspection');
  migrate($legacy);
  migrate($legacy);
  $templates = standardTemplates('park');
  $standard = $templates['park'];
  foreach (['playground_type', 'inspection_type'] as $category) {
    dbCheck($legacy->query("SELECT template_key, name FROM master_items WHERE category='$category' ORDER BY id")
      ->fetchAll(PDO::FETCH_KEY_PAIR) === $standard[$category], '旧版と新規導入で点検用の標準項目が一致');
  }
  dbCheck(parkAccess($legacy, 1)[1]['role'] === 'staff' && domainAccess($legacy, 1, 'facility') === []
    && findPark($legacy, 1, 1)['name'] === '改名後', '既存職員の権限と台帳を公園だけに維持');
  dbCheck(registrationHistory($legacy, 1, 'park', '2023')['groups'][1][0]['name'] === '旧名'
    && !registrationHistory($legacy, 1, 'park', '2022')['groups'], '旧版登録監査の名称と年度を復元');
  dbCheck($legacy->query("SELECT template_key, name FROM master_items WHERE category='equipment_type' AND transfer_rule IS NULL ORDER BY id")
    ->fetchAll(PDO::FETCH_KEY_PAIR) === $standard['equipment'], '旧版へ未設定の設備種別を補う');
  dbCheck($legacy->query("SELECT name FROM master_items WHERE id=1")->fetchColumn() === '旧公園種別'
    && $legacy->query('SELECT allowed FROM equipment_transfer_grants WHERE user_id=1')->fetchColumn() === 0,
    '既存分類を残し職員に移設権限を付与しない');

  // 引継ぎ版 0004 で改名・無効化・移設を済ませた状態から、記録直前の失敗と再実行を試す。
  $old = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $old->exec('PRAGMA foreign_keys = ON');
  $old->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
  foreach (['0001_auth.sql', '0002_parks.sql', '0003_equipment.sql', '0004_equipment_types.sql'] as $name) {
    $old->exec(file_get_contents(dirname(__DIR__) . '/migrations/' . $name));
    $old->prepare('INSERT INTO schema_migrations VALUES (?, ?)')->execute([$name, nowJst()]);
  }
  $old->exec("INSERT INTO app_settings VALUES (1, '架空市', 1, 1, 'test');
    INSERT INTO template_applications VALUES ('park', 2, '2026-01-01', 'setup', 1, 'test'), ('common', 1, '2026-01-01', 'setup', 0, 'test');
    INSERT INTO departments(name, effective_from) VALUES ('公園課','2020-01-01'), ('緑地課','2020-01-01');
    INSERT INTO users(login, is_admin) VALUES ('staff', 0);
    INSERT INTO master_items(id,domain,category,template_key,name,semantic_role,active,version,sort_order,transfer_rule)
      VALUES (41,'park','equipment_type','park.etype.playground','独自名','playground_target',0,4,20,'required');
    INSERT INTO facilities VALUES (11,'park',1,'旧公園','旧公園',7,1,'2026-01-01'), (13,'park',1,'新公園','新公園',2,1,'2026-01-01');
    INSERT INTO equipments(id,facility_id,name,type_master_id,quantity,status,registration_kind,created_by,created_at)
      VALUES (21,11,'設備',41,1,'retired','new',1,'2026-01-01');
    INSERT INTO equipments(id,facility_id,name,type_master_id,quantity,registration_kind,transferred_from_equipment_id,created_by,created_at)
      VALUES (23,13,'設備',41,1,'transfer',21,1,'2026-02-01');
    CREATE TRIGGER fail_fields BEFORE INSERT ON schema_migrations WHEN NEW.version='0006_master_fields.sql'
      BEGIN SELECT RAISE(ABORT,'failure'); END");
  $prior = $old->query('SELECT * FROM equipments ORDER BY id')->fetchAll();
  expectDbFailure(fn() => migrate($old), '台帳入りの DB で移行が途中失敗', PDOException::class);
  dbCheck($old->query("SELECT count(*) FROM sqlite_schema WHERE name='classification_history'")->fetchColumn() === 0
    && $old->query("SELECT count(*) FROM pragma_table_info('facilities') WHERE name='type_master_id'")->fetchColumn() === 0
    && $old->query('SELECT count(*) FROM schema_migrations')->fetchColumn() === 4, '移行失敗で追加列・履歴・版を残さない');
  dbCheck($old->query('SELECT * FROM equipments ORDER BY id')->fetchAll() === $prior, '失敗後も移設の両端が同じ');
  $old->exec('DROP TRIGGER fail_fields');
  migrate($old);
  migrate($old);
  $park = findPark($old, 1, 11);
  dbCheck($park['version'] === 7 && $park['name'] === '旧公園' && $park['type_master_id'] === null, '未設定の分類は推測しない');
  dbCheck($old->query('SELECT * FROM equipments ORDER BY id')->fetchAll() === array_map(
    static fn(array $row) => $row + ['playground_type_id' => null], $prior)
    && parkEquipment($old, 1, 13, false)[0]['origin_equipment'] === 21, '再試行後に移設元を参照');
  dbCheck(count(fieldHistory($old, 1, 11)['equipment'][21]) === 1 && !fieldHistory($old, 2, 11),
    '表示可能な所管の移行時スナップショットだけを一度記録');
  $keys = ['park.etype.playground', 'park.etype.toilet'];
  dbCheck(addStandardMasters($old, 'park', $standard, $keys) === ['park.etype.toilet']
    && !addStandardMasters($old, 'park', $standard, $keys), '選択した不足分だけ追加、再適用は変更なし');
  dbCheck($old->query("SELECT count(*) FROM master_items WHERE id=41 AND name='独自名' AND transfer_rule='required'
    AND version=4 AND active=0 AND sort_order=20 AND semantic_role='playground_target'")->fetchColumn() === 1,
    'テンプレート更新で独自設定を上書きしない');
  $old->exec("INSERT INTO master_items(domain,category,template_key,name) VALUES
      ('park','facility_type','park.local.custom','地区公園'),('park','inspection_type','park.local.check','定期');
    INSERT INTO persons(name,kind,can_work,can_inspect) VALUES ('同名','internal',1,1),('同名','external',0,1);
    INSERT INTO person_hidden VALUES (1,2);
    INSERT INTO master_hidden SELECT id,2 FROM master_items WHERE category='inspection_type'");
  expectDbFailure(fn() => transaction($old, fn() => addStandardMasters($old, 'park', $standard,
    ['park.ftype.block','park.ftype.district'])), '別キー同名を拒否', HttpError::class);
  dbCheck(count(masterCandidates($old, 'facility_type', 1)) === 1, '標準設定の衝突時に他の項目の追加も取消');
  dbCheck(count(masterCandidates($old, 'inspection_type', 1)) === count($standard['inspection_type']) + 1
    && !masterCandidates($old, 'inspection_type', 2)
    && array_keys(personCandidates($old, 'inspector', 1)) === [1, 2] && array_keys(personCandidates($old, 'inspector', 2)) === [2]
    && array_keys(personCandidates($old, 'worker', 1)) === [1], '点検・作業の候補を役割と部署で分離');
  $templates['park']['playground_type'] = ['park.ptype.test' => '試験遊具'];
  $templates['park']['inspection_type'] = ['park.itype.test' => '試験点検'];
  dbCheck(!isset(standardGroups('facility', $templates['park'])['inspection_type']), '公園以外に点検分類を展開しない');
  $labels = defaultLabels($templates);
  dbCheck(in_array('遊具種別：試験遊具', $labels, true) && in_array('点検種別：試験点検', $labels, true)
    && addStandardMasters($old, 'park', $templates['park'], ['park.itype.test']) === ['park.itype.test']
    && $old->query("SELECT category FROM master_items WHERE template_key='park.itype.test'")->fetchColumn() === 'inspection_type'
    && !$old->query("SELECT id FROM master_items WHERE template_key='park.ptype.test'")->fetchColumn(),
    '遊具・点検の標準分類を確認し、選択したキーだけを展開');
  dbCheck($park['management_no'] === '' && $park['area_sqm'] === '' && $park['installed_on'] === ''
    && $park['status'] === 'active' && $park['daily'] === 0, '旧台帳に番号・面積・設置日・日常管理指定を補わない');
  $old->exec("UPDATE facilities SET management_no='001', status='retired', area_sqm='0' WHERE id=11;
    INSERT INTO template_applications VALUES ('facility', 1, '2026-01-01', 'setup', 1, 'test');
    INSERT INTO master_items(domain,category,template_key,name) VALUES ('facility','facility_type','facility.local.hall','会館');
    INSERT INTO facilities(id,domain,department_id,name,search_name,created_by,created_at,type_master_id,management_no,area_sqm)
      VALUES (14,'facility',1,'施設','施設',1,'2026-01-01',last_insert_rowid(),'001','12345678901234567890.0100')");
  $facility = findPark($old, 1, 14, 'facility');
  dbCheck(findPark($old, 1, 11)['area_sqm'] === '0' && $facility['area_sqm'] === '12345678901234567890.0100',
    '空欄とゼロを区別し面積の桁と末尾のゼロを保持');
  dbCheck($facility['type_master_id_name'] === '会館'
    && ledgerChoices($old, 'facility', [1 => '施設課'], 1)['type_master_id'] === [$facility['type_master_id'] => '会館'],
    '施設種別だけを施設の候補と詳細に表示');
  expectDbFailure(fn() => parkClassifications($old, 1, ['type_master_id' => (string) $facility['type_master_id']]),
    '施設種別を公園に指定できない', HttpError::class);
  $old->exec('UPDATE facilities SET type_master_id=NULL WHERE id=14');
  dbCheck($old->query('SELECT type_name FROM classification_history WHERE facility_id=14 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
    === ['会館', null], '施設も登録時と分類解除時の履歴を保持');
  expectDbFailure(fn() => $old->exec("UPDATE facilities SET department_id=2, management_no='001' WHERE id=13"),
    '別部署でも同領域の廃止済み管理番号を再利用できない', PDOException::class);
  foreach (["status='unknown'", 'daily=2', "area_sqm='-1'", "area_sqm='1.2.3'", "installed_on='2025-02-29'"] as $invalid) {
    expectDbFailure(fn() => $old->exec("UPDATE facilities SET $invalid WHERE id=13"),
      '台帳の不正値を拒否: ' . $invalid, PDOException::class);
  }
  $old->exec('INSERT INTO ledger_preferences(user_id,department_id,facility_id,favorite) VALUES (1,1,11,1)');
  expectDbFailure(fn() => $old->exec('INSERT INTO ledger_preferences VALUES (1,1,11,0,NULL)'),
    '個人設定の二重登録を拒否', PDOException::class);
  expectDbFailure(fn() => $old->exec('INSERT INTO ledger_preferences VALUES (1,1,13,2,NULL)'),
    'お気に入りに真偽値以外を登録できない', PDOException::class);
  expectDbFailure(fn() => $old->exec('INSERT INTO ledger_preferences VALUES (1,1,999,1,NULL)'),
    '存在しない台帳の個人設定を拒否', PDOException::class);
  $old->exec("INSERT INTO memberships VALUES (1,1,1),(1,2,1);
    INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(1,2,'park','viewer');
    BEGIN;
    INSERT INTO attachments(facility_id,attachment_kind,created_by,created_at,target_type,target_id)
      VALUES (13,'drawing',1,'2026-03-01','equipment',23);
    INSERT INTO attachment_versions VALUES (1,1,lower(hex(randomblob(16))),'配置.pdf','application/pdf',100,
      lower(hex(randomblob(32))),NULL,1,'2026-03-01');
    COMMIT;
    UPDATE equipments SET status='retired' WHERE id=23;
    INSERT INTO facilities(id,domain,department_id,name,search_name,created_by,created_at)
      VALUES (15,'park',2,'移設先','移設先',1,'2026-04-01');
    INSERT INTO equipments(id,facility_id,name,type_master_id,quantity,registration_kind,transferred_from_equipment_id,created_by,created_at)
      VALUES (24,15,'設備',41,1,'transfer',23,1,'2026-04-01')");
  $impact = featureImpact($old, 1)['park'];
  dbCheck($impact[1]['attachment']['添付'] === 0 && $impact[2]['attachment']['添付'] === 1,
    '設備添付の影響件数は移設元でなく移設先の現所管に表示');
  $old->exec("INSERT INTO feature_limits VALUES ('park','equipment',2)");
  dbCheck(featureImpact($old, 1)['park'][2]['attachment']['添付'] === 0, '設備停止中は添付件数も非開示');
  dbCheck(!$old->query('PRAGMA foreign_key_check')->fetchAll(), '移行後の参照整合性');

  $path = createConfig($root . '/data', true);
  putenv('FACIFOLIO_CONFIG_PATH=' . $path);
  $json = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
  $public = dirname(__DIR__) . '/public';
  expectDbFailure(fn() => externalPath($public . '/new', true), '公開領域への新規配置を拒否');
  expectDbFailure(fn() => createConfig($root . '/data', false), '既存設定の上書きを拒否');
  foreach ([
    ['db_path', $public . '/../public/new.sqlite'], ['storage_path', $public], ['log_path', $public],
    ['db_path', 'db/local.sqlite'], ['log_path', []], ['app_secret', bin2hex(random_bytes(15))],
    ['allow_closed_http', 'true'], ['allow_closed_http', null],
    ['session_cookie_secure', 'false'], ['session_cookie_secure', null], ['sqlite_busy_timeout_ms', '20'],
    ['sqlite_busy_timeout_ms', 1.5], ['sqlite_busy_timeout_ms', 0], ['sqlite_journal_mode', 'OFF'],
  ] as [$key, $value]) {
    file_put_contents($path, json_encode([$key => $value] + $json, JSON_THROW_ON_ERROR));
    expectDbFailure(loadConfig(...), '不正な設定を拒否: ' . $key);
  }
  file_put_contents($path, json_encode($json, JSON_THROW_ON_ERROR));
  $secretFile = $root . '/secret';
  $secret = bin2hex(random_bytes(32)) . ' ';
  file_put_contents($secretFile, $secret . "\r\n");
  putenv('FACIFOLIO_APP_SECRET_FILE=' . $secretFile);
  putenv('FACIFOLIO_SESSION_COOKIE_SECURE=true');
  putenv('FACIFOLIO_SQLITE_BUSY_TIMEOUT_MS=25');
  putenv('FACIFOLIO_SQLITE_JOURNAL_MODE=WAL');
  $config = loadConfig();
  dbCheck($config['app_secret'] === $secret, 'ファイルを優先し末尾の改行のみ除去');
  dbCheck($config['session_cookie_secure'] === true, '環境変数の真偽値を優先');
  putenv('FACIFOLIO_APP_SECRET=' . bin2hex(random_bytes(32)));
  expectDbFailure(loadConfig(...), '同一キーの環境変数とファイルの併用を拒否');
  putenv('FACIFOLIO_APP_SECRET');
  file_put_contents($secretFile, "\n");
  expectDbFailure(loadConfig(...), '空ファイルを拒否し JSON へ戻さない');
  putenv('FACIFOLIO_APP_SECRET_FILE');
  putenv('FACIFOLIO_ALLOW_CLOSED_HTTP=true');
  expectDbFailure(loadConfig(...), 'HTTPS と閉域 HTTP の同時指定を拒否');
  putenv('FACIFOLIO_ALLOW_CLOSED_HTTP');
  putenv('FACIFOLIO_SESSION_COOKIE_SECURE=off');
  expectDbFailure(loadConfig(...), '不正な環境変数を拒否');
  putenv('FACIFOLIO_SESSION_COOKIE_SECURE');
  $config = loadConfig();
  dbCheck($config['session_cookie_secure'] === false, '明示したローカル設定を読み込む');
  dbCheck(sessionTransportAllowed($config, '127.0.0.1') && sessionTransportAllowed($config, '::1')
    && !sessionTransportAllowed($config, '') && !sessionTransportAllowed($config, '192.0.2.1'), 'ローカル接続のみ許可');
  putenv('FACIFOLIO_ALLOW_CLOSED_HTTP=true');
  dbCheck(sessionTransportAllowed(loadConfig(), '192.0.2.1'), '閉域 HTTP の例外を明示');
  putenv('FACIFOLIO_ALLOW_CLOSED_HTTP');
  expectDbFailure(fn() => connectDb($config), '通常接続は DB を作成しない');
  dbCheck(!file_exists($config['db_path']), '未初期化 DB を残さない');
  $db = connectDb($config, true);
  checkEnvironment($config, $db);
  dbCheck($db->query('PRAGMA journal_mode')->fetchColumn() === 'wal', '初期化時に WAL を反映');
  $db->exec('CREATE TABLE schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL)');
  $db->exec("CREATE TRIGGER fail_record AFTER INSERT ON schema_migrations BEGIN SELECT RAISE(ABORT, 'stop'); END");
  expectDbFailure(fn() => migrate($db), '版記録に失敗したら停止', PDOException::class);
  dbCheck($db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 0, '失敗した版を残さない');
  dbCheck($db->query("SELECT COUNT(*) FROM sqlite_schema WHERE type = 'table' AND name = 'users'")->fetchColumn() === 0,
    '記録できなかった版のテーブルも残さない');
  $db->exec('DROP TRIGGER fail_record');
  $journal = credentialJournalPath($config);
  file_put_contents($journal, 'reserved');
  expectDbFailure(fn() => migrate($db, $config), '別配備の照合ファイルを上書きしない');
  dbCheck(file_get_contents($journal) === 'reserved' && !$db->query('SELECT count(*) FROM schema_migrations')->fetchColumn(),
    '既存の記録に触れず移行を取り消す');
  unlink($journal);
  migrate($db, $config);
  rename($journal, pendingJournal($db, $config));
  migrate($db, $config);
  dbCheck(is_file($journal) && !file_exists(pendingJournal($db, $config)), '本体確定後の中断は同じ準備済みファイルから再開する');
  rename($journal, $journal . '.saved');
  expectDbFailure(fn() => migrate($db, $config), '移行済みの照合ファイル消失を初期化で補わない');
  rename($journal . '.saved', $journal);
  $versions = $db->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll();
  dbCheck(isset($versions[0]['applied_at']), '再試行で適用日時を記録');
  $db->exec('CREATE TABLE sample (name TEXT NOT NULL)');
  $db->exec("INSERT INTO sample VALUES ('架空公園')");
  $db = connectDb($config, true);
  migrate($db);
  dbCheck($db->query('SELECT * FROM schema_migrations ORDER BY version')->fetchAll() === $versions, '再実行しても版を変更しない');
  dbCheck($db->query('SELECT name FROM sample')->fetchColumn() === '架空公園', '再初期化後も既存データを保持');
  $other = ['sqlite_journal_mode' => 'DELETE'] + $config;
  $connection = connectDb($other);
  dbCheck($connection->query('PRAGMA foreign_keys')->fetchColumn() === 1, '通常接続でも外部キーを強制');
  dbCheck($connection->query('PRAGMA busy_timeout')->fetchColumn() === 25, '接続ごとに待機時間を反映');
  foreach ([true, false] as $readOnly) {
    dbCheck(openCredentialJournal($db, $config, $readOnly)->query('PRAGMA busy_timeout')->fetchColumn() === 25,
      '認証変更記録の読取・更新にも設定した待機時間を反映');
  }
  expectDbFailure(fn() => checkEnvironment($other, $connection), '通常接続はモードを上書きせず不一致を検出');
}

foreach (array_keys(getenv()) as $key) {
  if (str_starts_with(strtoupper($key), 'FACIFOLIO_')) {
    putenv($key);
  }
}
$root = sys_get_temp_dir() . '/facifolio-db-' . bin2hex(random_bytes(12));
if (!mkdir($root, 0700)) {
  throw new RuntimeException('テスト領域を作成できません。');
}
try {
  testReadSnapshot();
  testDatabase($root);
  testLedgerDisplayMigration();
} finally {
  $files = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
  foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  }
  unset($files);
  rmdir($root);
}
echo "database: {$checks} 件検証\n";
