<?php
declare(strict_types=1);

// 入力を再表示するときも、所属と業務画面を同じ権限の読取時点でそろえる。
function loadAccountScope(PDO $db, array &$view): void
{
  $page = $view['page'];
  $shared = str_ends_with($page, '-settings')
    || in_array($page, ['domains', 'repair-grants', 'sharing', 'equipment-type', 'change-password', 'staff-accounts'], true);
  $view['colors'] = colorPreferences($db, $view['user']['id']);
  // 予算方式は領域を指定して開くが、台帳ではなく管理設定に属する。
  $view['colorScope'] = $shared || $page === 'budget-config' ? 'base' : $view['domain'];
  if (!in_array($page, ['parks', 'suggest', 'ledger-display', 'ledger-preference'], true)) {
    $view['display'] = ledgerDisplay($db, $view['user']['id'], $view['domain'], false);
    // 領域を選ばない共通画面では、本人がいずれかの領域で指定した軽減を優先する。
    if ($shared && !$view['display']['motion']) {
      $view['display']['motion'] = ledgerDisplay($db, $view['user']['id'], 'facility', false)['motion'];
    }
  }
  $view['accountDepartments'] = [];
  $view['domains'] = [];
  foreach (LEDGERS as $area => $route) {
    $roles = domainAccess($db, $view['user']['id'], $area);
    if ($roles) $view['domains'][$area] = $route;
    if ($area === $view['domain']) $view['ledgerAccess'] = $roles;
    $view['accountDepartments'] += array_column($roles, 'name', 'id');
  }
}

// 一覧の件数や詳細は読み込まず、台帳と同じ権限で所管全体の操作を決める。
function ledgerMenuRights(PDO $db, array $user, string $domain, array $access, ?int $department): array
{
  $view = [];
  $view['canCreate'] = ($access[$department]['role'] ?? '') === 'staff';
  $view['reportAvailable'] = $department && ledgerReportAllowed($db, $user['id'], $department, $access[$department]['role'], $domain);
  $view['historyKinds'] = $view['canCreate'] ? historyGrants($db, $user['id'], $department, $domain) : [];
  $view['csvAvailable'] = $view['canCreate'] && ledgerCsvGrant($db, $user['id'], $department, false, $domain);
  $view['importAvailable'] = $view['canCreate'] && ledgerCsvGrant($db, $user['id'], $department, true, $domain);
  if ($view['importAvailable']) $view['importLayout'] = ledgerLayout($_GET);
  $repairAccess = domainAccess($db, $user['id'], $domain, 'repair');
  $view['repairAvailable'] = (bool) $repairAccess;
  $view['utilityAvailable'] = $department && featureEnabled($db, $department, $domain, 'utility');
  $view['budgetAvailable'] = $department && featureEnabled($db, $department, $domain, 'budget');
  $view['maintenanceAvailable'] = $department && featureEnabled($db, $department, $domain, 'maintenance');
  $view['projectsAvailable'] = $department && featureEnabled($db, $department, $domain, 'projects');
  $view['utilityBatch'] = $view['canCreate'] && $view['utilityAvailable']
    && utilityBatchGrant($db, $user['id'], $domain, $department) !== null;
  $view['repairRole'] = $repairAccess[$department]['role'] ?? null;
  $view['inspectionRole'] = $domain === 'park' && $department
    ? (inspectionAccess($db, $user['id'])[$department]['role'] ?? null) : null;
  $view['workRole'] = $domain === 'park' && $department
    ? (domainAccess($db, $user['id'], 'park', 'work_log')[$department]['role'] ?? null) : null;
  return $view;
}

// 確認・修正と帳票の処理では、保存側のトランザクションが既に終了している。
function reloadPostMenu(PDO $db, string $page, array &$view): void
{
  readSnapshot($db, function () use ($db, $page, &$view) {
    $view['user'] = currentUser($db);
    loadAccountScope($db, $view);
    loadPageMenu($db, $page, $view);
  });
}

function loadPageMenu(PDO $db, string $page, array &$view): void
{
  $settings = in_array($page, ['staff-accounts', 'domain-settings', 'master-settings', 'equipment-settings', 'attachment-settings',
    'csv-settings', 'work-settings', 'repair-grants', 'utility-settings', 'budget-settings', 'maintenance-settings', 'projects-settings', 'budget-config'], true);
  if (!$settings && !in_array($page, ['parks', 'domains', 'dashboard', 'history', 'inspection-history', 'inspection-coverage',
    'work-history', 'work-summary', 'repairs', 'utility', 'utility-summary', 'budget', 'maintenance', 'projects', 'attachments', 'park-report', 'park-csv', 'history-import'], true)) return;
  $user = $view['user'];
  if (canManageDomains($user)) {
    $view['management'] = [
      'equipmentSettings' => featureEnabled($db, null, 'park', 'equipment'),
      'inspectionSettings' => featureEnabled($db, null, 'park', 'inspection'),
      'utilitySettings' => hasUtilitySettings($db),
      'budgetSettings' => featureEnabled($db, null, 'park', 'budget') || featureEnabled($db, null, 'facility', 'budget'),
      'maintenanceSettings' => featureEnabled($db, null, 'park', 'maintenance') || featureEnabled($db, null, 'facility', 'maintenance'),
      'projectsSettings' => featureEnabled($db, null, 'park', 'projects') || featureEnabled($db, null, 'facility', 'projects'),
      'workSettings' => featureEnabled($db, null, 'park', 'work_log'),
      'masterSettings' => featureEnabled($db, null, 'park', 'ledger'),
    ];
  }
  if (in_array($page, ['parks', 'domains'], true)) return;
  // 自治体全体の設定には、任意の部署や領域を割り当てない。
  $view['menu'] = ['domains' => $view['domains']];
  if ($settings) return;
  $domain = $view['domain'];
  $access = $view['ledgerAccess'];
  // 画面ごとの検索条件ではなく、認可済み画面の台帳復帰条件だけを引き継ぐ。
  $detail = match ($page) {
    'history' => LEDGERS[$domain] . ledgerSuffix($view['back'] + $view['filters']),
    'utility-summary' => $view['utilitySummary']['detail'],
    'park-report' => $view['report']['detail'],
    'attachments', 'utility', 'budget', 'maintenance', 'projects' => $view[$page]['detail'],
    default => $view['detail'],
  };
  parse_str(explode('#', $detail, 2)[0], $back);
  $department = (int) ($back['department_id'] ?? 0);
  if (!isset($access[$department])) return;
  $view['menu'] += [
    'departmentId' => $department, 'department' => $access[$department]['name'],
    'departments' => array_column($access, 'name', 'id'), 'detail' => $detail,
    'id' => $back['id'] ?? null, 'q' => $back['q'] ?? '', 'layout' => $back['layout'] ?? null,
    'backFilters' => ledgerBackFilters(ledgerFilters($back)),
  ] + ledgerMenuRights($db, $user, $domain, $access, $department);
}
