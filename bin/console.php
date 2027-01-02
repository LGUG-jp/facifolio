<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

try {
  $command = $argv[1] ?? '';
  if (in_array($command, ['init', 'check', 'migrate'], true)) {
    passwordBlocklist();
  }
  if ($command === 'init' && isset($argv[2])) {
    if (isset($argv[3]) && $argv[3] !== '--local') {
      throw new InvalidArgumentException();
    }
    $path = createConfig($argv[2], isset($argv[3]));
    putenv('FACIFOLIO_CONFIG_PATH=' . $path);
    echo "FACIFOLIO_CONFIG_PATH=$path\n";
  } elseif (!in_array($command, ['check', 'migrate', 'setup-token', 'activate', 'restore-revoke', 'restore-restrict', 'attachment-maintenance'], true)) {
    fwrite(STDERR, "php bin/console.php init <新規ディレクトリ> [--local] | check | migrate | setup-token | activate <ログイン名> | restore-revoke | restore-restrict | attachment-maintenance [--delete <確認値>]\n");
    exit(2);
  }
  $config = loadConfig();
  $db = connectDb($config, $command === 'init');
  checkEnvironment($config, $db);
  if ($command === 'attachment-maintenance') {
    if ($argc !== 2 && !($argc === 4 && $argv[2] === '--delete' && preg_match('/\A[a-f0-9]{64}\z/', $argv[3]))) {
      fwrite(STDERR, "php bin/console.php attachment-maintenance [--delete <確認値>]\n");
      exit(2);
    }
    require_once __DIR__ . '/attachment-maintenance.php';
    exit(maintainAttachments($db, $config, $argv[3] ?? null) ? 0 : 1);
  }
  if (in_array($command, ['restore-revoke', 'restore-restrict'], true)) {
    if ($argc !== 2) {
      throw new InvalidArgumentException();
    }
    require_once __DIR__ . '/recovery.php';
    if ($command === 'restore-revoke') {
      revokeRestoredCredentials($db, $config);
    } else {
      restrictRestoredUsers($db, $config);
    }
    echo "処理が完了しました。照合が終わるまで通常接続を再開しないでください。\n";
    exit;
  }
  if (in_array($command, ['init', 'migrate'], true)) {
    migrate($db, $config);
    securityLog('migration.completed');
  }
  if ($command === 'init' || $command === 'setup-token') {
    echo transaction($db, fn() => issueSetupToken($db)), "\n";
  } elseif ($command === 'activate') {
    echo transaction($db, function () use ($db, $argv) {
      $query = $db->prepare('SELECT id FROM users JOIN account_states s ON s.user_id=users.id
        WHERE login = ? AND password_hash IS NULL AND active = 1 AND s.reset_required=0');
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
