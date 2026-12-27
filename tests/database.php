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
  $legacy->exec("CREATE TRIGGER stop_inspection BEFORE INSERT ON schema_migrations
    WHEN NEW.version='0005_inspections.sql' BEGIN SELECT RAISE(ABORT,'stop'); END");
  expectDbFailure(fn() => migrate($legacy), '点検の版記録失敗', PDOException::class);
  dbCheck(!$legacy->query("SELECT 1 FROM sqlite_master WHERE name='inspections'")->fetchColumn()
    && $legacy->query('SELECT count(*) FROM master_items')->fetchColumn() === 1, '点検移行の失敗で分類と表を取り消す');
  $legacy->exec('DROP TRIGGER stop_inspection');
  migrate($legacy);
  migrate($legacy);
  foreach (['playground_type', 'inspection_type'] as $category) {
    dbCheck($legacy->query("SELECT template_key, name FROM master_items WHERE category='$category' ORDER BY id")
      ->fetchAll(PDO::FETCH_KEY_PAIR) === parkDefaults()['park'][$category], '旧版と新規導入で点検用の標準項目が一致');
  }
  dbCheck($legacy->query("SELECT template_key, name FROM master_items WHERE category='equipment_type' AND transfer_rule IS NULL ORDER BY id")
    ->fetchAll(PDO::FETCH_KEY_PAIR) === parkDefaults()['park']['equipment'], '旧版へ未設定の設備種別を補う');
  dbCheck($legacy->query("SELECT name FROM master_items WHERE id=1")->fetchColumn() === '旧公園種別'
    && $legacy->query('SELECT allowed FROM equipment_transfer_grants WHERE user_id=1')->fetchColumn() === 0,
    '既存分類を残し職員に移設権限を付与しない');

  $path = createConfig($root . '/data', true);
  putenv('FACIFOLIO_CONFIG_PATH=' . $path);
  $json = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
  $public = dirname(__DIR__) . '/public';
  expectDbFailure(fn() => externalPath($public . '/new', true), '公開領域への新規配置を拒否');
  expectDbFailure(fn() => createConfig($root . '/data', false), '既存設定の上書きを拒否');
  foreach ([
    ['db_path', $public . '/../public/new.sqlite'], ['storage_path', $public], ['log_path', $public],
    ['db_path', 'db/local.sqlite'], ['log_path', []], ['app_secret', bin2hex(random_bytes(15))],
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
  putenv('FACIFOLIO_SESSION_COOKIE_SECURE=off');
  expectDbFailure(loadConfig(...), '不正な環境変数を拒否');
  putenv('FACIFOLIO_SESSION_COOKIE_SECURE');
  $config = loadConfig();
  dbCheck($config['session_cookie_secure'] === false, '明示したローカル設定を読み込む');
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
  migrate($db);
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
  testDatabase($root);
} finally {
  $files = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
  foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  }
  unset($files);
  rmdir($root);
}
echo "database: {$checks} 件検証\n";
