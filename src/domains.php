<?php
declare(strict_types=1);

const DOMAIN_NAMES = ['park' => '公園', 'facility' => '施設'];
const LEDGERS = ['park' => 'parks', 'facility' => 'facilities'];
const DOMAIN_FEATURES = [
  'park' => ['ledger' => '公園台帳', 'equipment' => '設備管理', 'inspection' => '点検', 'work_log' => '作業日誌', 'repair' => '修繕履歴', 'utility' => '光熱費', 'budget' => '簡易予算', 'maintenance' => '維持管理', 'projects' => '工事案件', 'attachment' => '写真・図面'],
  'facility' => ['ledger' => '施設台帳', 'repair' => '修繕履歴', 'utility' => '光熱費', 'budget' => '簡易予算', 'maintenance' => '維持管理', 'projects' => '工事案件', 'attachment' => '写真・図面'],
];

function featureEnabled(PDO $db, ?int $department, string $domain, string $feature): bool
{
  if (!isset(DOMAIN_FEATURES[$domain][$feature])) {
    return false;
  }
  $check = $db->prepare("SELECT 1 FROM app_settings s
    LEFT JOIN departments d ON d.id = :dept
    WHERE s.id = 1 AND s.setup_completed = 1
      AND (:dept IS NULL OR (d.effective_from <= :today AND (d.effective_to IS NULL OR d.effective_to > :today)))
      AND ((:domain = 'park' AND s.parks_enabled AND (:dept IS NULL OR d.parks_enabled))
        OR (:domain = 'facility' AND EXISTS (SELECT 1 FROM template_applications WHERE domain = 'facility')))
      AND NOT EXISTS (SELECT 1 FROM feature_limits
        WHERE domain = :domain AND feature IN ('ledger', :feature)
          AND (department_id IS NULL OR department_id = :dept))");
  $check->execute(['dept' => $department, 'today' => substr(nowJst(), 0, 10), 'domain' => $domain, 'feature' => $feature]);
  return (bool) $check->fetchColumn();
}

function hasUtilitySettings(PDO $db): bool
{
  return featureEnabled($db, null, 'park', 'utility') || featureEnabled($db, null, 'facility', 'utility');
}

function domainAccess(PDO $db, int $userId, string $domain, string $feature = 'ledger'): array
{
  $query = $db->prepare('SELECT d.id, d.name, r.role FROM user_department_roles r
    JOIN users u ON u.id = r.user_id AND u.active = 1
    JOIN memberships m ON m.user_id = r.user_id AND m.department_id = r.department_id
    JOIN departments d ON d.id = m.department_id
    WHERE r.user_id = ? AND r.domain = ? AND m.active = 1 ORDER BY d.id');
  $query->execute([$userId, $domain]);
  $departments = [];
  foreach ($query as $row) {
    if (featureEnabled($db, $row['id'], $domain, $feature)) {
      $departments[$row['id']] = $row;
    }
  }
  return $departments;
}

function availableDomains(PDO $db, int $userId): array
{
  return array_filter(LEDGERS, fn($domain) => domainAccess($db, $userId, $domain), ARRAY_FILTER_USE_KEY);
}

function canManageDomains(array $user): bool
{
  return $user['is_admin'] === 1;
}

// 設定資格では件数を開示しない。認可した範囲内だけで集計し、設定の版にも含める。
function featureImpact(PDO $db, int $userId): array
{
  $impact = [];
  foreach (DOMAIN_FEATURES as $domain => $features) {
    foreach ($features as $feature => $label) {
      $sql = match ($feature) {
        'budget' => "SELECT count(*) AS 年度予算 FROM budgets f WHERE f.record_status='active' AND f.domain=? AND f.department_id=?",
        'maintenance' => "SELECT count(*) AS 維持管理記録,
          count(*) FILTER (WHERE EXISTS (SELECT 1 FROM contract_targets t
            WHERE t.contract_id=f.id AND t.equipment_id IS NOT NULL)) AS 設備対象の維持管理
          FROM contracts f WHERE f.category='maintenance' AND NOT EXISTS (
            SELECT 1 FROM contract_targets t JOIN facilities p ON p.id=t.facility_id
            WHERE t.contract_id=f.id AND (p.department_id<>f.department_id OR p.domain<>f.domain
              OR (t.equipment_id IS NOT NULL AND CAST(? AS INTEGER)=0))) AND f.domain=? AND f.department_id=?",
        'projects' => "WITH scope AS (
          SELECT f.id,
            EXISTS (SELECT 1 FROM contract_targets t WHERE t.contract_id=f.id AND t.equipment_id IS NOT NULL) AS equipment,
            EXISTS (SELECT 1 FROM work_orders w JOIN work_order_inspections i ON i.work_order_id=w.id
              WHERE w.contract_id=f.id) AS inspection
          FROM contracts f WHERE f.category='project' AND f.domain=:domain AND f.department_id=:unit
            AND NOT EXISTS (SELECT 1 FROM contract_targets t JOIN facilities p ON p.id=t.facility_id
              WHERE t.contract_id=f.id AND (p.department_id<>f.department_id OR p.domain<>f.domain))
            AND NOT EXISTS (SELECT 1 FROM work_orders w JOIN facilities p ON p.id=w.facility_id
              LEFT JOIN work_order_equipment we ON we.work_order_id=w.id
              LEFT JOIN equipments e ON e.id=we.equipment_id
              WHERE w.contract_id=f.id AND (p.department_id<>f.department_id OR p.domain<>f.domain
                OR e.facility_id<>w.facility_id OR (we.equipment_id IS NOT NULL AND :equipment='0')))
            AND NOT EXISTS (SELECT 1 FROM work_orders w JOIN work_order_inspections wi ON wi.work_order_id=w.id
              JOIN inspections i ON i.id=wi.inspection_id WHERE w.contract_id=f.id
                AND (i.facility_id<>w.facility_id OR (i.equipment_id IS NOT NULL AND :equipment='0')))
          )
          SELECT count(*) AS 工事記録, count(*) FILTER (WHERE equipment) AS 設備対象の工事,
            count(*) FILTER (WHERE inspection) AS 指摘付き工事
          FROM scope WHERE (:equipment='1' OR NOT equipment) AND (:inspection='1' OR NOT inspection)",
        'ledger' => 'SELECT count(*) AS 台帳, count(r.facility_id) AS 登録履歴 FROM facilities f
          LEFT JOIN ledger_registrations r ON r.facility_id=f.id',
        'equipment' => 'SELECT count(*) AS 設備 FROM facilities f JOIN equipments e ON e.facility_id=f.id',
        'utility' => "SELECT count(DISTINCT c.id) AS 光熱費契約, count(b.id) AS 光熱費明細
          FROM facilities f JOIN utility_contracts c ON c.facility_id=f.id
          LEFT JOIN utility_records b ON b.contract_id=c.id AND b.record_status='active'",
        'attachment' => "WITH RECURSIVE scope AS (
            SELECT id FROM facilities WHERE domain=:domain AND department_id=:unit
          ), equipment(id,origin) AS (
            SELECT e.id,e.transferred_from_equipment_id FROM equipments e JOIN scope s ON s.id=e.facility_id
              WHERE :equipment='1' AND NOT EXISTS (SELECT 1 FROM equipments n WHERE n.transferred_from_equipment_id=e.id)
            UNION ALL SELECT e.id,e.transferred_from_equipment_id FROM equipments e JOIN equipment c ON e.id=c.origin
          )
          SELECT count(*) AS 添付,
            count(*) FILTER (WHERE a.target_type='inspection') AS 点検添付,
            count(*) FILTER (WHERE a.target_type='work_log') AS 作業添付,
            count(*) FILTER (WHERE a.target_type IN ('repair_before','repair_after')) AS 修繕添付,
            count(*) FILTER (WHERE a.target_type='equipment' OR coalesce(i.equipment_id,w.equipment_id,r.equipment_id) IS NOT NULL
              OR EXISTS (SELECT 1 FROM work_order_equipment we WHERE we.work_order_id=r.work_order_id)) AS 設備添付
          FROM attachments a
          LEFT JOIN inspections i ON a.target_type='inspection' AND i.id=a.target_id
          LEFT JOIN work_logs w ON a.target_type='work_log' AND w.id=a.target_id
          LEFT JOIN repairs r ON a.target_type IN ('repair_before','repair_after') AND r.id=a.target_id
          WHERE a.deleted_at IS NULL AND (
            (a.target_type='equipment' AND a.target_id IN (SELECT id FROM equipment))
            OR (a.facility_id IN (SELECT id FROM scope) AND CASE a.target_type
              WHEN 'ledger' THEN 1
              WHEN 'inspection' THEN :inspection='1' AND (:equipment='1' OR i.equipment_id IS NULL)
              WHEN 'work_log' THEN :work_log='1' AND (:equipment='1' OR w.equipment_id IS NULL)
              ELSE a.target_type IN ('repair_before','repair_after') AND :repair='1'
                AND (:equipment='1' OR (r.equipment_id IS NULL AND NOT EXISTS
                  (SELECT 1 FROM work_order_equipment we WHERE we.work_order_id=r.work_order_id)))
            END))",
        'work_log' => "SELECT count(*) AS 作業実績, count(w.equipment_id) AS 設備作業
          FROM facilities f JOIN work_logs w ON w.facility_id=f.id AND w.record_status='active'
          AND (w.equipment_id IS NULL OR CAST(? AS INTEGER)=1)",
        'repair' => "SELECT count(*) AS 修繕実績, count(*) FILTER (WHERE i.equipment_id IS NOT NULL OR EXISTS
            (SELECT 1 FROM work_order_equipment we WHERE we.work_order_id=i.work_order_id)) AS 設備修繕
          FROM facilities f JOIN repairs i ON i.facility_id=f.id AND i.record_status='active'
          AND (CAST(? AS INTEGER)=1 OR (i.equipment_id IS NULL AND NOT EXISTS
            (SELECT 1 FROM work_order_equipment we WHERE we.work_order_id=i.work_order_id)))",
        'inspection' => "SELECT count(*) AS 点検実績, count(i.equipment_id) AS 設備点検
          FROM facilities f JOIN inspections i ON i.facility_id=f.id AND i.record_status='active'
          AND (i.equipment_id IS NULL OR CAST(? AS INTEGER)=1)",
      };
      $query = $db->prepare(in_array($feature, ['attachment', 'budget', 'maintenance', 'projects'], true) ? $sql : $sql . ' WHERE f.domain=? AND f.department_id=?');
      foreach (domainAccess($db, $userId, $domain, $feature) as $unit => $row) {
        $params = [$domain, $unit];
        if ($feature === 'attachment' || $feature === 'projects') {
          $params = compact('domain', 'unit');
          $scopes = $feature === 'projects' ? ['equipment', 'inspection'] : ['equipment', 'inspection', 'work_log', 'repair'];
          foreach ($scopes as $scope) {
            $params[$scope] = featureEnabled($db, $unit, $domain, $scope) ? '1' : '0';
          }
        } elseif (in_array($feature, ['inspection', 'work_log', 'repair', 'maintenance'], true)) {
          array_unshift($params, (int) featureEnabled($db, $unit, $domain, 'equipment'));
        }
        $query->execute($params);
        foreach ($query->fetch() as $key => $count) {
          // 台帳の停止は配下の全機能、設備の停止は設備に対する点検にも及ぶ。
          $affected = match ($key) {
            '点検添付', '指摘付き工事' => isset($impact[$domain][$unit]['inspection']) ? ['inspection'] : [],
            '作業添付' => isset($impact[$domain][$unit]['work_log']) ? ['work_log'] : [],
            '修繕添付' => isset($impact[$domain][$unit]['repair']) ? ['repair'] : [],
            '設備添付', '設備点検', '設備作業', '設備修繕', '設備対象の工事', '設備対象の維持管理' => isset($impact[$domain][$unit]['equipment']) ? ['equipment'] : [],
            '設備', '点検実績', '作業実績', '修繕実績', '光熱費契約', '光熱費明細', '年度予算', '維持管理記録', '工事記録', '添付' => [$feature, 'ledger'],
            default => [$feature],
          };
          foreach ($affected as $scope) {
            $impact[$domain][$unit][$scope][$key] = $count;
            $impact[$domain][0][$scope][$key] = ($impact[$domain][0][$scope][$key] ?? 0) + $count;
          }
        }
      }
    }
  }
  return $impact;
}

