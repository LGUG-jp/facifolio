<?php
declare(strict_types=1);

// 通常接続を遮断し、旧セッションファイルを含めずに復元したデータ領域が対象。
function revokeRestoredCredentials(PDO $db, array $config): void
{
  $sessions = dirname($config['db_path']) . '/sessions';
  if (file_exists($sessions) || is_link($sessions)) {
    throw new RuntimeException('復元先にセッション領域があります。');
  }
  transaction($db, function () use ($db) {
    if ($db->query('PRAGMA integrity_check')->fetchColumn() !== 'ok'
      || $db->query('PRAGMA foreign_key_check')->fetch() !== false
      || !$db->query('SELECT 1 FROM app_settings WHERE setup_completed = 1')->fetchColumn()) {
      throw new RuntimeException('復元データを確認してください。');
    }
    $sessions = $db->exec('DELETE FROM auth_sessions');
    $tokens = $db->exec('UPDATE users SET activation_hash = NULL, activation_expires_at = NULL WHERE activation_hash IS NOT NULL');
    $db->exec('DELETE FROM setup_access');
    audit($db, null, 'restore.revoke', null, ['sessions' => $sessions, 'activations' => $tokens]);
  });
  securityLog('restore_revoked');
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
      $lookup = $db->prepare('SELECT id FROM users WHERE login = ? AND active = 1');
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
