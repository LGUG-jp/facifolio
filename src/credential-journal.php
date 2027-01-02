<?php
declare(strict_types=1);

const CREDENTIAL_EVENTS = ['password.initial', 'password.change', 'password.reset', 'password.reset.start',
  'account.create', 'account.stop', 'account.reactivate', 'account.membership'];

function credentialJournalPath(array $config): string
{
  return $config['log_path'] . '/credentials.sqlite';
}

// 本体の版記録が失敗しても、次の移行は異なる導入先IDで準備し直せる。
function pendingJournal(PDO $db, array $config): string
{
  $origin = $db->query('SELECT id FROM credential_origin')->fetchColumn();
  if (!is_string($origin) || !preg_match('/^[a-f0-9]{32}$/D', $origin)) throw new RuntimeException();
  return credentialJournalPath($config) . '.pending-' . $origin;
}

function initializeCredentialJournal(PDO $db, array $config): void
{
  $path = pendingJournal($db, $config);
  if (file_exists(credentialJournalPath($config)) || is_link(credentialJournalPath($config))) {
    throw new RuntimeException('既存の認証変更記録を上書きできません。');
  }
  $file = @fopen($path, 'xb');
  if (!$file) {
    throw new RuntimeException('認証変更記録を新規作成できません。');
  }
  fclose($file);
  $journal = new Pdo\Sqlite('sqlite:' . $path);
  $journal->exec(sprintf('PRAGMA busy_timeout = %d', $config['sqlite_busy_timeout_ms']));
  $journal->exec('PRAGMA journal_mode = DELETE; PRAGMA synchronous = EXTRA');
  transaction($journal, static function () use ($journal, $db) {
    $journal->exec('CREATE TABLE origin (id TEXT PRIMARY KEY NOT NULL);
      CREATE TABLE changes (seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT UNIQUE NOT NULL,
        user_id INTEGER NOT NULL, occurred_at TEXT NOT NULL, event TEXT NOT NULL);
      CREATE INDEX changes_user ON changes(user_id)');
    $journal->prepare('INSERT INTO origin VALUES (?)')->execute([$db->query('SELECT id FROM credential_origin')->fetchColumn()]);
  });
}

// 移行の確定後に限り、同じ導入先の準備済みファイルを使用する。既存記録の欠落時は再生成しない。
function finishCredentialMigration(PDO $db, array $config): void
{
  $path = credentialJournalPath($config);
  if (!file_exists($path) && !is_link($path)) {
    $pending = pendingJournal($db, $config);
    if (is_link($pending) || !is_file($pending) || !rename($pending, $path)) {
      throw new RuntimeException('認証変更記録を確定できません。');
    }
  }
  openCredentialJournal($db, $config, true);
}

function openCredentialJournal(PDO $db, array $config, bool $readOnly): PDO
{
  $path = credentialJournalPath($config);
  if (is_link($path) || !is_file($path)) {
    throw new RuntimeException('認証変更記録がありません。');
  }
  $journal = new Pdo\Sqlite('sqlite:' . $path, null, null, [
    Pdo\Sqlite::ATTR_OPEN_FLAGS => $readOnly ? Pdo\Sqlite::OPEN_READONLY : Pdo\Sqlite::OPEN_READWRITE,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  $journal->exec(sprintf('PRAGMA busy_timeout = %d', $config['sqlite_busy_timeout_ms']));
  $origin = $db->query('SELECT id FROM credential_origin')->fetchColumn();
  if (!$origin || $journal->query('SELECT id FROM origin')->fetchColumn() !== $origin) {
    throw new RuntimeException('認証変更記録の導入先が異なります。');
  }
  return $journal;
}

// 本体側のトランザクションから呼ぶ。別記録を先に確定し、本体の確定失敗時も復元時の停止対象に残す。
function writeCredentialEvent(PDO $db, int $userId, string $event): void
{
  if (!in_array($event, CREDENTIAL_EVENTS, true)) {
    throw new InvalidArgumentException();
  }
  $journal = openCredentialJournal($db, $GLOBALS['config'], false);
  $journal->exec('PRAGMA synchronous = EXTRA');
  $id = newKey();
  $db->prepare('INSERT INTO credential_events (id, user_id) VALUES (?, ?)')->execute([$id, $userId]);
  $journal->prepare('INSERT INTO changes (id, user_id, occurred_at, event) VALUES (?, ?, ?, ?)')
    ->execute([$id, $userId, nowJst(), $event]);
}