function lastEnabledDomain(PDO $db, string $domain): bool
{
  foreach (DOMAIN_NAMES as $other => $label) {
    if ($other !== $domain && featureEnabled($db, null, $other, 'ledger')) {
      return false;
    }
  }
  return true;
}

// 台帳権限の変更でトリガーが削除する資格を、変更前の同じトランザクションで取得する。
function domainRoleGrants(PDO $db, ?int $target = null): array
{
  $grants = [];
  foreach (EQUIPMENT_GRANTS as $action => $grant) {
    $domain = $grant['domain'] ?? 'park';
    $sql = "SELECT user_id, department_id, allowed, revision FROM {$grant['table']} WHERE domain=?";
    if ($grant['table'] === 'history_import_grants') $sql .= ' AND feature=' . $db->quote($grant['feature']);
    $query = $db->prepare($sql . ($target === null ? '' : ' AND user_id=?') . ' ORDER BY department_id, user_id');
    $query->execute($target === null ? [$domain] : [$domain, $target]);
    foreach ($query as $row) {
      $grants[$domain][$row['department_id']][$row['user_id']][$action] = $row;
    }
  }
  return $grants;
}

function auditRevokedGrants(PDO $db, int $actor, array $grants, string $cause): void
{
  foreach ($grants as $action => $grant) {
    if ($grant['allowed']) {
      audit($db, $actor, EQUIPMENT_GRANTS[$action]['event'], $grant['user_id'], [
        'domain' => EQUIPMENT_GRANTS[$action]['domain'] ?? 'park', 'department_id' => $grant['department_id'],
        'before' => true, 'after' => false, 'cause' => $cause,
      ]);
    }
  }
}

