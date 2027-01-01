<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/records.php';

$sizes = ['--size=small' => 1, '--size=standard' => 10, '--size=large' => 100];
$scale = $sizes[$argv[2] ?? '--size=standard'] ?? null;
if ($argc < 2 || $argc > 3 || !$scale) {
  fwrite(STDERR, "php scripts/demo/generate.php <新規領域の絶対パス> [--size=small|standard|large]\n");
  exit(2);
}
foreach (array_keys(getenv()) as $name) {
  if (str_starts_with(strtoupper((string) $name), 'FACIFOLIO_')) {
    fwrite(STDERR, "FACIFOLIO_ 設定のないシェルで実行してください。\n");
    exit(2);
  }
}

umask(0077);
try {
  $root = externalPath($argv[1], true);
  $path = createConfig($root, true);
  if (!putenv('FACIFOLIO_CONFIG_PATH=' . $path)) throw new RuntimeException();
  $config = loadConfig();
  $db = connectDb($config, true);
  checkEnvironment($config, $db);
  migrate($db, $config);
  startSession($config);
  startSetup($db, transaction($db, fn() => issueSetupToken($db)));
  $key = newKey();
  completeSetup($db, [
    'key' => $key, 'domain' => 'both', 'templates' => standardTemplates('both'),
    'input' => ['municipality' => '青空市（デモ）', 'department' => '施設管理課',
      'admin' => 'demo-admin', 'staff' => 'demo-staff', 'grant' => '1'],
  ], $key);
  session_destroy();
  transaction($db, fn() => demoRecords($db, $scale));
  echo 'デモ生成完了（公園 ', 3 * $scale, ' 件、施設 ', $scale, " 件）。README の手順で demo-staff を有効化してください。\n";
} catch (Throwable $error) {
  fwrite(STDERR, "デモを生成できません。新しい領域のパス、権限、PHP 拡張を確認し、作成途中の領域は使用しないでください。\n");
  exit(1);
}
