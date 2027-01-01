<?php
declare(strict_types=1);

// 稼働停止時の別記録を照合する。退避側にもあるはずの記録が一つでも欠けたら対象を限定できない。
function restoredCredentialDifferences(PDO $db, array $config): ?array
{
  $path = credentialJournalPath($config);
  $expected = getenv('FACIFOLIO_CREDENTIAL_SHA256');
  if (!$expected || !is_file($path) || is_link($path) || file_exists($path . '-journal')
    || file_exists($path . '-wal') || @hash_file('sha256', $path) !== strtolower($expected)) {
    return null;
  }
  try {
    $journal = openCredentialJournal($db, $config, true);
    if ($journal->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
      return null;
    }
    $lookup = $db->prepare('SELECT user_id FROM credential_events WHERE id = ?');
    $remaining = $db->query('SELECT count(*) FROM credential_events')->fetchColumn();
    $sequence = 0;
    $missing = [];
    foreach ($journal->query('SELECT seq, id, user_id, occurred_at, event FROM changes ORDER BY seq') as $row) {
      if ($row['seq'] !== ++$sequence || !preg_match('/^[0-9a-f]{32}$/D', $row['id'])
        || !is_int($row['user_id']) || $row['user_id'] < 1 || !$row['occurred_at']
        || !in_array($row['event'], CREDENTIAL_EVENTS, true)) {
        return null;
      }
      $lookup->execute([$row['id']]);
      $user = $lookup->fetchColumn();
      if ($user === false) {
        $missing[$row['user_id']][$row['id']] = $row['event'];
      } elseif ($user !== $row['user_id']) {
        return null;
      } else {
        --$remaining;
      }
    }
    $last = $journal->query("SELECT seq FROM sqlite_sequence WHERE name='changes'")->fetchColumn();
    return $remaining === 0 && $sequence === (int) $last ? $missing : null;
  } catch (RuntimeException) {
    // 読めない場合や旧版で照合元がない場合も、旧資格は残さない。
    return null;
  }
}

// 通常接続を遮断し、旧セッションファイルを含めずに復元したデータ領域が対象。
function revokeRestoredCredentials(PDO $db, array $config): void
{
  $sessions = dirname($config['db_path']) . '/sessions';
  if (file_exists($sessions) || is_link($sessions)) {
    throw new RuntimeException('復元先にセッション領域があります。');
  }
  $blocked = transaction($db, function () use ($db, $config) {
    if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok'
      || $db->query('PRAGMA foreign_key_check')->fetch() !== false
      || !$db->query('SELECT 1 FROM app_settings WHERE setup_completed = 1')->fetchColumn()) {
      throw new RuntimeException('復元データを確認してください。');
    }
    $sessions = $db->exec('DELETE FROM auth_sessions');
    $tokens = $db->exec('UPDATE users SET activation_hash = NULL, activation_expires_at = NULL WHERE activation_hash IS NOT NULL');
    $db->exec('DELETE FROM setup_access');
    $differences = restoredCredentialDifferences($db, $config);
    $disable = $db->prepare('UPDATE users SET active = 0 WHERE id = ?');
    $acknowledge = $differences ? $db->prepare('INSERT INTO credential_events (id, user_id) VALUES (?, ?)') : null;
    $stopped = 0;
    $blocked = $differences === null;
    foreach ($db->query('SELECT id, active, is_admin FROM users')->fetchAll() as $user) {
      $id = $user['id'];
      if ($differences !== null && !isset($differences[$id])) {
        continue;
      }
      if ($user['active']) {
        $disable->execute([$id]);
        audit($db, null, 'restore.stop', $id, ['before' => 'active', 'after' => 'inactive',
          'cause' => $differences === null ? 'journal.unavailable' : 'journal.difference']);
        ++$stopped;
      }
      $blocked = $blocked || $user['is_admin'];
      // 停止済みの差分を記録し、再設定後の次の退避では同じ変更を再適用しない。
      if (array_intersect($differences[$id] ?? [], ['password.initial', 'password.change', 'password.reset.start', 'password.reset'])) {
        $db->prepare('UPDATE account_states SET reset_required=1 WHERE user_id=?')->execute([$id]);
      }
      foreach ($differences[$id] ?? [] as $eventId => $event) {
        $acknowledge->execute([$eventId, $id]);
      }
    }
    audit($db, null, 'restore.revoke', null, ['sessions' => $sessions, 'activations' => $tokens,
      'stopped' => $stopped, 'journal_verified' => $differences !== null]);
    return $blocked || $db->query('SELECT 1 FROM users WHERE is_admin = 1 AND active = 0')->fetchColumn();
  });
  securityLog('restore_revoked');
  if ($blocked) {
    fwrite(STDERR, "失効処理は確定しました。認証変更記録の不足または管理者停止のため保守を解除せず、別途承認を受けてください。\n");
    throw new RuntimeException();
  }
}

