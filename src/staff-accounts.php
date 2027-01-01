<?php
declare(strict_types=1);

const STAFF_STATUS = "CASE WHEN NOT u.active THEN '停止中' WHEN s.reset_required THEN '再設定待ち'
  WHEN u.password_hash IS NULL THEN '初回設定待ち' ELSE '利用中' END";
const STAFF_ASSIGN = ['create', 'add', 'transfer', 'reactivate'];
const STAFF_ISSUE = ['create', 'reissue', 'reset', 'reactivate'];
const STAFF_ROLES = ['viewer' => '閲覧', 'staff' => '閲覧・登録・編集'];

function staffActions(array $staff): array
{
  if (!$staff['active']) return ['reactivate' => '再有効化'];
  $actions = $staff['initial'] ? ['reissue' => '初回設定用の再発行']
    : ['reset' => $staff['reset_required'] ? '再設定用の再発行' : '紛失時の再設定開始'];
  $actions['add'] = '兼務の追加';
  if ($staff['units']) $actions += ['transfer' => '異動', 'end' => '所属終了'];
  $actions['stop'] = '利用停止';
  return $actions;
}

// 競合判定には認証の版と、終了の影響を受ける割当を含める。台帳の名称・内容は取得しない。
function staffSnapshot(PDO $db, int $id): array
{
  $query = $db->prepare('SELECT u.id,u.login,u.active,s.revision,s.reset_required,
    (u.password_hash IS NULL AND NOT s.reset_required) AS initial,' . STAFF_STATUS . ' AS status
    FROM users u JOIN account_states s ON s.user_id=u.id WHERE u.id=? AND NOT u.is_admin');
  $query->execute([$id]);
  $staff = $query->fetch();
  if (!$staff) throw new HttpError(403, '管理対象の職員を選んでください。');
  $query = $db->prepare('SELECT d.id,d.name FROM memberships m JOIN departments d ON d.id=m.department_id
    WHERE m.active AND m.user_id=? ORDER BY d.id');
  $query->execute([$id]);
  $staff['units'] = $query->fetchAll(PDO::FETCH_KEY_PAIR);
  $staff['roles'] = $staff['exceptions'] = [];
  $query = $db->prepare('SELECT department_id,domain,role FROM user_department_roles WHERE user_id=? ORDER BY department_id,domain');
  $query->execute([$id]);
  foreach ($query as $row) $staff['roles'][$row['department_id']][$row['domain']] = $row['role'];
  $staff['grants'] = domainRoleGrants($db, $id);
  $query = $db->prepare('SELECT g.*,f.domain FROM (' . GRANT_ROWS . ') g JOIN facilities f ON f.id=g.facility_id
    WHERE g.user_id=? ORDER BY g.department_id,g.facility_id,g.fiscal_year,g.operation');
  $query->execute([$id]);
  foreach ($query as $row) $staff['exceptions'][$row['department_id']][$row['domain']][] = $row;
  $query = $db->prepare('SELECT department_id,domain,granted_at,granted_by FROM attachment_delete_grants
    WHERE user_id=? ORDER BY department_id,domain');
  $query->execute([$id]);
  foreach ($query as $row) $staff['exceptions'][$row['department_id']][$row['domain']][] = $row;
  $revision = $db->query('SELECT revision FROM settings_revision')->fetchColumn();
  $staff['version'] = hash('sha256', $revision . json_encode($staff, JSON_THROW_ON_ERROR));
  return $staff;
}

function endStaffUnit(PDO $db, int $actor, array $staff, int $unit, string $cause, string $reason): void
{
  $id = $staff['id'];
  foreach ($staff['roles'][$unit] ?? [] as $domain => $before) {
    auditRepairRevocations($db, $actor, $id, $cause, $unit, $domain);
    auditAttachmentRevocations($db, $actor, $id, $cause, $unit, $domain);
    auditRevokedGrants($db, $actor, $staff['grants'][$domain][$unit][$id] ?? [], $cause);
    audit($db, $actor, 'domain.role', $id, compact('domain', 'before', 'cause', 'reason')
      + ['department_id' => $unit, 'after' => 'none']);
  }
  // end_department_role と各役割の削除トリガーで追加資格・例外も終了する。
  $db->prepare('UPDATE memberships SET active=0 WHERE user_id=? AND department_id=?')->execute([$id, $unit]);
}

// 退避後に発行した職員が復元DBにいなくても、そのIDを別人へ渡さない。
function nextStaffId(PDO $db, array $config): int
{
  $journal = openCredentialJournal($db, $config, true);
  return 1 + max((int) $db->query('SELECT max(id) FROM users')->fetchColumn(),
    (int) $journal->query('SELECT max(user_id) FROM changes')->fetchColumn());
}

function changeStaffAccount(PDO $db, array $input): array
{
  $user = currentUser($db);
  if (!canManageDomains($user)) throw new HttpError(403, '自治体の設定権限が必要です。');
  $actor = $user['id'];
  if (isset($input['is_admin'])) throw new HttpError(403, '管理資格は変更できません。');
  $action = $input['action'] ?? '';
  $staff = null;
  if ($action !== 'create') {
    $id = positiveId($input['user_id'] ?? '');
    $staff = staffSnapshot($db, $id);
    if ($staff['version'] !== ($input['version'] ?? '')) {
      throw new HttpError(409, '職員の状態または設定が変わりました。最新の所属と権限を確認してください。', reason: 'VERSION_CONFLICT');
    }
    if (!isset(staffActions($staff)[$action])) throw new HttpError(422, '現在の利用状態ではこの操作はできません。');
  }
  if (($input['confirm'] ?? '') !== '1') throw new HttpError(422, '対象と操作の影響を確認してください。', 'confirm');
  $issue = in_array($action, STAFF_ISSUE, true);
  if ($issue && ($input['verified'] ?? '') !== '1') throw new HttpError(422, '本人確認が必要です。', 'verified');
  $reason = textField($input, 'reason', '変更理由');
  $assign = in_array($action, STAFF_ASSIGN, true);
  if ($assign) {
    $unit = positiveId($input['department_id'] ?? '');
    $domain = $input['domain'] ?? '';
    $role = $input['role'] ?? '';
    if (isset($staff['units'][$unit])) throw new HttpError(422, '既に所属している部署です。', 'department_id');
    if (!isset(STAFF_ROLES[$role])) throw new HttpError(422, '役割を選んでください。', 'role');
    if (!featureEnabled($db, $unit, $domain, 'ledger')) throw new HttpError(422, '所属先で利用できる領域を選んでください。', 'domain');
    $end = textField($input, 'end_condition', '終了条件');
  }
  if ($action === 'create') {
    $login = textField($input, 'login', 'ログイン名', 50);
    $check = $db->prepare('SELECT 1 FROM users WHERE login=? COLLATE NOCASE');
    $check->execute([$login]);
    if ($check->fetchColumn()) throw new HttpError(422, 'このログイン名は既に使われています。', 'login');
    $id = createUser($db, $login, false, nextStaffId($db, $GLOBALS['config']));
  }
  $event = match ($action) {
    'add', 'transfer', 'end' => 'account.membership',
    'reset' => 'password.reset.start',
    default => 'account.' . $action,
  };
  if ($action === 'transfer' || $action === 'end') {
    $old = positiveId($input['old_department_id'] ?? '');
    if (!isset($staff['units'][$old])) throw new HttpError(422, '終了する所属を選んでください。', 'old_department_id');
    endStaffUnit($db, $actor, $staff, $old, $event, $reason);
  }
  if ($action === 'stop') {
    foreach ($staff['units'] as $unit => $name) endStaffUnit($db, $actor, $staff, $unit, $event, $reason);
    $db->prepare('UPDATE users SET active=0 WHERE id=?')->execute([$id]);
  } elseif ($action === 'reactivate') {
    $db->prepare('UPDATE users SET active=1 WHERE id=?')->execute([$id]);
  }
  if ($action === 'reset') {
    $db->prepare('UPDATE account_states SET reset_required=1 WHERE user_id=?')->execute([$id]);
  }
  if ($assign) {
    $db->prepare('INSERT INTO memberships VALUES (?,?,1) ON CONFLICT(user_id,department_id) DO UPDATE SET active=1')->execute([$id, $unit]);
    $db->prepare('INSERT INTO user_department_roles VALUES (?,?,?,?)')->execute([$id, $unit, $domain, $role]);
    audit($db, $actor, 'domain.role', $id, compact('domain', 'reason', 'end')
      + ['department_id' => $unit, 'before' => 'none', 'after' => $role, 'cause' => $event]);
  }
  if ($assign || in_array($action, ['end', 'stop'], true)) {
    $db->exec('UPDATE settings_revision SET revision=lower(hex(randomblob(16)))');
  }
  $token = $issue ? issueActivation($db, $id) : null;
  $after = staffSnapshot($db, $id);
  audit($db, $actor, $event, $id, compact('action', 'reason') + [
    'before' => $staff['status'] ?? null, 'after' => $after['status'], 'units_before' => array_keys($staff['units'] ?? []),
    'units_after' => array_keys($after['units']), 'verified' => $issue,
  ]);
  if ($action !== 'reissue') writeCredentialEvent($db, $id, $event);
  return ['staff' => $after, 'issuedToken' => $token];
}

function staffAccountPage(PDO $db, array &$view, array $input, bool $post): void
{
  $q = textField($input, 'q', '検索条件', 100, false);
  $view['staffQuery'] = $q;
  if ($post) {
    try {
      $result = transaction($db, fn() => changeStaffAccount($db, $input));
    } catch (HttpError $error) {
      if ($error->status !== 422 || $error->field === '' || $error->field === 'login') throw $error;
      throw new HttpError(422, $error->getMessage(), $error->field . '-' . $input['action']);
    }
    $view['input'] = [];
    if ($result['issuedToken'] === null) {
      $_SESSION['staff_saved'] = $result['staff']['id'];
      redirectTo('staff-accounts&user_id=' . $result['staff']['id'] . '&q=' . rawurlencode($q));
    }
    $view += $result;
    return;
  }
  if (!canManageDomains($view['user'])) throw new HttpError(403, '自治体の設定権限が必要です。');
  if (($input['user_id'] ?? '') !== '') {
    $id = positiveId($input['user_id']);
    $view['staff'] = staffSnapshot($db, $id);
    $view['saved'] = ($_SESSION['staff_saved'] ?? null) === $id;
    unset($_SESSION['staff_saved']);
  } else {
    $query = $db->prepare("SELECT u.id,u.login," . STAFF_STATUS . " AS status,
      group_concat(d.name,'、') AS units FROM users u JOIN account_states s ON s.user_id=u.id
      LEFT JOIN memberships m ON m.user_id=u.id AND m.active LEFT JOIN departments d ON d.id=m.department_id
      WHERE NOT u.is_admin GROUP BY u.id HAVING instr(lower(u.login),lower(:q)) OR CAST(u.id AS TEXT)=:q
        OR instr(units,:q) OR instr(status,:q) ORDER BY u.login");
    $query->execute(['q' => $q]);
    $view['staffList'] = $query->fetchAll();
  }
  $units = $db->prepare('SELECT id,name FROM departments WHERE effective_from<=:today AND (effective_to IS NULL OR effective_to>:today) ORDER BY id');
  $units->execute(['today' => substr(nowJst(), 0, 10)]);
  $view['staffUnits'] = array_diff_key($units->fetchAll(PDO::FETCH_KEY_PAIR), $view['staff']['units'] ?? []);
}
