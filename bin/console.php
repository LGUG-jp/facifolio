<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

try {
  $command = $argv[1] ?? '';
  if ($command === 'init' && isset($argv[2])) {
    if (isset($argv[3]) && $argv[3] !== '--local') {
      throw new InvalidArgumentException();
    }
    $path = createConfig($argv[2], isset($argv[3]));
    putenv('FACIFOLIO_CONFIG_PATH=' . $path);
    echo "FACIFOLIO_CONFIG_PATH=$path\n";
  } elseif (!in_array($command, ['check', 'migrate', 'setup-token', 'activate'], true)) {
    fwrite(STDERR, "php bin/console.php init <新規ディレクトリ> [--local] | check | migrate | setup-token | activate <ログイン名>\n");
    exit(2);
  }
  $config = loadConfig();
  $db = connectDb($config, in_array($command, ['init', 'migrate'], true));
  checkEnvironment($config, $db);
  if (in_array($command, ['init', 'migrate'], true)) {
    migrate($db);
    securityLog('migration.completed');
  }
  if ($command === 'init' || $command === 'setup-token') {
    echo transaction($db, fn() => issueSetupToken($db)), "\n";
  } elseif ($command === 'activate') {
    echo transaction($db, function () use ($db, $argv) {
      $query = $db->prepare('SELECT id FROM users WHERE login = ? AND password_hash IS NULL AND active = 1');
      $query->execute([$argv[2] ?? '']);
      $id = $query->fetchColumn();
      if (!$id) {
        throw new RuntimeException();
      }
      return issueActivation($db, $id);
    }), "\n";
  } else {
    echo 'PHP ', PHP_VERSION, ' / SQLite ', $db->query('SELECT sqlite_version()')->fetchColumn(), "\n";
  }
} catch (Throwable $error) {
  fwrite(STDERR, "処理できません。設定、権限、データ領域、初期設定の状態を確認してください。\n");
  exit(1);
}
