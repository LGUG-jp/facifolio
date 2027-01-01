<?php
declare(strict_types=1);

const AUTH_IDLE_SECONDS = 1800;
const AUTH_LEDGER_SYNC_SECONDS = 30;
const AUTH_MAX_SECONDS = 28800;
const AUTH_TOKEN_SECONDS = 900;
const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_BLOCK_SECONDS = 300;

function startSession(array $config): void
{
  $path = dirname($config['db_path']) . '/sessions';
  if (!is_dir($path) && !mkdir($path, 0700) && !is_dir($path)) {
    throw new RuntimeException('セッション保存先を作成できません。');
  }
  $name = 'FaciFolio' . substr(hash_hmac('sha256', 'cookie', $config['app_secret']), 0, 16);
  if (!session_start([
    'name' => $name,
    'save_handler' => 'files',
    'save_path' => $path,
    'use_strict_mode' => 1,
    'use_cookies' => 1,
    'use_only_cookies' => 1,
    'cookie_path' => '/',
    'cookie_domain' => '',
    'cookie_lifetime' => 0,
    'cookie_secure' => (int) $config['session_cookie_secure'],
    'cookie_httponly' => 1,
    'cookie_samesite' => 'Strict',
    'gc_maxlifetime' => AUTH_MAX_SECONDS,
  ])) {
    throw new RuntimeException('セッションを開始できません。');
  }
}

function renewSession(): void
{
  if (!session_regenerate_id(true)) {
    throw new RuntimeException('セッションを更新できません。');
  }
  $_SESSION = [];
}

function csrfToken(): string
{
  return $_SESSION['csrf'] ??= newKey();
}

function checkCsrf(#[SensitiveParameter] string $token): void
{
  if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
    securityLog('csrf_denied');
    throw new HttpError(403, '画面を開き直してから操作してください。');
  }
}

