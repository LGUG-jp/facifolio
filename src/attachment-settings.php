<?php
declare(strict_types=1);

function attachmentLimits(PDO $db): array
{
  return $db->query('SELECT * FROM attachment_limits WHERE id=1')->fetch();
}

function attachmentSettings(PDO $db, array $actor): array
{
  if (!canManageDomains($actor)) throw new HttpError(403, '自治体の設定権限が必要です。');
  $query = $db->prepare("SELECT r.user_id,r.department_id,r.domain,u.login,d.name,g.user_id IS NOT NULL AS allowed
    FROM user_department_roles r JOIN users u ON r.user_id=u.id JOIN departments d ON r.department_id=d.id
    JOIN memberships m ON m.user_id=u.id AND m.department_id=d.id
    LEFT JOIN attachment_delete_grants g ON g.user_id=u.id AND g.department_id=d.id AND g.domain=r.domain
    WHERE r.role='staff' AND m.active AND u.active AND u.id<>? ORDER BY d.id,u.login,r.domain");
  $query->execute([$actor['id']]);
  $targets = [];
  foreach ($query as $row) {
    if ($row['allowed'] || featureEnabled($db, $row['department_id'], $row['domain'], 'attachment')) {
      $targets[$row['user_id'] . '-' . $row['department_id'] . '-' . $row['domain']] = $row;
    }
  }
  $limits = attachmentLimits($db);
  $revision = hash('sha256', serialize([$db->query('SELECT revision FROM settings_revision')->fetchColumn(), $targets, $limits]));
  return compact('targets', 'limits', 'revision');
}

function changeAttachmentSettings(PDO $db, array $input): void
{
  transaction($db, function () use ($db, $input) {
    $actor = currentUser($db, true);
    $state = attachmentSettings($db, $actor);
    if (!hash_equals($state['revision'], $input['revision'] ?? '')) {
      throw new HttpError(409, '設定が変更されました。最新の内容を確認してください。', reason: 'VERSION_CONFLICT');
    }
    if (($input['confirm'] ?? '') !== '1') throw new HttpError(422, '変更内容を確認してください。');
    $action = $input['action'] ?? '';
    if ($action === 'limits') {
      $before = $state['limits'];
      $after = [];
      $max = min(33554432, ini_parse_quantity(ini_get('upload_max_filesize')));
      $post = ini_parse_quantity(ini_get('post_max_size'));
      if ($post > 0) $max = min($max, $post - 1048576);
      foreach (ATTACHMENT_KINDS as $kind => $label) {
        $field = $kind . '_bytes';
        $bytes = $input[$field] ?? '';
        if (!preg_match('/\A[1-9][0-9]*\z/', $bytes) || (int) $bytes > $max) {
          throw new HttpError(422, "{$label}の上限は 1 から " . groupDigits($max) . ' バイトの整数で指定してください。', $field);
        }
        $after[$field] = (int) $bytes;
      }
      $change = $db->prepare('UPDATE attachment_limits SET photo_bytes=?,drawing_bytes=?,version=version+1 WHERE id=1');
      $change->execute(array_values($after));
      $target = null;
      $details = compact('before', 'after');
    } elseif ($action === 'grant') {
      $row = $state['targets'][$input['target'] ?? ''] ?? throw new HttpError(403, 'この職員には設定できません。');
      $target = $row['user_id'];
      $unit = $row['department_id'];
      $before = $row['allowed'];
      $after = 1 - $before;
      if (($input['allow'] ?? '') !== (string) $after) throw new HttpError(422, '許可状態を確認してください。');
      $reason = textField($input, 'reason', '変更理由');
      $end = textField($input, 'end_condition', '終了条件', 100, (bool) $after);
      $domain = $row['domain'];
      $change = $db->prepare($after ? 'INSERT INTO attachment_delete_grants(user_id,department_id,domain,granted_by,granted_at) VALUES(?,?,?,?,?)'
        : 'DELETE FROM attachment_delete_grants WHERE user_id=? AND department_id=? AND domain=?');
      $change->execute($after ? [$target, $unit, $domain, $actor['id'], nowJst()] : [$target, $unit, $domain]);
      $details = ['department_id' => $unit] + compact('domain', 'before', 'after', 'reason', 'end');
    } else {
      throw new HttpError(400, '操作を確認してください。');
    }
    if (!$change->rowCount()) throw new RuntimeException('添付設定を保存できませんでした。');
    $db->exec('UPDATE settings_revision SET revision=lower(hex(randomblob(16)))');
    audit($db, $actor['id'], 'attachment.' . $action, $target, $details);
  });
}

function auditAttachmentRevocations(PDO $db, int $actor, int $target, string $cause, ?int $unit = null, ?string $domain = null): void
{
  $query = $db->prepare('SELECT department_id,domain FROM attachment_delete_grants WHERE user_id=?');
  $query->execute([$target]);
  foreach ($query as $row) {
    if (($unit === null || $unit === $row['department_id']) && ($domain === null || $domain === $row['domain'])) {
      audit($db, $actor, 'attachment.grant', $target, $row + ['before' => 1, 'after' => 0, 'cause' => $cause]);
    }
  }
}