// 運用担当者に管理資格を与えない。現任管理者の再認証後も、権限を弱める操作だけを許可する。
function restrictRestoredUsers(PDO $db, array $config): void
{
  if (stream_isatty(STDIN)) {
    throw new RuntimeException('保護された標準入力が必要です。');
  }
  $input = json_decode(stream_get_contents(STDIN), false, flags: JSON_THROW_ON_ERROR);
  if (!is_string($input->admin ?? null) || !is_string($input->password ?? null)
    || !is_array($input->changes ?? null) || !$input->changes) {
    throw new InvalidArgumentException();
  }
  startSession($config);
  login($db, $input->admin, $input->password);
  try {
    transaction($db, function () use ($db, $input) {
      $actor = currentUser($db);
      if (!$actor['is_admin']) {
        securityLog('restore_denied', $actor['id']);
        throw new RuntimeException('管理資格が必要です。');
      }
      $lookup = $db->prepare('SELECT id FROM users WHERE login = ? AND active = 1 AND is_admin = 0');
      $disable = $db->prepare('UPDATE users SET active = 0 WHERE id = ?');
      $viewer = $db->prepare("UPDATE user_department_roles SET role = 'viewer'
        WHERE user_id = ? AND department_id = ? AND domain = ? AND role = 'staff'");
      $remove = $db->prepare('DELETE FROM user_department_roles WHERE user_id=? AND department_id=? AND domain=? RETURNING role');
      foreach ($input->changes as $change) {
        if (!is_string($change->login ?? null) || !is_string($change->action ?? null)) {
          throw new InvalidArgumentException();
        }
        $lookup->execute([$change->login]);
        $id = $lookup->fetchColumn();
        $lookup->closeCursor();
        if (!$id || $id === $actor['id']) {
          throw new InvalidArgumentException();
        }
        if ($change->action === 'disable' && count((array) $change) === 2) {
          $grants = domainRoleGrants($db, $id);
          auditRepairRevocations($db, $actor['id'], $id, 'restore.disable');
          auditAttachmentRevocations($db, $actor['id'], $id, 'restore.disable');
          $disable->execute([$id]);
          audit($db, $actor['id'], 'restore.disable', $id, []);
          foreach ($grants as $units) {
            foreach ($units as $unit) {
              auditRevokedGrants($db, $actor['id'], $unit[$id], 'restore.disable');
            }
          }
        } elseif (in_array($change->action, ['park.viewer', 'facility.viewer', 'park.remove', 'facility.remove'], true) && is_int($change->department_id ?? null) && count((array) $change) === 3) {
          [$domain, $operation] = explode('.', $change->action);
          $grants = domainRoleGrants($db, $id)[$domain][$change->department_id][$id] ?? [];
          $restrict = $operation === 'viewer' ? $viewer : $remove;
          auditRepairRevocations($db, $actor['id'], $id, 'restore.' . $change->action, $change->department_id, $domain);
          auditAttachmentRevocations($db, $actor['id'], $id, 'restore.' . $change->action, $change->department_id, $domain);
          $restrict->execute([$id, $change->department_id, $domain]);
          $before = $operation === 'viewer' ? ($viewer->rowCount() === 1 ? 'staff' : false) : $remove->fetchColumn();
          $restrict->closeCursor();
          if ($before === false) {
            throw new InvalidArgumentException();
          }
          audit($db, $actor['id'], 'restore.' . $change->action, $id, [
            'domain' => $domain, 'department_id' => $change->department_id,
            'before' => $before, 'after' => $operation === 'viewer' ? 'viewer' : 'none',
          ]);
          auditRevokedGrants($db, $actor['id'], $grants, 'restore.' . $change->action);
        } else {
          throw new InvalidArgumentException();
        }
      }
    });
    securityLog('restore_restricted');
  } finally {
    logout($db);
  }
}