// 発行・再発行は呼出元の書込トランザクションで監査と同時に確定する。
function issueSetupToken(PDO $db): string
{
  if ($db->query('SELECT 1 FROM app_settings LIMIT 1')->fetchColumn()) {
    throw new HttpError(403, '初期設定は完了しています。');
  }
  $token = newKey();
  $db->prepare('INSERT INTO setup_access (id, token_hash, expires_at) VALUES (1, ?, ?)
    ON CONFLICT(id) DO UPDATE SET token_hash = excluded.token_hash,
    session_hash = NULL, expires_at = excluded.expires_at')
    ->execute([hash('sha256', $token), time() + AUTH_TOKEN_SECONDS]);
  audit($db, null, 'setup_token_issued', null, []);
  return $token;
}

function startSetup(PDO $db, #[SensitiveParameter] string $token): void
{
  transaction($db, function () use ($db, $token) {
    $proof = newKey();
    $claim = $db->prepare('UPDATE setup_access SET token_hash = NULL, session_hash = ?
      WHERE token_hash = ? AND expires_at > ? AND NOT EXISTS (SELECT 1 FROM app_settings)');
    $claim->execute([hash('sha256', $proof), hash('sha256', $token), time()]);
    if ($claim->rowCount() !== 1) {
      securityLog('setup_denied');
      throw new HttpError(401, '初期設定の一時認証情報が無効です。');
    }
    renewSession();
    $_SESSION['setup'] = $proof;
  });
  securityLog('setup_started');
}

function requireSetup(PDO $db): void
{
  $check = $db->prepare('SELECT 1 FROM setup_access WHERE session_hash = ?
    AND expires_at > ? AND NOT EXISTS (SELECT 1 FROM app_settings)');
  $check->execute([hash('sha256', $_SESSION['setup'] ?? ''), time()]);
  if (!$check->fetchColumn()) {
    securityLog('setup_access_denied');
    throw new HttpError(401, '初期設定を開始し直してください。');
  }
}

function finishSetup(PDO $db): void
{
  $db->exec('DELETE FROM setup_access');
}

function createUser(PDO $db, string $login, bool $admin): int
{
  if (!preg_match('/\A[A-Za-z0-9._-]{3,50}\z/', $login)) {
    throw new HttpError(422, 'ログイン名は半角英数字と . _ - の3～50文字で入力してください。');
  }
  $db->prepare('INSERT INTO users (login, is_admin) VALUES (?, ?)')->execute([$login, (int) $admin]);
  return (int) $db->lastInsertId();
}

function issueActivation(PDO $db, int $userId): string
{
  $token = newKey();
  $issue = $db->prepare('UPDATE users SET password_hash = NULL, activation_hash = ?,
    activation_expires_at = ? WHERE id = ? AND active = 1');
  $issue->execute([hash('sha256', $token), time() + AUTH_TOKEN_SECONDS, $userId]);
  if ($issue->rowCount() !== 1) {
    throw new HttpError(404, '有効な利用者が見つかりません。');
  }
  $db->prepare('DELETE FROM auth_sessions WHERE user_id = ?')->execute([$userId]);
  audit($db, null, 'activation_issued', $userId, []);
  return $token;
}

function activate(PDO $db, string $login, #[SensitiveParameter] string $token, #[SensitiveParameter] string $password): void
{
  if (strlen($password) > 72 || str_contains($password, "\0")
      || !mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') < 12) {
    throw new HttpError(422, 'パスワードは12文字以上、72バイト以内で入力してください。', 'password');
  }
  $hash = password_hash($password, PASSWORD_DEFAULT);
  $userId = transaction($db, function () use ($db, $login, $token, $hash) {
    $set = $db->prepare('UPDATE users SET password_hash = ?, activation_hash = NULL,
      activation_expires_at = NULL WHERE login = ? AND active = 1 AND activation_hash = ?
      AND activation_expires_at > ? RETURNING id');
    $set->execute([$hash, $login, hash('sha256', $token), time()]);
    $id = $set->fetchColumn();
    $set->closeCursor();
    if ($id === false) {
      securityLog('activation_denied');
      throw new HttpError(401, 'ログイン名または一時認証情報が無効です。');
    }
    audit($db, $id, 'password_set', $id, []);
    return $id;
  });
  securityLog('activation_used', $userId);
}

function loginBlocked(PDO $db, string $identifier, int $now): bool
{
  $check = $db->prepare('SELECT 1 FROM login_limits WHERE identifier = ? AND blocked_until > ?');
  $check->execute([$identifier, $now]);
  return (bool) $check->fetchColumn();
}

function login(PDO $db, string $login, #[SensitiveParameter] string $password): void
{
  $identifier = hash('sha256', $login);
  $limited = new HttpError(429, '試行回数の上限に達しました。しばらく待ってからお試しください。');
  if (loginBlocked($db, $identifier, time())) {
    securityLog('login_blocked');
    throw $limited;
  }

  // 高コストな照合中に書込ロックを保持しない。未登録名でも同等の計算を行う。
  $lookup = $db->prepare('SELECT id, password_hash FROM users WHERE login = ? AND active = 1');
  $lookup->execute([$login]);
  $user = $lookup->fetch();
  $lookup->closeCursor();
  $hash = $user['password_hash'] ?? null;
  $valid = false;
  $replacement = null;
  if ($hash === null || strlen($password) > 72 || str_contains($password, "\0")) {
    password_hash(newKey(), PASSWORD_DEFAULT);
  } else {
    $valid = password_verify($password, $hash);
    if ($valid && password_needs_rehash($hash, PASSWORD_DEFAULT)) {
      $replacement = password_hash($password, PASSWORD_DEFAULT);
    }
  }

  // 失敗回数も確定してから例外を返す。同時試行や照合中の失効をここで再判定する。
  $limitEvents = [];
  $error = transaction($db, function () use ($db, $identifier, $limited, $user, $login, $hash, $valid, $replacement, &$limitEvents) {
    $now = time();
    if (loginBlocked($db, $identifier, $now)) {
      securityLog('login_blocked');
      return $limited;
    }
    $release = $db->prepare('DELETE FROM login_limits WHERE blocked_until <= ?');
    $release->execute([$now]);
    for ($i = 0; $i < $release->rowCount(); $i++) {
      $limitEvents[] = 'login_limit_released';
    }
    $clear = $db->prepare('DELETE FROM login_failures WHERE identifier = ?');
    if ($valid) {
      $check = $db->prepare('SELECT 1 FROM users WHERE id = ? AND login = ? AND password_hash = ? AND active = 1');
      $check->execute([$user['id'], $login, $hash]);
      $valid = (bool) $check->fetchColumn();
    }
    if (!$valid) {
      securityLog('login_failed');
      $db->prepare('DELETE FROM login_failures WHERE failed_at <= ?')->execute([$now - LOGIN_WINDOW_SECONDS]);
      $db->prepare('INSERT INTO login_failures (identifier, failed_at) VALUES (?, ?)')->execute([$identifier, $now]);
      $count = $db->prepare('SELECT COUNT(*) FROM login_failures WHERE identifier = ?');
      $count->execute([$identifier]);
      if ($count->fetchColumn() >= 5) {
        $clear->execute([$identifier]);
        $db->prepare('INSERT INTO login_limits (identifier, blocked_until) VALUES (?, ?)')
          ->execute([$identifier, $now + LOGIN_BLOCK_SECONDS]);
        $limitEvents[] = 'login_limit_applied';
        return $limited;
      }
      return new HttpError(401, 'ログイン名またはパスワードが正しくありません。');
    }
    $clear->execute([$identifier]);
    if ($replacement !== null) {
      $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$replacement, $user['id']]);
    }
    // 他の職員が台帳を照会中でも、DB 未反映の最終操作が期限内なら削除しない。
    $db->prepare('DELETE FROM auth_sessions WHERE last_seen_at <= ? OR started_at <= ? OR session_hash = ?')
      ->execute([$now - AUTH_IDLE_SECONDS - (AUTH_LEDGER_SYNC_SECONDS - 1), $now - AUTH_MAX_SECONDS, hash('sha256', $_SESSION['auth'] ?? '')]);
    renewSession();
    $_SESSION['auth'] = newKey();
    $db->prepare('INSERT INTO auth_sessions (session_hash, user_id, started_at, last_seen_at) VALUES (?, ?, ?, ?)')
      ->execute([hash('sha256', $_SESSION['auth']), $user['id'], $now, $now]);
    return null;
  });
  foreach ($limitEvents as $event) {
    securityLog($event);
  }
  if ($error !== null) {
    throw $error;
  }
  securityLog('login_success', $user['id']);
}

function currentUser(PDO $db, bool $touch = false, bool $deferTouch = false): array
{
  $key = hash('sha256', $_SESSION['auth'] ?? '');
  $query = $db->prepare('SELECT u.id, u.login, u.is_admin, s.last_seen_at, s.started_at
    FROM auth_sessions s JOIN users u ON u.id = s.user_id WHERE s.session_hash = ? AND u.active = 1');
  $query->execute([$key]);
  $user = $query->fetch();
  $query->closeCursor();
  $now = time();
  // 同じ PHP セッションの台帳操作だけを補う。DB の行が失効・更新されていれば引き継がない。
  $activity = $_SESSION['ledger_activity'] ?? null;
  $seen = $user['last_seen_at'] ?? 0;
  if ($activity && $activity['base'] === $seen) {
    $seen = $activity['at'];
  }
  if (!$user || $seen <= $now - AUTH_IDLE_SECONDS || $user['started_at'] <= $now - AUTH_MAX_SECONDS) {
    securityLog('session_denied');
    throw new HttpError(401, 'ログインしてください。');
  }
  unset($user['started_at']);
  if ($touch && $user['last_seen_at'] < $now) {
    if ($deferTouch && $now - $user['last_seen_at'] < AUTH_LEDGER_SYNC_SECONDS) {
      $_SESSION['ledger_activity'] = ['base' => $user['last_seen_at'], 'at' => $now];
      return $user;
    }
    // 待機中に失効したセッションの期限は延長しない。照合時と同じ行・利用時刻で再判定する。
    $update = $db->prepare('UPDATE auth_sessions SET last_seen_at = unixepoch() WHERE session_hash = ?
      AND last_seen_at = ? AND unixepoch() < ? + ? AND started_at > unixepoch() - ?
      AND EXISTS (SELECT 1 FROM users WHERE id = auth_sessions.user_id AND active = 1)');
    $update->execute([$key, $user['last_seen_at'], $seen, AUTH_IDLE_SECONDS, AUTH_MAX_SECONDS]);
    if (!$update->rowCount()) {
      throw new HttpError(401, 'ログインしてください。');
    }
  }
  return $user;
}

function logout(PDO $db): void
{
  transaction($db, function () use ($db) {
    $db->prepare('DELETE FROM auth_sessions WHERE session_hash = ?')
      ->execute([hash('sha256', $_SESSION['auth'] ?? '')]);
    $db->prepare('DELETE FROM setup_access WHERE session_hash = ?')
      ->execute([hash('sha256', $_SESSION['setup'] ?? '')]);
  });
  renewSession();
  securityLog('logout');
}
