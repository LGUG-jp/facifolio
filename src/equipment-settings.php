<?php
declare(strict_types=1);

const EQUIPMENT_RULE_LABELS = ['required' => '必須', 'optional' => '任意', 'none' => '不要'];
const EQUIPMENT_GRANTS = [
  'park-csv-grant' => ['feature' => 'ledger', 'table' => 'park_csv_grants', 'label' => '公園の追加項目のCSV更新権限', 'event' => 'park.csv_grant'],
  'park-import-grant' => ['feature' => 'ledger', 'table' => 'park_import_grants', 'label' => '公園のCSV新規登録権限', 'event' => 'park.import_grant'],
  'park-report-grant' => ['feature' => 'ledger', 'table' => 'park_report_grants', 'label' => '閲覧者の公園帳票CSV出力権限', 'event' => 'park.report_grant'],
  'facility-csv-grant' => ['domain' => 'facility', 'feature' => 'ledger', 'table' => 'facility_csv_grants',
    'label' => '施設の追加項目のCSV更新権限', 'event' => 'facility.csv_grant'],
  'facility-import-grant' => ['domain' => 'facility', 'feature' => 'ledger', 'table' => 'facility_import_grants',
    'label' => '施設のCSV新規登録権限', 'event' => 'facility.import_grant'],
  'facility-report-grant' => ['domain' => 'facility', 'feature' => 'ledger', 'table' => 'facility_report_grants',
    'label' => '閲覧者の施設帳票CSV出力権限', 'event' => 'facility.report_grant'],
  'work-confirmation-grant' => ['feature' => 'work_log', 'table' => 'work_confirmation_grants', 'label' => '日誌の原資料確認資格', 'event' => 'work_log.confirmation_grant'],
  'work-batch-grant' => ['feature' => 'work_log', 'table' => 'work_batch_grants', 'label' => '日誌の一括登録資格', 'event' => 'work_log.batch_grant'],
  'park-budget-grant' => ['feature' => 'budget', 'table' => 'budget_batch_grants',
    'label' => '公園の予算の一括登録権限', 'event' => 'budget.batch_grant'],
  'facility-budget-grant' => ['domain' => 'facility', 'feature' => 'budget', 'table' => 'budget_batch_grants',
    'label' => '施設の予算の一括登録権限', 'event' => 'budget.batch_grant'],
  'park-budget-cancel' => ['feature' => 'budget', 'table' => 'budget_cancel_grants',
    'label' => '公園の予算の取消権限', 'event' => 'budget.cancel_grant'],
  'facility-budget-cancel' => ['domain' => 'facility', 'feature' => 'budget', 'table' => 'budget_cancel_grants',
    'label' => '施設の予算の取消権限', 'event' => 'budget.cancel_grant'],
  'park-projects-grant' => ['feature' => 'projects', 'table' => 'projects_change_grants',
    'label' => '公園の工事の訂正・取消権限', 'event' => 'projects.change_grant'],
  'facility-projects-grant' => ['domain' => 'facility', 'feature' => 'projects', 'table' => 'projects_change_grants',
    'label' => '施設の工事の訂正・取消権限', 'event' => 'projects.change_grant'],
  'park-maintenance-grant' => ['feature' => 'maintenance', 'table' => 'maintenance_change_grants',
    'label' => '公園の維持管理の訂正・取消権限', 'event' => 'maintenance.change_grant'],
  'facility-maintenance-grant' => ['domain' => 'facility', 'feature' => 'maintenance', 'table' => 'maintenance_change_grants',
    'label' => '施設の維持管理の訂正・取消権限', 'event' => 'maintenance.change_grant'],
  'park-utility-grant' => ['feature' => 'utility', 'table' => 'utility_batch_grants',
    'label' => '公園の光熱費の一括新規登録権限', 'event' => 'utility.batch_grant'],
  'facility-utility-grant' => ['domain' => 'facility', 'feature' => 'utility', 'table' => 'utility_batch_grants',
    'label' => '施設の光熱費の一括新規登録権限', 'event' => 'utility.batch_grant'],
  'work-correction-grant' => ['feature' => 'work_log', 'table' => 'work_correction_grants', 'label' => '日誌の訂正・取消資格', 'event' => 'work_log.correction_grant'],
  'grant' => ['feature' => 'equipment', 'table' => 'equipment_transfer_grants', 'label' => '移設権限', 'event' => 'equipment.transfer_grant'],
  'equipment-import-grant' => ['feature' => 'equipment', 'table' => 'equipment_import_grants',
    'label' => '設備のCSV新規登録権限', 'event' => 'equipment.import_grant'],
  'confirmation-grant' => ['feature' => 'inspection', 'table' => 'inspection_confirmation_grants', 'label' => '原資料確認資格', 'event' => 'inspection.confirmation_grant'],
  'park-history-inspection' => ['domain' => 'park', 'feature' => 'inspection', 'table' => 'history_import_grants',
    'label' => '公園の点検履歴のCSV移行権限', 'event' => 'park.inspection_import_grant'],
  'park-history-work_log' => ['domain' => 'park', 'feature' => 'work_log', 'table' => 'history_import_grants',
    'label' => '公園の日誌履歴のCSV移行権限', 'event' => 'park.work_log_import_grant'],
  'park-history-repair' => ['domain' => 'park', 'feature' => 'repair', 'table' => 'history_import_grants',
    'label' => '公園の修繕履歴のCSV移行権限', 'event' => 'park.repair_import_grant'],
  'park-history-utility' => ['domain' => 'park', 'feature' => 'utility', 'table' => 'history_import_grants',
    'label' => '公園の光熱費履歴のCSV移行権限', 'event' => 'park.utility_import_grant'],
  'facility-history-repair' => ['domain' => 'facility', 'feature' => 'repair', 'table' => 'history_import_grants',
    'label' => '施設の修繕履歴のCSV移行権限', 'event' => 'facility.repair_import_grant'],
  'facility-history-utility' => ['domain' => 'facility', 'feature' => 'utility', 'table' => 'history_import_grants',
    'label' => '施設の光熱費履歴のCSV移行権限', 'event' => 'facility.utility_import_grant'],
];

