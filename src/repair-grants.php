<?php
declare(strict_types=1);

const GRANT_OPERATIONS = [
  'correct' => '修繕履歴の訂正', 'cancel' => '修繕履歴の取消', 'confirm' => '修繕履歴の原資料確認',
  'utility_confirm' => '光熱費の原資料確認',
];

const GRANT_ROWS = "SELECT user_id,department_id,facility_id,fiscal_year,operation,revision FROM repair_grants
  UNION ALL
  SELECT user_id,department_id,facility_id,fiscal_year,'utility_confirm',revision FROM utility_confirmation_grants";

// 自治体管理者でも台帳の閲覧資格は別。設定に必要な割当と ID だけを扱う。
function repairGrantState(PDO $db, array $user): array
{
  if (!canManageDomains($user)) throw new HttpError(403, '自治体の設定権限が必要です。');
  $query = $db->prepare("SELECT r.user_id,r.domain,r.department_id,u.login,d.name
    FROM user_department_roles r JOIN users u ON u.id=r.user_id
    JOIN memberships m ON m.user_id=u.id AND m.department_id=r.department_id
    JOIN departments d ON d.id=r.department_id
    WHERE r.role='staff' AND u.active AND m.active AND u.id<>? ORDER BY d.id,r.domain,u.login");
  $query->execute([$user['id']]);
  $targets = [];
  foreach ($query as $row) {
    $targets[$row['user_id'] . '-' . $row['department_id'] . '-' . $row['domain']] = $row;
  }
  $grants = $db->query('SELECT g.*,f.domain FROM (' . GRANT_ROWS . ') g JOIN facilities f ON g.facility_id=f.id
    ORDER BY g.user_id,g.department_id,g.facility_id,g.fiscal_year,g.operation')->fetchAll();
  $revision = $db->query('SELECT revision FROM settings_revision')->fetchColumn();
  $revision = hash('sha256', serialize([$revision, $targets, $grants]));
  return compact('targets', 'grants', 'revision');
}

// 新しい付与は有効な業務だけ。停止後も管理者が解除できる既存の割当は別に扱う。
function repairGrantDisplay(PDO $db, array $user): array
{
  $state = repairGrantState($db, $user);
  $assigned = [];
  foreach ($state['grants'] as $grant) {
    $key = $grant['user_id'] . '-' . $grant['department_id'] . '-' . $grant['domain'];
    if (isset($state['targets'][$key])) $assigned[$key][$grant['operation']][] = $grant;
  }
  $available = [];
  $operations = [];
  foreach ($state['targets'] as $key => $person) {
    $unit = $person['department_id'];
    $domain = $person['domain'];
    foreach (GRANT_OPERATIONS as $code => $label) {
      $feature = $code === 'utility_confirm' ? 'utility' : 'repair';
      $enabled = $available[$unit][$domain][$feature] ??= featureEnabled($db, $unit, $domain, $feature);
      if ($enabled || isset($assigned[$key][$code])) $operations[$code][$key] = $enabled;
    }
  }
  return ['targets' => $state['targets'], 'revision' => $state['revision'], 'assigned' => $assigned, 'operations' => $operations];
}

function changeRepairGrant(PDO $db, array $input): void
{
  transaction($db, function () use ($db, $input) {
    $actor = currentUser($db);
    $state = repairGrantState($db, $actor);
    if (!hash_equals($state['revision'], $input['revision'] ?? '')) {
      throw new HttpError(409, '権限が変更されました。設定を確認し直してください。', reason: 'VERSION_CONFLICT');
    }
    $target = $state['targets'][$input['target'] ?? ''] ?? throw new HttpError(403, '対象の職員には設定できません。');
    $facility = positiveId($input['facility_id'] ?? '');
    $year = $input['fiscal_year'] ?? '';
    $operation = $input['operation'] ?? '';
    $allow = $input['allow'] ?? '';
    if (!isset(GRANT_OPERATIONS[$operation]) || !preg_match('/\A[0-9]{4}\z/', $year)
        || !in_array($allow, ['0','1'], true) || ($input['confirm'] ?? '') !== '1') {
      throw new HttpError(422, '年度・操作と設定対象を確認してください。');
    }
    $domain = $target['domain'];
    $unit = $target['department_id'];
    $reason = textField($input, 'reason', '変更理由');
    $end = textField($input, 'end_condition', '終了条件', 100, $allow === '1');
    $utility = $operation === 'utility_confirm';
    $feature = $utility ? 'utility' : 'repair';
    $scope = [$target['user_id'], $unit, $facility, $year];
    if (!$utility) $scope[] = $operation;
    if ($allow === '1') {
      $exists = $db->prepare('SELECT 1 FROM facilities WHERE id=? AND department_id=? AND domain=?');
      $exists->execute([$facility, $unit, $domain]);
      if (!$exists->fetchColumn() || !featureEnabled($db, $unit, $domain, $feature)) {
        throw new HttpError(404, '対象が見つかりません。');
      }
    }
    if ($utility) {
      $sql = $allow === '1'
        ? 'INSERT INTO utility_confirmation_grants(user_id,department_id,facility_id,fiscal_year) VALUES (?,?,?,?) ON CONFLICT DO NOTHING'
        : 'DELETE FROM utility_confirmation_grants WHERE user_id=? AND department_id=? AND facility_id=? AND fiscal_year=?';
    } else {
      $sql = $allow === '1'
        ? 'INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation) VALUES (?,?,?,?,?) ON CONFLICT DO NOTHING'
        : 'DELETE FROM repair_grants WHERE user_id=? AND department_id=? AND facility_id=? AND fiscal_year=? AND operation=?';
    }
    if ($allow === '0') $sql .= ' AND facility_id IN (SELECT id FROM facilities WHERE domain=?)';
    $change = $db->prepare($sql);
    $change->execute($allow === '1' ? $scope : [...$scope, $domain]);
    if (!$change->rowCount()) throw new HttpError(422, '設定済みの権限を確認してください。');
    $db->exec('UPDATE settings_revision SET revision=lower(hex(randomblob(16)))');
    audit($db, $actor['id'], $feature . '.grant', $target['user_id'], [
      'domain' => $domain, 'department_id' => $unit, 'facility_id' => $facility, 'fiscal_year' => (int) $year,
      'operation' => $operation, 'before' => 1 - (int) $allow, 'after' => (int) $allow, 'reason' => $reason, 'end' => $end,
    ]);
  });
}

// 降格・失効のトリガーが消す資格を、同じ書込トランザクションで監査する。
function auditRepairRevocations(PDO $db, int $actor, int $target, string $cause, ?int $unit = null, ?string $domain = null): void
{
  $query = $db->prepare('SELECT g.department_id,g.facility_id,g.fiscal_year,g.operation,f.domain
    FROM (' . GRANT_ROWS . ') g JOIN facilities f ON f.id=g.facility_id WHERE g.user_id=?');
  $query->execute([$target]);
  foreach ($query as $row) {
    if ($unit !== null && ($unit !== $row['department_id'] || $domain !== $row['domain'])) continue;
    $action = $row['operation'] === 'utility_confirm' ? 'utility.grant' : 'repair.grant';
    audit($db, $actor, $action, $target, $row + ['before' => 1, 'after' => 0, 'cause' => $cause]);
  }
}
