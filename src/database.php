<?php
declare(strict_types=1);

// 新規 DB とデータ領域だけは、存在する親までを正規化する。
function externalPath(mixed $path, bool $allowNew = false): string
{
  $windows = DIRECTORY_SEPARATOR === '\\';
  if (!is_string($path) || str_contains($path, "\0") || ($windows
    ? !preg_match('~^[a-zA-Z]:/[^:]*$~D', str_replace('\\', '/', $path))
    : !str_starts_with($path, '/') || str_starts_with($path, '//'))) {
    throw new RuntimeException('データ領域にはローカルの絶対パスを指定してください。');
  }
  $resolved = realpath($path);
  if ($resolved === false && $allowNew && !is_link($path)) {
    $parent = realpath(dirname($path));
    $name = basename($path);
    if ($parent !== false && is_dir($parent) && !in_array($name, ['', '.', '..'], true)) {
      $resolved = rtrim($parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    }
  }
  $app = dirname(__DIR__) . DIRECTORY_SEPARATOR;
  if ($resolved === false || strncasecmp($resolved . DIRECTORY_SEPARATOR, $app, strlen($app)) === 0) {
    throw new RuntimeException('配布物外のデータ領域を指定してください。');
  }
  return $resolved;
}

function createConfig(string $root, bool $local): string
{
  $root = externalPath($root, true);
  if (file_exists($root) || !mkdir($root, 0700)) {
    throw new RuntimeException('新しいデータ領域を作成できません。');
  }
  foreach (['config', 'db', 'storage', 'logs'] as $dir) {
    if (!mkdir($root . '/' . $dir, 0700)) {
      throw new RuntimeException('データ領域を準備できません。');
    }
  }
  $json = json_encode([
    'db_path' => $root . '/db/facifolio.sqlite',
    'storage_path' => $root . '/storage',
    'log_path' => $root . '/logs',
    'app_secret' => bin2hex(random_bytes(32)),
    'session_cookie_secure' => !$local,
  ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
  $path = $root . '/config/config.json';
  if (file_put_contents($path, $json) !== strlen($json)) {
    throw new RuntimeException('設定を書き込めません。');
  }
  return $path;
}

function readConfigFile(string $path): string
{
  $path = externalPath($path);
  if (!is_file($path) || !is_readable($path) || ($value = file_get_contents($path)) === false) {
    throw new RuntimeException('外部設定を読み込めません。');
  }
  return $value;
}

function loadConfig(): array
{
  $path = getenv('FACIFOLIO_CONFIG_PATH');
  $settings = $path === false ? new stdClass() : json_decode(readConfigFile($path), false, 8, JSON_THROW_ON_ERROR);
  if (!$settings instanceof stdClass) {
    throw new RuntimeException('設定には JSON オブジェクトを指定してください。');
  }
  // 公園登録の予備検証用。待機時間と WAL の採否は実機検証で判断する。
  $config = [
    'db_path' => null, 'storage_path' => null, 'log_path' => null, 'app_secret' => null,
    'session_cookie_secure' => true, 'allow_closed_http' => false,
    'sqlite_busy_timeout_ms' => 1000, 'sqlite_journal_mode' => 'DELETE',
  ];
  foreach ($config as $key => $default) {
    $name = 'FACIFOLIO_' . strtoupper($key);
    $value = getenv($name);
    $file = getenv($name . '_FILE');
    if ($file !== false) {
      if ($value !== false) {
        throw new RuntimeException('環境変数とファイルを重複指定できません。');
      }
      $value = rtrim(readConfigFile($file), "\r\n");
      if ($value === '') {
        throw new RuntimeException('空の設定ファイルは使えません。');
      }
    }
    if ($value === false) {
      $config[$key] = property_exists($settings, $key) ? $settings->$key : $default;
    } else {
      $config[$key] = match ($key) {
        'session_cookie_secure', 'allow_closed_http' => match ($value) { 'true' => true, 'false' => false, default => null },
        'sqlite_busy_timeout_ms' => filter_var($value, FILTER_VALIDATE_INT),
        default => $value,
      };
    }
  }
  $timeout = $config['sqlite_busy_timeout_ms'];
  if (!is_string($config['app_secret']) || strlen($config['app_secret']) < 32
    || !is_bool($config['session_cookie_secure']) || !is_bool($config['allow_closed_http'])
    || ($config['session_cookie_secure'] && $config['allow_closed_http'])
    || !is_int($timeout) || $timeout < 1 || $timeout > 2147483647
    || !in_array($config['sqlite_journal_mode'], ['DELETE', 'WAL'], true)) {
    throw new RuntimeException('秘密設定、Cookie または SQLite 設定が不正です。');
  }
  $config['db_path'] = externalPath($config['db_path'], true);
  foreach (['storage_path', 'log_path'] as $key) {
    $config[$key] = externalPath($config[$key]);
    if (!is_dir($config[$key])) {
      throw new RuntimeException('保存先にはディレクトリを指定してください。');
    }
  }
  return $config;
}

function connectDb(array $config, bool $initialize = false): PDO
{
  $path = $config['db_path'];
  $new = !is_file($path);
  if ($new && !$initialize) {
    throw new RuntimeException('データベースがありません。');
  }
  $db = new Pdo\Sqlite('sqlite:' . $path, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    Pdo\Sqlite::ATTR_OPEN_FLAGS => Pdo\Sqlite::OPEN_READWRITE | ($initialize ? Pdo\Sqlite::OPEN_CREATE : 0),
  ]);
  $db->exec('PRAGMA foreign_keys = ON');
  // PRAGMA ではプレースホルダーを使えないため、検証済み整数だけを渡す。
  $db->exec(sprintf('PRAGMA busy_timeout = %d', $config['sqlite_busy_timeout_ms']));
  if ($new) {
    $db->exec($config['sqlite_journal_mode'] === 'WAL' ? 'PRAGMA journal_mode = WAL' : 'PRAGMA journal_mode = DELETE');
  }
  return $db;
}

function checkPhpExtensions(): void
{
  foreach (['pdo_sqlite', 'mbstring', 'fileinfo', 'gd', 'session', 'ctype', 'filter', 'hash', 'random', 'json'] as $ext) {
    if (!extension_loaded($ext)) {
      throw new RuntimeException('必要な PHP 拡張がありません: ' . $ext);
    }
  }
  $gd = gd_info();
  if (empty($gd['JPEG Support']) || empty($gd['PNG Support'])) {
    throw new RuntimeException('GD の JPEG・PNG 対応が必要です。');
  }
}

function checkEnvironment(array $config, PDO $db): void
{
  checkPhpExtensions();
  foreach ([dirname($config['db_path']), $config['storage_path'], $config['log_path']] as $dir) {
    if (!is_dir($dir) || !is_writable($dir)) {
      throw new RuntimeException('保存先に書き込めません。');
    }
  }
  if (!is_writable($config['db_path']) || $db->query('PRAGMA foreign_keys')->fetchColumn() !== 1
    || strtoupper($db->query('PRAGMA journal_mode')->fetchColumn()) !== $config['sqlite_journal_mode']) {
    throw new RuntimeException('データベースの権限または接続設定を確認してください。');
  }
}

function isBusy(Throwable $error): bool
{
  // SQLite の拡張結果コードの下位 8 ビットが BUSY または LOCKED。
  return $error instanceof PDOException && in_array(($error->errorInfo[1] ?? 0) & 255, [5, 6], true);
}

function readSnapshot(PDO $db, callable $read): mixed
{
  $db->beginTransaction();
  try {
    return $read();
  } finally {
    $db->rollBack();
  }
}

function transaction(PDO $db, callable $action): mixed
{
  try {
    $db->exec('BEGIN IMMEDIATE');
    try {
      $result = $action();
      $db->exec('COMMIT');
      return $result;
    } catch (Throwable $error) {
      $db->exec('ROLLBACK');
      throw $error;
    }
  } catch (PDOException $error) {
    if (isBusy($error)) {
      securityLog('database_busy');
      throw new HttpError(503, 'ほかの処理が続いています。少し待ってからやり直してください。');
    }
    throw $error;
  }
}

function migrate(PDO $db, ?array $config = null): void
{
  $directory = dirname(__DIR__) . '/migrations';
  $files = glob($directory . '/*.sql');
  if (!$files) {
    throw new RuntimeException('移行ファイルがありません。');
  }
  transaction($db, static function () use ($db, $files, $config): void {
    $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version TEXT PRIMARY KEY NOT NULL, applied_at TEXT NOT NULL)');
    $applied = $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    if ($applied !== array_map('basename', array_slice($files, 0, count($applied)))) {
      throw new RuntimeException('適用済みの版と移行ファイルが一致しません。');
    }
    $record = $db->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
    foreach (array_slice($files, count($applied)) as $file) {
      $sql = file_get_contents($file);
      if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('移行 SQL を読み込めません。');
      }
      $db->exec($sql);
      $record->execute([basename($file), nowJst()]);
      // DB単独の移行試験を除き、照合記録を作れないときは版を進めない。
      if ($config !== null && basename($file) === '0023_staff_accounts.sql') {
        initializeCredentialJournal($db, $config);
      }
    }
  });
  if ($config !== null) finishCredentialMigration($db, $config);
}