function equipmentTypes(PDO $db, bool $includeInactive = false): array
{
  $filter = $includeInactive ? '' : ' AND active = 1';
  return $db->query("SELECT id, name, active, sort_order, transfer_rule, version FROM master_items
    WHERE domain = 'park' AND category = 'equipment_type' $filter ORDER BY sort_order, id")->fetchAll();
}

function requireEquipmentAdmin(PDO $db, array $user): void
{
  equipmentSettingGrants($db, $user, 'grant');
}

function grantSettingsPage(string $feature, string $action): string
{
  if ((EQUIPMENT_GRANTS[$action]['table'] ?? '') === 'history_import_grants') return 'csv-settings';
  return match ($feature) {
    'ledger' => 'csv-settings',
    'work_log' => 'work-settings',
    'utility' => 'utility-settings',
    'budget' => 'budget-settings',
    'maintenance' => 'maintenance-settings',
    'projects' => 'projects-settings',
    default => 'equipment-settings',
  };
}

function equipmentSettingGrants(PDO $db, array $user, ?string $action = null, string $page = 'equipment-settings'): array
{
  $available = [];
  if (canManageDomains($user)) {
    foreach (EQUIPMENT_GRANTS as $key => $grant) {
      if ($action === null && grantSettingsPage($grant['feature'], $key) !== $page) continue;
      if (($action === null || $action === $key) && featureEnabled($db, null, $grant['domain'] ?? 'park', $grant['feature'])) {
        $available[$key] = $grant;
      }
    }
  }
  if (!$available) {
    securityLog('equipment_settings_denied', $user['id']);
    throw new HttpError(403, 'この設定を利用できません。');
  }
  return $available;
}

function equipmentGrantTargets(PDO $db, int $actor, string $action, ?int $userId = null, ?int $departmentId = null): PDOStatement
{
  $grant = EQUIPMENT_GRANTS[$action];
  $table = $grant['table'];
  $domain = $grant['domain'] ?? 'park';
  $role = in_array($action, ['park-report-grant', 'facility-report-grant'], true) ? 'viewer' : 'staff';
  $scope = $action === 'work-correction-grant' ? ', g.facility_id, g.fiscal_year' : '';
  $sql = "SELECT u.id AS user_id, u.login, d.id AS department_id, d.name AS department,
      g.allowed, g.revision$scope
    FROM user_department_roles r
    JOIN users u ON u.id = r.user_id
    JOIN memberships m ON m.user_id = r.user_id AND m.department_id = r.department_id
    JOIN departments d ON d.id = r.department_id
    JOIN $table g ON g.user_id = r.user_id AND g.department_id = r.department_id AND g.domain = r.domain
    WHERE u.active = 1 AND u.id <> ? AND m.active = 1 AND r.domain = ? AND r.role = ?
      AND NOT EXISTS (SELECT 1 FROM feature_limits l WHERE l.domain=r.domain AND l.department_id=d.id
        AND l.feature IN ('ledger',?))
      AND (r.domain <> 'park' OR d.parks_enabled = 1) AND d.effective_from <= ? AND (d.effective_to IS NULL OR d.effective_to > ?)";
  $today = substr(nowJst(), 0, 10);
  $params = [$actor, $domain, $role, $grant['feature'], $today, $today];
  if ($table === 'history_import_grants') {
    $sql .= ' AND g.feature=?';
    $params[] = $grant['feature'];
  }
  if ($userId !== null) {
    $sql .= ' AND r.user_id = ? AND r.department_id = ?';
    $params[] = $userId;
    $params[] = $departmentId;
  } else {
    $sql .= ' ORDER BY d.id, u.login';
  }
  $query = $db->prepare($sql);
  $query->execute($params);
  return $query;
}

function equipmentUsage(PDO $db, int $userId, ?int $typeId = null): ?array
{
  // 管理資格だけでは業務件数も開示しない。閲覧できる所管がない場合は 0 件と区別する。
  $departments = array_keys(domainAccess($db, $userId, 'park', 'equipment'));
  if (!$departments) {
    return null;
  }
  $slots = implode(',', array_fill(0, count($departments), '?'));
  $filter = $typeId === null ? '' : ' AND e.type_master_id = ?';
  $query = $db->prepare("SELECT e.type_master_id, count(*) AS total,
      count(*) FILTER (WHERE e.status = 'retired') AS retired,
      count(*) FILTER (WHERE e.registration_kind = 'transfer' AND e.transferred_from_equipment_id IS NULL) AS missing
    FROM facilities f JOIN equipments e ON e.facility_id = f.id
    WHERE f.domain = 'park' AND f.department_id IN ($slots) $filter GROUP BY e.type_master_id");
  $query->execute($typeId === null ? $departments : [...$departments, $typeId]);
  return array_column($query->fetchAll(), null, 'type_master_id');
}

function equipmentSettings(PDO $db, array $user, string $page = 'equipment-settings'): array
{
  $grants = equipmentSettingGrants($db, $user, page: $page);
  $types = isset($grants['grant']) ? equipmentTypes($db, true) : [];
  $usage = isset($grants['grant']) ? equipmentUsage($db, $user['id']) : null;
  $targets = [];
  foreach ($grants as $action => $grant) {
    $targets[$action] = equipmentGrantTargets($db, $user['id'], $action)->fetchAll();
  }
  return compact('types', 'usage', 'targets');
}

function saveEquipmentSettings(PDO $db, array $input): void
{
  $error = transaction($db, function () use ($db, $input) {
    $user = currentUser($db);
    $actor = $user['id'];
    $confirmed = ($input['confirm'] ?? '') === '1';
    $action = $input['action'] ?? '';
    if ($action === 'rule') {
      requireEquipmentAdmin($db, $user);
      $id = positiveId($input['type_master_id'] ?? '');
      $query = $db->prepare("SELECT transfer_rule, version, active FROM master_items
        WHERE id = ? AND domain = 'park' AND category = 'equipment_type'");
      $query->execute([$id]);
      $type = $query->fetch();
      if (!$type) {
        throw new HttpError(404, '対象が見つかりません。');
      }
      if (!$type['active'] || ($input['expected_version'] ?? '') !== (string) $type['version']) {
        audit($db, $actor, 'equipment.transfer_rule_conflict', $id, [
          'expected_version' => (int) ($input['expected_version'] ?? 0), 'version' => $type['version'],
        ]);
        return new HttpError(409, $type['active']
          ? '設備種別の設定が変わりました。現在の設定を確認して再度選択してください。'
          : '設備種別が無効になったため、移設元の設定を保存できませんでした。', reason: 'VERSION_CONFLICT');
      }
      $rule = $input['transfer_rule'] ?? '';
      if (!isset(EQUIPMENT_RULE_LABELS[$rule]) || $rule === $type['transfer_rule']) {
        throw new HttpError(422, '変更後の移設元の記録要否を選択してください。', "rule-$id");
      }
      if (!$confirmed) {
        throw new HttpError(422, '変更の適用範囲を確認してください。', "confirm-rule-$id");
      }
      $db->prepare('UPDATE master_items SET transfer_rule = ?, version = version + 1 WHERE id = ?')->execute([$rule, $id]);
      audit($db, $actor, 'equipment.transfer_rule', $id, [
        'domain' => 'park', 'before' => $type['transfer_rule'], 'after' => $rule, 'version' => $type['version'] + 1,
      ]);
      return;
    }
    if (!isset(EQUIPMENT_GRANTS[$action]) || !in_array($input['allow'] ?? '', ['0', '1'], true)) {
      throw new HttpError(400, '設備設定の操作を確認してください。');
    }
    ['table' => $table, 'label' => $label, 'event' => $event] = equipmentSettingGrants($db, $user, $action)[$action];
    $domain = EQUIPMENT_GRANTS[$action]['domain'] ?? 'park';
    $target = positiveId($input['user_id'] ?? '');
    $department = positiveId($input['department_id'] ?? '');
    if ($actor === $target) {
      throw new HttpError(403, "自分の{$label}は変更できません。");
    }
    $row = equipmentGrantTargets($db, $actor, $action, $target, $department)->fetch();
    if (!$row) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    // 許可は未許可から、解除は許可済みからの遷移だけを受け付ける。
    $allow = $input['allow'] === '1';
    if ((bool) $row['allowed'] === $allow || $row['revision'] !== ($input['revision'] ?? '')) {
      audit($db, $actor, $event . '_conflict', $target, [
        'domain' => $domain, 'department_id' => $department, 'requested' => $allow, 'allowed' => (bool) $row['allowed'],
      ]);
      return new HttpError(409, "{$label}が変わりました。現在の権限を確認して再度指定してください。", reason: 'VERSION_CONFLICT');
    }
    $suffix = "$action-$target-$department";
    $reason = textField($input, 'reason', '職務上の理由');
    $end = textField($input, 'end_condition', '終了条件');
    if (!$confirmed) {
      throw new HttpError(422, '申請者と対象職員、操作範囲を確認してください。', "confirm-$suffix");
    }
    $scope = [];
    if ($action === 'work-correction-grant') {
      $scope = workCorrectionScope($db, $department, $input, $row, $allow);
      $db->prepare('UPDATE work_correction_grants SET allowed=?, revision=?, facility_id=?, fiscal_year=?
        WHERE user_id=? AND department_id=?')->execute([(int) $allow, newKey(), $allow ? $scope['facility_id'] : null,
          $allow ? $scope['fiscal_year'] : null, $target, $department]);
    } else {
      $params = [(int) $allow, newKey(), $target, $department, $domain];
      $filter = '';
      if ($table === 'history_import_grants') {
        $filter = ' AND feature=?';
        $params[] = EQUIPMENT_GRANTS[$action]['feature'];
      }
      $db->prepare("UPDATE $table SET allowed = ?, revision = ?
        WHERE user_id = ? AND department_id = ? AND domain = ?$filter")->execute($params);
    }
    audit($db, $actor, $event, $target, $scope + [
      'department_id' => $department, 'domain' => $domain, 'before' => !$allow, 'after' => $allow,
      'reason' => $reason, 'end_condition' => $end,
    ]);
  });
  if ($error !== null) {
    throw $error;
  }
}