function settingsState(PDO $db, array $user): array
{
  if (!canManageDomains($user)) {
    throw new HttpError(403, '自治体の設定権限が必要です。');
  }
  $staff = $db->prepare('SELECT id, login FROM users WHERE active AND id <> ? ORDER BY login');
  $staff->execute([$user['id']]);
  $users = $staff->fetchAll(PDO::FETCH_KEY_PAIR);
  $units = $db->prepare('SELECT id, name FROM departments
    WHERE effective_from <= ? AND (effective_to IS NULL OR effective_to > ?) ORDER BY id');
  $today = substr(nowJst(), 0, 10);
  $units->execute([$today, $today]);
  $departments = $units->fetchAll(PDO::FETCH_KEY_PAIR);
  $roles = $limits = [];
  foreach ($db->query('SELECT * FROM user_department_roles ORDER BY user_id, department_id, domain') as $row) {
    if (isset($users[$row['user_id']], $departments[$row['department_id']])) {
      $roles[$row['domain']][$row['department_id']][$row['user_id']] = $row['role'];
    }
  }
  foreach ($db->query('SELECT * FROM feature_limits ORDER BY domain, department_id, feature') as $row) {
    $limits[$row['domain']][$row['department_id'] ?? 0][$row['feature']] = true;
  }
  if (!(int) $db->query('SELECT parks_enabled FROM app_settings WHERE id=1')->fetchColumn()) {
    $limits['park'][0]['ledger'] = true;
  }
  foreach ($db->query('SELECT id FROM departments WHERE parks_enabled=0') as $unit) {
    $limits['park'][$unit['id']]['ledger'] = true;
  }
  $applications = $db->query('SELECT domain, version FROM template_applications ORDER BY domain')->fetchAll(PDO::FETCH_KEY_PAIR);
  $templates = standardTemplates('both');
  $preview = templatePreview($db, $templates);
  $state = compact('departments', 'users', 'roles', 'limits', 'applications', 'templates', 'preview');
  $state['grants'] = domainRoleGrants($db);
  // 役割変更で失効する個別許可も確認した版に含める。台帳の名称や履歴は取得しない。
  $state['revocations'] = [];
  foreach ($db->query('SELECT g.*,f.domain FROM (' . GRANT_ROWS . ') g JOIN facilities f ON f.id=g.facility_id
    ORDER BY g.user_id,g.department_id,g.facility_id,g.fiscal_year,g.operation') as $grant) {
    $state['revocations'][$grant['domain']][$grant['department_id']][$grant['user_id']][] = $grant;
  }
  foreach ($db->query('SELECT user_id,department_id,domain,granted_at FROM attachment_delete_grants ORDER BY domain,user_id,department_id') as $grant) {
    $state['revocations'][$grant['domain']][$grant['department_id']][$grant['user_id']][] = $grant;
  }
  $state['utilitySettings'] = hasUtilitySettings($db);
  $state['impact'] = featureImpact($db, $user['id']);
  $revision = $db->query('SELECT revision FROM settings_revision')->fetchColumn();
  $state['revision'] = hash('sha256', $revision . json_encode($state, JSON_THROW_ON_ERROR));
  return $state;
}

function changeSettings(PDO $db, array $input): void
{
  transaction($db, function () use ($db, $input) {
    $user = currentUser($db);
    $state = settingsState($db, $user);
    if (!hash_equals($state['revision'], $input['revision'] ?? '')) {
      throw new HttpError(409, '設定が変わりました。現在の内容を確認し直してください。', reason: 'VERSION_CONFLICT');
    }
    if (($input['confirm'] ?? '') !== '1') {
      throw new HttpError(422, '変更する対象と影響を確認してください。');
    }
    $actor = $user['id'];
    $action = $input['action'] ?? '';
    $domain = $input['domain'] ?? '';
    if ($action === 'department') {
      $name = textField($input, 'department', '部署名');
      if (in_array($name, $state['departments'], true)) {
        throw new HttpError(422, '同名の部署が既にあります。', 'department');
      }
      $db->prepare('INSERT INTO departments(name, effective_from) VALUES (?, ?)')->execute([$name, substr(nowJst(), 0, 10)]);
      audit($db, $actor, 'department.create', (int) $db->lastInsertId(), ['name' => $name]);
    } elseif (!isset(DOMAIN_NAMES[$domain])) {
      throw new HttpError(422, '領域を選んでください。');
    } elseif ($action === 'template') {
      $key = $db->query('SELECT idempotency_key FROM app_settings')->fetchColumn();
      $selected = [];
      foreach (['common', $domain] as $part) {
        foreach ($state['preview'][$part] as $item => $data) {
          if ($data['state'] === '追加' && ($input['add_' . bin2hex($item)] ?? '') === '1') {
            $selected[] = $item;
          }
        }
      }
      applyTemplates($db, array_intersect_key($state['templates'], ['common' => true, $domain => true]), $key, $actor, $selected);
      if ($domain === 'park' && !isset($state['applications']['park'])) {
        $db->exec('UPDATE app_settings SET parks_enabled = 1');
      }
    } else {
      if (!isset($state['applications'][$domain])) {
        throw new HttpError(403, '先に標準設定を適用してください。');
      }
      $department = ($input['department_id'] ?? '') === '0' ? 0 : positiveId($input['department_id'] ?? '');
      if ($department && !isset($state['departments'][$department])) {
        throw new HttpError(404, '対象が見つかりません。');
      }
      $details = ['domain' => $domain, 'department_id' => $department ?: null];
      if ($action === 'role' && $department) {
        $target = positiveId($input['user_id'] ?? '');
        if (!isset($state['users'][$target])) {
          throw new HttpError(403, '対象の職員には設定できません。');
        }
        $before = $state['roles'][$domain][$department][$target] ?? 'none';
        $after = $input['role'] ?? '';
        if (!in_array($after, ['none', 'viewer', 'staff'], true) || $before === $after) {
          throw new HttpError(422, '変更後の権限を選んでください。');
        }
        $reason = textField($input, 'reason', '変更理由');
        $end = textField($input, 'end_condition', '終了条件', 100, $after !== 'none');
        if ($before === 'staff') {
          auditRepairRevocations($db, $actor, $target, 'domain.role', $department, $domain);
          auditAttachmentRevocations($db, $actor, $target, 'domain.role', $department, $domain);
        }
        if ($after === 'none') {
          $db->prepare('DELETE FROM user_department_roles WHERE user_id=? AND department_id=? AND domain=?')
            ->execute([$target, $department, $domain]);
        } else {
          $db->prepare('INSERT INTO memberships VALUES (?, ?, 1) ON CONFLICT(user_id, department_id) DO UPDATE SET active=1')
            ->execute([$target, $department]);
          $db->prepare('INSERT INTO user_department_roles VALUES (?, ?, ?, ?)
            ON CONFLICT(user_id, department_id, domain) DO UPDATE SET role=excluded.role')
            ->execute([$target, $department, $domain, $after]);
        }
        audit($db, $actor, 'domain.role', $target, $details + compact('before', 'after', 'reason', 'end'));
        if ($before !== 'none') {
          auditRevokedGrants($db, $actor, $state['grants'][$domain][$department][$target] ?? [], 'domain.role');
        }
      } elseif ($action === 'feature') {
        $feature = $input['feature'] ?? '';
        $before = !isset($state['limits'][$domain][$department][$feature]);
        if (!isset(DOMAIN_FEATURES[$domain][$feature]) || ($input['enabled'] ?? '') !== ($before ? '0' : '1')) {
          throw new HttpError(422, '変更する機能を確認してください。');
        }
        if (!$department && $before && $feature === 'ledger' && lastEnabledDomain($db, $domain)) {
          throw new HttpError(422, '自治体で利用する領域を一つ以上残してください。');
        }
        if (!$before && $department && !featureEnabled($db, null, $domain, $feature)) {
          throw new HttpError(403, '自治体で無効な機能は部署で有効にできません。');
        }
        if ($domain === 'park' && $feature === 'ledger') {
          // 公園台帳の有効状態は旧版と同じ列で管理する。
          $db->prepare($department ? 'UPDATE departments SET parks_enabled=? WHERE id=?'
            : 'UPDATE app_settings SET parks_enabled=? WHERE id=?')->execute([(int) !$before, $department ?: 1]);
        } else {
          $db->prepare($before ? 'INSERT INTO feature_limits VALUES (?, ?, ?)'
            : 'DELETE FROM feature_limits WHERE domain=? AND feature=? AND department_id IS ?')
            ->execute([$domain, $feature, $department ?: null]);
        }
        audit($db, $actor, 'domain.feature', $department ?: null,
          $details + ['feature' => $feature, 'before' => $before, 'after' => !$before]);
      } else {
        throw new HttpError(422, '操作を確認してください。');
      }
    }
    $db->exec('UPDATE settings_revision SET revision = lower(hex(randomblob(16)))');
  });
}

// 現所管で認可した台帳の登録実績を、登録当時の部署別に数える。
function registrationHistory(PDO $db, int $department, string $domain, string $year): array
{
  $today = nowJst();
  $current = (int) substr($today, 0, 4) - (int) (substr($today, 5, 2) < '04');
  $year = $year === '' ? (string) $current : $year;
  if (!preg_match('/^[1-9][0-9]{3}$/D', $year) || (int) $year > $current) {
    throw new HttpError(422, '年度は今年度までの西暦4桁で指定してください。');
  }
  $query = $db->prepare('SELECT r.facility_id, r.registered_on, r.department_id, r.name, r.department_name AS department
    FROM facilities f JOIN ledger_registrations r ON r.facility_id = f.id
    WHERE f.department_id = ? AND f.domain = ? AND r.registered_on >= ? AND r.registered_on < ?
    ORDER BY r.department_id, r.registered_on, r.facility_id');
  $query->execute([$department, $domain, $year . '-04-01', ((int) $year + 1) . '-04-01']);
  $groups = [];
  foreach ($query as $row) {
    $groups[$row['department_id']][] = $row;
  }
  return compact('current', 'year', 'groups');
}
