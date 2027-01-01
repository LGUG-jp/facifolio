<?php
declare(strict_types=1);

ini_set('display_errors', '0');
// 組み込みサーバーなどが存在しないファイルを index.php に転送しても画面を返さない。
if (!in_array(explode('?', $_SERVER['REQUEST_URI'], 2)[0], ['/', '/index.php'], true)) {
  http_response_code(404);
  exit;
}
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../templates/page.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function redirectTo(string $page): never
{
  header('Location: /?page=' . $page, true, 303);
  exit;
}

function route(PDO $db, string $page, bool $post, array &$view): string
{
  $settings = $db->query('SELECT municipality_name FROM app_settings')->fetchColumn();
  // ロゴからのホーム移動はログイン済みのときだけ領域選択へ。期限切れなら通常の認証画面を出す。
  if (!$post && $page === '' && $settings !== false && isset($_SESSION['auth'])) {
    try {
      currentUser($db);
      redirectTo('domains');
    } catch (HttpError $error) {
      if ($error->status !== 401) throw $error;
    }
  }
  $page = $page ?: ($settings === false ? 'setup' : 'login');
  $view['input'] = array_intersect_key($_POST, array_flip([
    'municipality', 'department', 'admin', 'staff', 'grant', 'login', 'name', 'department_id',
  ]));
  $view['page'] = $page;
  if (in_array($page, ['setup', 'organization', 'standard', 'confirm'], true)) {
    if ($settings !== false) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    if ($post) {
      checkCsrf($_POST['csrf'] ?? '');
    }
    if ($page === 'setup') {
      if (!$post && isset($_SESSION['setup'])) {
        try {
          requireSetup($db);
          redirectTo(isset($_SESSION['wizard']['key']) ? 'confirm' : (isset($_SESSION['wizard']['input']) ? 'standard' : 'organization'));
        } catch (HttpError $error) {
          unset($_SESSION['wizard'], $_SESSION['setup']);
          throw $error;
        }
      }
      if ($post) {
        startSetup($db, $_POST['token'] ?? '');
        $_SESSION['wizard'] = [];
        redirectTo('organization');
      }
      return 'setup';
    }
    requireSetup($db);
    $wizard = $_SESSION['wizard'] ?? [];
    if ($page === 'organization') {
      if ($post) {
        $_SESSION['wizard'] = ['input' => organization($_POST)];
        redirectTo('standard');
      }
      $view['input'] = $wizard['input'] ?? [];
      return 'organization';
    }
    if (!isset($wizard['input'])) {
      redirectTo('organization');
    }
    $view['input'] = $wizard['input'];
    if ($page === 'standard') {
      $view['types'] = defaultLabels(standardTemplates('both'));
      $view['input']['domain'] = $wizard['domain'] ?? '';
      if ($post) {
        $choice = $_POST['domain'] ?? '';
        $templates = standardTemplates($choice);
        $_SESSION['wizard']['domain'] = $choice;
        $_SESSION['wizard']['templates'] = $templates;
        $_SESSION['wizard']['key'] = newKey();
        redirectTo('confirm');
      }
      return 'standard';
    }
    if (!isset($wizard['key'])) {
      redirectTo('standard');
    }
    $view['key'] = $wizard['key'];
    $view['types'] = defaultLabels($wizard['templates']);
    $view['chosen'] = implode('・', array_intersect_key(DOMAIN_NAMES, $wizard['templates']));
    if ($post) {
      $view['codes'] = completeSetup($db, $wizard, $_POST['key'] ?? '');
      unset($_SESSION['wizard'], $_SESSION['setup']);
      return 'complete';
    }
    return 'confirm';
  }
  if ($settings === false) {
    throw new HttpError(401, '初期設定が完了していません。');
  }
  if (in_array($page, ['login', 'activate', 'reset-password'], true)) {
    if ($post) {
      checkCsrf($_POST['csrf'] ?? '');
      if ($page === 'reset-password') {
        resetPassword($db, $_POST);
        redirectTo('login');
      }
      if ($page === 'activate') {
        activate($db, $_POST['login'] ?? '', $_POST['token'] ?? '', $_POST['password'] ?? '');
        redirectTo('login');
      }
      login($db, $_POST['login'] ?? '', $_POST['password'] ?? '');
      $domains = availableDomains($db, currentUser($db)['id']);
      redirectTo(count($domains) === 1 ? reset($domains) : 'domains');
    }
    return $page;
  }
  // 領域は経路で決める。フォームの値で公園の操作を施設へ振り替えない。
  $facilityPages = ['facilities' => 'parks', 'facility-new' => 'new', 'facility-edit' => 'edit',
    'facility-report' => 'park-report', 'facility-csv' => 'park-csv'];
  $view['domain'] = isset($facilityPages[$page]) ? 'facility' : 'park';
  if (in_array($page, ['dashboard', 'history-import', 'history', 'repairs', 'utility', 'utility-batch', 'utility-summary', 'budget', 'budget-config', 'attachments'], true) && ($_GET['domain'] ?? '') === 'facility') {
    $view['domain'] = 'facility';
  }
  $page = $facilityPages[$page] ?? $page;
  $view['page'] = $page;
  $user = currentUser($db, !$post, deferTouch: in_array($page, ['parks', 'ledger-search'], true));
  if ($post) {
    checkCsrf($_POST['csrf'] ?? '');
    if ($page === 'new' || $page === 'edit') {
      $view['submittedName'] = $_POST['name'] ?? '';
    }
  }
  if ($page === 'logout' && $post) {
    logout($db);
    redirectTo('login');
  }
  $view['municipality'] = $settings;
  if ($post) {
    try {
      $screen = ledger($db, $page, true, $user, $view);
      if (in_array($screen, ['master-settings', 'staff-accounts'], true)) reloadPostMenu($db, $screen, $view);
      return $screen;
    } catch (Throwable $error) {
      if ((($page === 'master-settings' && isset($view['masterState'])) || ($page === 'park-report' && isset($view['report'])))
          && !($error instanceof HttpError && in_array($error->status, [401, 403, 404], true))) {
        reloadPostMenu($db, $page, $view);
        throw $error;
      }
      if (in_array($page, ['attachment-settings', 'repair-grants', 'staff-accounts'], true) && $error instanceof HttpError && in_array($error->status, [409, 422, 503], true)) {
        $db->beginTransaction();
        try {
          $view['user'] = currentUser($db);
          loadAccountScope($db, $view);
          loadPageMenu($db, $page, $view);
          if ($page === 'staff-accounts') {
            $view['input'] = array_intersect_key($_POST, array_flip([
              'action', 'login', 'department_id', 'domain', 'role', 'old_department_id', 'reason', 'end_condition',
            ]));
            staffAccountPage($db, $view, $_POST, false);
            throw $error;
          }
          $view['saved'] = false;
          $view['input'] = $_POST;
          if ($page === 'repair-grants') {
            $view['grants'] = repairGrantDisplay($db, $view['user']);
            throw $error;
          }
          $view['attachmentSettings'] = attachmentSettings($db, $view['user']);
          if (in_array($error->field, ['reason', 'end_condition'], true)) {
            throw new HttpError(422, $error->getMessage(), $error->field . '-' . $_POST['target']);
          }
        } finally {
          $db->rollBack();
        }
        throw $error;
      }
      if ($page === 'domain-settings' && $error instanceof HttpError && in_array($error->status, [409, 422], true)) {
        $db->beginTransaction();
        try {
          ledger($db, $page, false, currentUser($db), $view);
          loadPageMenu($db, $page, $view);
          $view['input'] = $_POST;
          $view['saved'] = false;
          $target = ($_POST['domain'] ?? '') . '-' . ($_POST['department_id'] ?? '') . '-' . ($_POST['user_id'] ?? '');
          if (in_array($error->field, ['reason', 'end_condition'], true)) {
            throw new HttpError(422, $error->getMessage(), $error->field . '-' . $target);
          }
          throw $error;
        } finally {
          $db->rollBack();
        }
      }
      // 保存とは別に最新の認可で入力候補を読み直す。失効・対象消失後は再表示しない。
      if (!in_array($page, ['equipment', 'equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'budget-settings', 'fields', 'edit'], true)
          || ($error instanceof HttpError && !in_array($error->status, [409, 422, 503], true))) {
        throw $error;
      }
      $db->beginTransaction();
      try {
        $view['user'] = currentUser($db);
        loadAccountScope($db, $view);
        if ($page === 'edit') {
          $view['original'] = editLedgerContext($db, $view, $_POST);
        } elseif (in_array($page, ['equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'budget-settings'], true)) {
          $view['settings'] = equipmentSettings($db, $view['user'], $page);
          loadPageMenu($db, $page, $view);
        } else {
          if ($page === 'fields') {
            $view['fields'] = ledgerFields($db, $view['user'], $_POST);
          } else {
            $view['equipment'] = equipmentForm($db, $view['user'], $_POST, true);
          }
          // 入力を修正する場合は別の要求。結果が不明な場合とロック超過では元のキーで照合する。
          $view['key'] = $error instanceof HttpError && $error->status === 422 ? newKey() : ($_POST['key'] ?? '');
        }
      } finally {
        $db->rollBack();
      }
      throw $error;
    }
  }
  if ($page === 'attachments' && isset($_GET['file'])) {
    downloadAttachment($db, $GLOBALS['config']['storage_path'], $_GET);
  }
  // 利用時刻の更新後、認証・権限・一覧・詳細を同じ読取時点で判定する。
  $db->beginTransaction();
  try {
    $user = currentUser($db);
    $screen = ledger($db, $page, false, $user, $view);
    if ($screen !== 'suggest' && $screen !== 'ledger-search') {
      loadPageMenu($db, $screen, $view);
    }
    return $screen;
  } catch (HttpError $error) {
    // 検索条件だけが不正な場合も、認可済みの履歴・集計と同じ読取時点で表示する。
    if ($error->status === 422 && match ($page) {
      'inspection-coverage' => isset($view['groups']),
      'inspection-history' => isset($view['catalog']),
      'utility-summary' => isset($view['utilitySummary']),
      default => false,
    }) {
      loadPageMenu($db, $page, $view);
    }
    // 横断候補の再照合後、詳細の取得までに移動先が失効した場合も一覧条件を失わない。
    if ($error->status !== 404 || $page !== 'parks' || !isset($_GET['from_domain'], $_GET['id'])) throw $error;
    $from = $_GET['from_domain'];
    $unit = positiveId($_GET['from_department_id'] ?? '');
    if (!isset(LEDGERS[$from]) || !isset(domainAccess($db, $user['id'], $from)[$unit])) throw $error;
    $back = ['department_id' => $unit, 'jump_failed' => 1] + ledgerFilters($_GET, 'from_');
    if (isset($_GET['from_q'])) $back['q'] = textField($_GET, 'from_q', '検索語', 100, false);
    $layout = ledgerLayout(['layout' => $_GET['from_layout'] ?? '']);
    if ($layout !== '') $back['layout'] = $layout;
    if (isset($_GET['from_id'])) {
      $id = positiveId($_GET['from_id']);
      $visible = $db->prepare('SELECT 1 FROM facilities WHERE department_id=? AND domain=? AND id=?');
      $visible->execute([$unit, $from, $id]);
      if ($visible->fetchColumn()) $back['id'] = $id;
    }
    redirectTo(LEDGERS[$from] . ledgerSuffix($back) . '#results');
  } finally {
    $db->rollBack();
  }
}

function editLedgerContext(PDO $db, array &$view, array $input): array
{
  $domain = $view['domain'];
  $department = positiveId($input['department_id'] ?? '');
  $access = domainAccess($db, $view['user']['id'], $domain);
  $park = editablePark($db, $access, $department, positiveId($input['id'] ?? ''), $domain);
  $view['department'] = $park['department'];
  if ($domain === 'facility') {
    $view['fieldForm'] = [
      'choices' => ledgerChoices($db, $domain, $access, $department, $park), 'definitions' => [], 'park' => $park,
    ];
  }
  return $park;
}

// 入力を再表示するときも、所属と業務画面を同じ権限の読取時点でそろえる。
function loadAccountScope(PDO $db, array &$view): void
{
  $page = $view['page'];
  if (!in_array($page, ['parks', 'suggest', 'ledger-display', 'ledger-preference'], true)) {
    $view['display'] = ledgerDisplay($db, $view['user']['id'], $view['domain'], false);
    // 領域を選ばない共通画面では、本人がいずれかの領域で指定した軽減を優先する。
    if (!$view['display']['motion'] && (str_ends_with($page, '-settings')
        || in_array($page, ['domains', 'repair-grants', 'sharing', 'equipment-type', 'change-password', 'staff-accounts'], true))) {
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

// エラーの対象 ID や名称は引き継がず、閲覧できる元の所管・領域だけに戻す。
function errorLedgerLink(PDO $db, array $view): ?string
{
  $post = $_SERVER['REQUEST_METHOD'] === 'POST';
  $input = $post ? $_POST : $_GET;
  $domain = $view['domain'];
  $unit = $view['page'] === 'new' ? ($input['back_department'] ?? null) : null;
  $unit ??= $input['department_id'] ?? $view['departmentId'] ?? null;
  if (!isset($view['ledgerAccess'][$unit]) || ($_GET['domain'] ?? $domain) !== $domain
      || !in_array($view['page'], ['parks', 'new', 'edit', 'history', 'dashboard', 'equipment', 'equipment-batch',
        'fields', 'inspections', 'inspection-history', 'inspection-coverage', 'work-log', 'work-history', 'work-summary',
        'repairs', 'utility', 'utility-batch', 'utility-summary', 'budget', 'attachments', 'park-report', 'park-csv', 'history-import'], true)) {
    return null;
  }
  if ($post) {
    // 保存中に権限が変わった可能性がある。再照合できなければ元のエラーと入力控えだけを残す。
    try {
      $db->beginTransaction();
      try {
        $user = currentUser($db);
        if (!isset(domainAccess($db, $user['id'], $domain)[$unit])) return null;
      } finally {
        $db->rollBack();
      }
    } catch (HttpError | PDOException) {
      return null;
    }
  }
  return LEDGERS[$domain] . ledgerSuffix(['department_id' => $unit]);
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
  $db->beginTransaction();
  try {
    $view['user'] = currentUser($db);
    loadAccountScope($db, $view);
    loadPageMenu($db, $page, $view);
  } finally {
    $db->rollBack();
  }
}

function loadPageMenu(PDO $db, string $page, array &$view): void
{
  $settings = in_array($page, ['staff-accounts', 'domain-settings', 'master-settings', 'equipment-settings', 'attachment-settings',
    'csv-settings', 'work-settings', 'repair-grants', 'utility-settings', 'budget-settings', 'budget-config'], true);
  if (!$settings && !in_array($page, ['parks', 'domains', 'dashboard', 'history', 'inspection-history', 'inspection-coverage',
    'work-history', 'work-summary', 'repairs', 'utility', 'utility-summary', 'budget', 'attachments', 'park-report', 'park-csv', 'history-import'], true)) return;
  $user = $view['user'];
  if (canManageDomains($user)) {
    $view['management'] = [
      'equipmentSettings' => featureEnabled($db, null, 'park', 'equipment'),
      'inspectionSettings' => featureEnabled($db, null, 'park', 'inspection'),
      'utilitySettings' => hasUtilitySettings($db),
      'budgetSettings' => featureEnabled($db, null, 'park', 'budget') || featureEnabled($db, null, 'facility', 'budget'),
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
    'attachments', 'utility', 'budget' => $view[$page]['detail'],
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

function ledger(PDO $db, string $page, bool $post, array $user, array &$view): string
{
  $view['user'] = $user;
  if ($page === 'ledger-search') {
    if ($post) throw new HttpError(404, '対象が見つかりません。');
    if (isset($_GET['q'])) {
      $q = textField($_GET, 'q', '検索語', 100, false);
      $view['search'] = searchLedgers($db, $user['id'], $q);
    } else {
      $domain = $_GET['domain'] ?? '';
      $department = positiveId($_GET['department_id'] ?? '');
      if (!isset(LEDGERS[$domain]) || !isset(domainAccess($db, $user['id'], $domain)[$department])) {
        throw new HttpError(404, '対象が見つかりません。');
      }
      findPark($db, $department, positiveId($_GET['id'] ?? ''), $domain);
    }
    return $page;
  }
  loadAccountScope($db, $view);
  $domain = $view['domain'];
  if ($page === 'staff-accounts') {
    staffAccountPage($db, $view, $post ? $_POST : $_GET, $post);
    return $page;
  }
  if ($page === 'change-password') {
    if ($post) {
      changePassword($db, $_POST);
      redirectTo('login');
    }
    return $page;
  }
  if ($page === 'dashboard' && !$post) {
    dashboardPage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'inspection-coverage' && !$post) {
    inspectionCoverage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'work-summary' && !$post) {
    workSummary($db, $view, workRestoreParams($_GET, 'q'));
    return $page;
  }
  if ($page === 'attachment-settings') {
    if ($post) {
      changeAttachmentSettings($db, $_POST);
      $_SESSION['attachment_settings_saved'] = true;
      redirectTo($page);
    }
    $view['attachmentSettings'] = attachmentSettings($db, $user);
    $view['saved'] = isset($_SESSION['attachment_settings_saved']);
    unset($_SESSION['attachment_settings_saved']);
    return $page;
  }
  if ($page === 'attachments') {
    if ($post) {
      if (($_POST['domain'] ?? 'park') !== $domain) throw new HttpError(404, '対象が見つかりません。');
      [$id, $target] = saveAttachment($db, $GLOBALS['config']['storage_path'], $_POST, $_FILES['file'] ?? []);
      $_SESSION['attachment_saved'] = ['id' => $id, 'facility' => (int) $_POST['id'], 'action' => $_POST['action'],
        'type' => $_POST['target_type'] ?? 'ledger', 'target' => isset($_POST['target_id']) ? (int) $_POST['target_id'] : null];
      if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === $page) {
        header('X-FaciFolio-Detail: /?page=' . $target, true, 204);
        exit;
      }
      redirectTo($target);
    }
    attachmentPage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'budget' || $page === 'budget-config') {
    if (($_GET['domain'] ?? '') !== $domain) throw new HttpError(404, '対象が見つかりません。');
    $config = $page === 'budget-config';
    if ($post) {
      budgetRequest($db, $domain, $_POST, $config);
      header('Content-Type: application/json; charset=UTF-8');
      echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
      exit;
    }
    $departments = [];
    if ($config) {
      if (!canManageDomains($user)) throw new HttpError(403, '予算の設定権限がありません。');
      foreach ($db->query('SELECT id, name FROM departments ORDER BY id') as $row) {
        if (featureEnabled($db, $row['id'], $domain, 'budget')) $departments[$row['id']] = $row['name'];
      }
      if (!$departments) throw new HttpError(404, '簡易予算を利用できる部署がありません。');
    }
    $unit = positiveId($_GET['department_id'] ?? (string) array_key_first($departments));
    $year = $_GET['year'] ?? (string) repairYear(nowJst());
    if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') {
      throw new HttpError(422, '年度は1000から9998までの西暦4桁で指定してください。', 'year');
    }
    $state = budgetState($db, $user, $domain, $unit, (int) $year, $config);
    $return = $config ? ['back' => ['department_id' => $unit], 'detail' => 'domain-settings']
      : parkLedgerReturn($_GET, $unit, $domain);
    $view['budget'] = $state + [
      'departments' => $departments, 'base' => compact('page', 'domain') + $return['back'],
      'detail' => $return['detail'], 'key' => newKey(),
      'summary' => $config ? [] : budgetSummary($db, $user['id'], $state, isset($_GET['item'], $_GET['target'])),
    ];
    if (!$config) dashboardOrigin($view, 'budget', $_GET);
    return $page;
  }
  if ($page === 'utility-summary') {
    if ($post || !isset(DOMAIN_NAMES[$_GET['domain'] ?? ''])) throw new HttpError(404, '対象が見つかりません。');
    utilitySummary($db, $view, $_GET);
    dashboardOrigin($view, 'utilitySummary', $_GET);
    return $page;
  }
  if ($page === 'utility-batch') {
    if (!isset(DOMAIN_NAMES[$_GET['domain'] ?? ''])) throw new HttpError(404, '対象が見つかりません。');
    if ($post) {
      $result = utilityBatchRequest($db, $domain, $_POST);
      header('Content-Type: application/json; charset=UTF-8');
      echo json_encode($result + ['key' => newKey()], JSON_THROW_ON_ERROR);
      exit;
    }
    $view['batch'] = utilityBatchPage($db, $user['id'], $domain, $_GET);
    return $page;
  }
  if ($page === 'utility') {
    if (!isset(DOMAIN_NAMES[$_GET['domain'] ?? ''])) throw new HttpError(404, '対象が見つかりません。');
    if ($post) {
      [$contract, $target] = transaction($db, fn() => saveUtility($db, $domain, $_POST));
      $_SESSION['utility_saved'] = ['id' => $contract, 'month' => $_POST['billing_ym'], 'action' => $_POST['action']];
      if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === 'utility') {
        header('X-FaciFolio-Detail: /?page=' . $target, true, 204);
        exit;
      }
      redirectTo($target);
    }
    utilityPage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'repairs') {
    if (!isset(DOMAIN_NAMES[$_GET['domain'] ?? ''])) throw new HttpError(404, '対象が見つかりません。');
    if ($post) {
      currentUser($db, true);
      $result = repairRequest($db, $domain, $_POST);
      header('Content-Type: application/json; charset=UTF-8');
      echo json_encode(['record' => $result, 'key' => newKey()], JSON_THROW_ON_ERROR);
      exit;
    }
    repairPage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'park-report') {
    if (($_GET['domain'] ?? $domain) !== $domain) throw new HttpError(404, '対象が見つかりません。');
    if ($post) {
      $target = ledgerReportPost($db, $_POST, $view, $domain);
      if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === $domain . '-report') {
        header('X-FaciFolio-Detail: /?page=' . $target, true, 204);
        exit;
      }
      redirectTo($target);
    }
    ledgerReportPage($db, $user['id'], $_GET, $view, $domain);
    return $page;
  }
  if ($page === 'history-import') {
    historyImportPage($db, $user, $post, $view, $domain);
    return $page;
  }
  if ($page === 'park-csv') {
    ledgerCsvPage($db, $user, $post, $view, $domain);
    return $page;
  }
  if ($page === 'repair-grants') {
    if ($post) {
      changeRepairGrant($db, $_POST);
      $_SESSION['repair_grants_saved'] = true;
      redirectTo('repair-grants');
    }
    $view['grants'] = repairGrantDisplay($db, $user);
    $view['saved'] = isset($_SESSION['repair_grants_saved']);
    unset($_SESSION['repair_grants_saved']);
    return $page;
  }
  if ($page === 'ledger-display' && $post) {
    saveLedgerDisplay($db, $_POST);
    http_response_code(204);
    exit;
  }
  if ($page === 'ledger-preference' && $post) {
    saveLedgerPreference($db, $_POST);
    http_response_code(204);
    exit;
  }
  if ($page === 'domain-settings') {
    if ($post) {
      currentUser($db, true);
      changeSettings($db, $_POST);
      $_SESSION['domainsSaved'] = true;
      redirectTo('domain-settings');
    }
    $view['settings'] = settingsState($db, $user);
    foreach ($view['settings']['applications'] as $code => $version) {
      $view['lastDomain'][$code] = lastEnabledDomain($db, $code);
      foreach ([0 => '自治体全体'] + $view['settings']['departments'] as $unit => $unitName) {
        foreach (DOMAIN_FEATURES[$code] ?? [] as $feature => $title) {
          $view['enabled'][$code][$unit][$feature] = featureEnabled($db, $unit ?: null, $code, $feature);
        }
      }
    }
    $view['saved'] = !empty($_SESSION['domainsSaved']);
    unset($_SESSION['domainsSaved']);
    return $page;
  }
  if (!$post && $page === 'domains') {
    if (count($view['domains']) === 1) {
      redirectTo(reset($view['domains']));
    }
    return $page;
  }
  if ($page === 'master-settings' || $page === 'sharing') {
    if ($post) {
      $user = $view['user'] = currentUser($db, true);
    }
    if ($page === 'master-settings') {
      $view['equipmentSettings'] = canManageDomains($user) && featureEnabled($db, null, 'park', 'equipment');
      masterSettingsPage($db, $post, $user, $view);
    } else {
      sharingPage($db, $post, $user, $view);
    }
    return $page;
  }
  if ($page === 'equipment-type') {
    if (!$post) {
      $view['typeState'] = equipmentTypeState($db, $user, isset($_GET['type_master_id']) ? positiveId($_GET['type_master_id']) : null);
      return $page;
    }
    $view['user'] = currentUser($db, true);
    $action = $_POST['action'] ?? '';
    if ($action === 'preview') {
      $view['input'] = $_POST;
      prepareEquipmentType($db, $_POST, $view);
    } elseif ($action === 'apply' || $action === 'revise') {
      applyEquipmentType($db, $_POST, $view);
      if ($action === 'apply') {
        $_SESSION['settingsSaved'] = true;
        if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === 'equipment-type') {
          http_response_code(204);
          exit;
        }
        redirectTo('equipment-settings');
      }
    } else {
      throw new HttpError(400, '設備種別の操作を確認してください。');
    }
    return $page;
  }
  if (in_array($page, ['equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'budget-settings'], true)) {
    $view['settingsSaved'] = !empty($_SESSION['settingsSaved']);
    unset($_SESSION['settingsSaved']);
    if ($post) {
      $view['input'] = $_POST;
      currentUser($db, true);
      $feature = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['feature'] ?? '';
      if ($page !== grantSettingsPage($feature, $_POST['action'] ?? '')) {
        throw new HttpError(403, 'この画面では指定した操作はできません。');
      }
      saveEquipmentSettings($db, $_POST);
      $_SESSION['settingsSaved'] = true;
      redirectTo($page);
    }
    $view['settings'] = equipmentSettings($db, $user, $page);
    return $page;
  }
  if (in_array($page, ['edit', 'equipment', 'equipment-batch', 'fields', 'inspections', 'inspection-history', 'work-log', 'work-history'], true)) {
    $input = $post ? $_POST : $_GET;
    if (!$post && ($page === 'work-history' || $page === 'work-log')) {
      $input = workRestoreParams($input, 'q');
      if ($page === 'work-history') $input = workRestoreParams($input, 'content');
    }
    $id = $page === 'work-history' && array_key_exists('summary', $input) && ($input['id'] ?? '') === ''
      ? null : positiveId($input['id'] ?? '');
    $department = positiveId($input['department_id'] ?? '');
    $q = textField($input, 'q', '検索語', 100, false);
    $view['q'] = $q;
    $view['layout'] = ledgerLayout($input);
    if (in_array($page, ['work-history', 'inspection-history'], true)) {
      $view['canViewAttachments'] = featureEnabled($db, $department, $domain, 'attachment');
    }
    $workTab = (explode('-', $view['layout'])[3] ?? '') === 'work';
    if ($page === 'inspections') {
      $view['historyAnchor'] = $workTab ? 'inspection-entry' : 'inspection-entry-basic';
    } elseif ($workTab && in_array($page, ['inspection-history', 'work-history'], true)) {
      $view['historyAnchor'] = $page;
    }
    $filters = ledgerFilters($input, 'back_');
    $view['backFilters'] = ledgerBackFilters($filters);
    $input = array_diff_key($input, $view['backFilters']);
    $detail = static fn(int $parkId, string $layout) => LEDGERS[$domain] . '&department_id=' . $department . '&id=' . $parkId
      . ($q === '' ? '' : '&q=' . rawurlencode($q)) . ($layout === '' ? '' : '&layout=' . $layout)
      . ledgerSuffix($filters);
    $view['detail'] = $id === null
      ? LEDGERS[$domain] . '&department_id=' . $department
        . ($q === '' ? '' : '&q=' . rawurlencode($q)) . ($view['layout'] === '' ? '' : '&layout=' . $view['layout'])
        . ledgerSuffix($filters)
      : $detail($id, $view['layout']);
    if ($page === 'equipment' || $page === 'equipment-batch') {
      // 登録・移設先の確認では新しい設備を隠さない。入力を破棄した場合だけ元の条件に戻す。
      $resultLayout = preg_replace('/-equipment.*\z/', '-equipment', $view['layout']);
      $view['equipmentResult'] = $detail($id, $resultLayout);
    }
    if ($page === 'work-log' || $page === 'work-history') {
      workPage($db, $view, $input, $post);
      return $page;
    }
    if ($post && in_array($page, ['equipment-batch', 'inspections'], true)) {
      currentUser($db, true);
      $response = $page === 'inspections' ? inspectionRequest($db, $input) : equipmentBatchRequest($db, $input);
      header('Content-Type: application/json; charset=UTF-8');
      echo json_encode($response + ['key' => newKey()], JSON_THROW_ON_ERROR);
      exit;
    }
    if ($page === 'equipment-batch') {
      $view['equipment'] = equipmentForm($db, $user, ['mode' => 'new'] + $input);
      $view['key'] = newKey();
      return $page;
    }
    if ($page === 'inspections' || $page === 'inspection-history') {
      if ($post) {
        throw new HttpError(405, 'この操作には対応していません。');
      }
      $access = inspectionAccess($db, $user['id']);
      if (!isset($access[$department])) {
        throw new HttpError(404, '対象が見つかりません。');
      }
      $park = $page === 'inspections' ? editablePark($db, $access, $department, $id) : findPark($db, $department, $id);
      $view['park'] = $park;
      $view['catalog'] = inspectionCatalog($db, $park, $page === 'inspections' ? $user['id'] : null);
      if ($page === 'inspections') {
        $active = array_filter($view['catalog']['targets'], fn($target) => $target['status'] === 'active');
        $view['previous'] = previousInspections($db, $id, array_keys($active));
        $view['density'] = $view['display']['density'];
      }
      if ($page === 'inspection-history') {
        $view['input'] = $input;
        $view['records'] = inspectionHistory($db, $park, $view['catalog'], $input, $view['canViewAttachments']);
      }
      return $page;
    }
    if ($page === 'fields') {
      if (isset($input['equipment_id'])) {
        $view['detail'] .= '#equipment-' . positiveId($input['equipment_id']);
      }
      if (!$post) {
        $view['fields'] = ledgerFields($db, $user, $input);
        if ($view['fields']['park']['status'] === 'retired') {
          throw new HttpError(409, '廃止済みの公園は変更できません。', reason: 'DELETED_CONFLICT');
        }
        $view['key'] = newKey();
        return $page;
      }
      $view['input'] = $input;
    }
    if ($page === 'equipment') {
      $view['mode'] = $input['mode'] ?? '';
      if (!$post) {
        $view['equipment'] = equipmentForm($db, $user, $input);
        $view['key'] = newKey();
        $view['continued'] = $view['mode'] === 'new' && ($_SESSION['equipmentContinued'] ?? null) === $id;
        unset($_SESSION['equipmentContinued']);
        return $page;
      }
      $view['input'] = $input;
    }
    if ($post) {
      currentUser($db, true);
      $continue = $page === 'equipment' && $view['mode'] === 'new' && ($input['continue'] ?? '') === '1';
      if ($page === 'equipment') {
        // 次画面の指定は登録内容ではない。同じキーでの再送時も登録は1回だけ。
        if ($continue) unset($input['continue']);
        $id = saveEquipment($db, $input);
        $view['detail'] = $detail($id, $resultLayout);
      } elseif ($page === 'fields') {
        saveLedgerFields($db, $input);
      } else {
        updatePark($db, $input, $domain);
      }
      $next = $view['detail'];
      if ($continue) {
        $_SESSION['equipmentContinued'] = $id;
        $next = 'equipment&mode=new&' . http_build_query([
          'department_id' => $department, 'id' => $id, 'q' => $q, 'layout' => $resultLayout,
        ] + $view['backFilters'], '', '&', PHP_QUERY_RFC3986);
      } else {
        $_SESSION['updated'] = $id;
      }
      if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === $_GET['page']) {
        header('X-FaciFolio-Detail: /?page=' . $next);
        http_response_code(204);
        exit;
      }
      redirectTo($next);
    }
    $park = editLedgerContext($db, $view, $input);
    if ($park['status'] === 'retired') {
      throw new HttpError(409, '廃止済みの' . DOMAIN_NAMES[$domain] . 'は変更できません。', reason: 'DELETED_CONFLICT');
    }
    $view['edit'] = $park + ['expected_version' => $park['version'], 'key' => newKey()];
    return 'edit';
  }
  $access = $view['ledgerAccess'];
  if ($page === 'new') {
    $view['departments'] = array_column(array_filter($access, fn($r) => $r['role'] === 'staff'), 'name', 'id');
    if (!$view['departments']) {
      throw new HttpError(403, DOMAIN_NAMES[$domain] . 'を登録する権限がありません。');
    }
    if (!$post && isset($_GET['department_id'])) {
      $view['input']['department_id'] = $_GET['department_id'];
    }
    $view['input'] = $post ? $_POST : $view['input'];
    // 登録先を切り替えても戻り先は元の閲覧範囲に固定する。任意の URL は受け取らない。
    $origin = $post ? $_POST : $_GET;
    $backDepartment = $origin['back_department'] ?? $origin['department_id'] ?? '';
    $view['back'] = [];
    $filters = [];
    if (isset($access[$backDepartment])) {
      $filters = ledgerFilters($origin, 'back_');
      $view['back'] = ledgerBackFilters($filters);
      $view['back']['back_department'] = $backDepartment;
      if (!empty($origin['back_id'])) $view['back']['back_id'] = positiveId($origin['back_id']);
      $view['back']['q'] = textField($origin, 'q', '検索語', 100, false);
      if (ledgerLayout($origin) !== '') $view['back']['layout'] = $origin['layout'];
    }
    $view['cancel'] = '/?' . http_build_query([
      'page' => LEDGERS[$domain], 'department_id' => $view['back']['back_department'] ?? null,
      'id' => $view['back']['back_id'] ?? null, 'q' => ($view['back']['q'] ?? '') !== '' ? $view['back']['q'] : null,
      'layout' => $view['back']['layout'] ?? null,
    ] + $filters, '', '&', PHP_QUERY_RFC3986) . (isset($view['back']['back_id']) ? '#detail' : '#results');
    $view['fieldForm'] = parkFieldForm($db, $view['departments'], $view['input'], domain: $domain);
    $view['key'] = newKey();
    if ($post) {
      currentUser($db, true);
      $id = registerPark($db, $_POST, $domain);
      $_SESSION['registered'] = $id;
      $detail = LEDGERS[$domain] . '&department_id=' . positiveId($_POST['department_id']) . '&id=' . $id;
      if ($_POST['department_id'] === $backDepartment) {
        $detail .= ledgerSuffix(array_filter([
          'q' => $view['back']['q'] ?? '',
          // 登録後は新しい台帳の基本情報を開く。取消時と違い、元の詳細タブは引き継がない。
          'layout' => implode('-', array_slice(explode('-', $view['back']['layout'] ?? ''), 0, 3)),
        ], fn($value) => $value !== '') + $filters);
      }
      if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === $_GET['page']) {
        header('X-FaciFolio-Detail: /?page=' . $detail);
        http_response_code(204);
        exit;
      }
      redirectTo($detail);
    }
    return 'new';
  }
  if (!in_array($page, ['parks', 'history'], true) || $post) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $department = array_key_first($access);
  if (isset($_GET['department_id'])) {
    $department = positiveId($_GET['department_id']);
    if (!isset($access[$department])) {
      throw new HttpError(404, '対象が見つかりません。');
    }
  }
  $view['departments'] = array_column($access, 'name', 'id');
  $view['departmentId'] = $department;
  $view['department'] = $access[$department]['name'] ?? '';
  if ($page === 'history') {
    if (!$department || !isset($_GET['domain']) || $_GET['domain'] !== $domain) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    $view['back'] = ['department_id' => $department];
    $view['filters'] = ledgerFilters($_GET, 'back_');
    $view['backFilters'] = ledgerBackFilters($view['filters']);
    if (isset($_GET['id'])) {
      $view['back']['id'] = findPark($db, $department, positiveId($_GET['id']), $domain)['id'];
    }
    if (isset($_GET['q'])) {
      $view['back']['q'] = textField($_GET, 'q', '検索語', 100, false);
    }
    if (ledgerLayout($_GET) !== '') $view['back']['layout'] = $_GET['layout'];
    $view['history'] = registrationHistory($db, $department, $domain, $_GET['year'] ?? '');
    return $page;
  }
  if (!$department && $view['domains']) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $view['jumpFailed'] = isset($_GET['jump_failed']);
  $view['filters'] = ledgerFilters($_GET);
  $view['backFilters'] = ledgerBackFilters($view['filters']);
  $view['filterSuffix'] = ledgerSuffix($view['backFilters']);
  $view['options'] = [];
  if ($department) {
    $choices = ledgerChoices($db, $domain, $access, $department);
    foreach (LEDGER_CLASSES as $key => $column) $view['options'][$key] = $choices[$column];
  }
  if (($_GET['suggest'] ?? '') === '1') {
    if (!$department) throw new HttpError(404, '対象が見つかりません。');
    $q = textField($_GET, 'q', '検索語', 100, false);
    $view['parks'] = listParks($db, $user['id'], $domain, $department, $q, $view['filters'], $view['options']);
    return 'suggest';
  }
  $view += ledgerMenuRights($db, $user, $domain, $access, $department);
  if ($view['inspectionRole'] && featureEnabled($db, $department, 'park', 'equipment')) {
    $view['progress'] = ledgerInspectionProgress($db, $department);
    $view['recordCount'] = count($view['progress']);
  } elseif (isset($view['filters']['judgement'])) {
    throw new HttpError(403, 'この絞り込み条件は利用できません。');
  } elseif ($department) {
    $count = $db->prepare('SELECT count(*) FROM facilities WHERE domain=? AND department_id=?');
    $count->execute([$domain, $department]);
    $view['recordCount'] = $count->fetchColumn();
  } else {
    $view['recordCount'] = 0;
  }
  $view['display'] = $department
    ? ledgerDisplay($db, $user['id'], $domain, isset($view['progress'])) : LEDGER_DISPLAY_DEFAULTS;
  $view['selected'] = null;
  if (isset($_GET['id'])) {
    if (!$department) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    $view['selected'] = findPark($db, $department, positiveId($_GET['id']), $domain);
    $view['scene'] = ledgerScene($db, $domain, $view['selected']['type_master_id']);
    $view['canViewAttachments'] = featureEnabled($db, $department, $domain, 'attachment');
    if ($view['canViewAttachments']) {
      $view['attachmentRows'] = attachmentRows($db, $view['selected']['id'], false);
    }
    $view['favorite'] = ledgerFavorite($db, $user['id'], $department, $view['selected']['id']);
    if ($domain === 'park' && featureEnabled($db, $department, $domain, 'equipment')) {
      $view['equipmentRows'] = parkEquipment($db, $department, $view['selected']['id'], $view['inspectionRole'] !== null);
      $view['canMove'] = $view['canCreate'] && canTransferEquipment($db, $user['id'], $department);
    }
    $view['recentRecords'] = ledgerRecentRecords($db, $view);
    loadLedgerDetails($db, $view);
    if ($domain === 'park') {
      $view['fieldHistory'] = fieldHistory($db, $department, $view['selected']['id']);
    }
  }
  $view['saved'] = isset($_SESSION['registered']) && $_SESSION['registered'] === ($view['selected']['id'] ?? null);
  $view['updated'] = isset($_SESSION['updated']) && $_SESSION['updated'] === ($view['selected']['id'] ?? null);
  unset($_SESSION['registered'], $_SESSION['updated']);
  try {
    $view['q'] = $department ? textField($_GET, 'q', '検索語', 100, false) : '';
  } catch (HttpError $error) {
    http_response_code($error->status);
    $view['error'] = $error;
    $view['q'] = $_GET['q'];
    $view['parks'] = [];
    $view['missingFields'] = [];
    return 'parks';
  }
  $view['parks'] = $department
    ? listParks($db, $user['id'], $domain, $department, $view['q'], $view['filters'], $view['options'],
      $view['progress'] ?? null) : [];
  $view['missingFields'] = $department && $domain === 'park' ? missingLedgerFields($db, $department) : [];
  return 'parks';
}

$view = ['input' => [], 'municipality' => '', 'user' => null, 'error' => null];
try {
  $config = loadConfig();
  startSession($config);
  if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    throw new HttpError(405, 'この操作には対応していません。');
  }
  foreach ([$_GET, $_POST] as $fields) {
    foreach ($fields as $value) {
      if (!is_string($value)) {
        throw new HttpError(400, '入力形式を確認してください。');
      }
    }
  }
  $db = connectDb($config);
  $page = route($db, $_GET['page'] ?? '', $_SERVER['REQUEST_METHOD'] === 'POST', $view);
  if ($page === 'ledger-search' && !isset($view['search'])) {
    http_response_code(204);
    exit;
  }
  if ($page === 'suggest' || $page === 'ledger-search') {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($view['search'] ?? ['parks' => $view['parks']], JSON_THROW_ON_ERROR);
    exit;
  }
} catch (Throwable $failure) {
  $error = match (true) {
    $failure instanceof HttpError => $failure,
    isBusy($failure) => new HttpError(503, '他の処理が続いています。少し待ってからやり直してください。'),
    default => new HttpError(500, '処理できませんでした。管理者にお問い合わせください。'),
  };
  http_response_code($error->status);
  $reason = $error->reason ?? match ($error->status) {
    401 => 'UNAUTHENTICATED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND',
    422 => 'VALIDATION_ERROR', 503 => 'DB_BUSY_RETRYABLE', 500 => 'INTERNAL_ERROR',
    default => 'REQUEST_ERROR',
  };
  header('X-FaciFolio-Error: ' . $reason);
  $view['error'] = $error;
  $event = 'request.' . $error->status . ':' . basename($failure->getFile()) . ':' . $failure->getLine();
  if (($_GET['page'] ?? '') === 'utility' && in_array($_POST['action'] ?? '', ['record', 'reading', 'create'], true)) {
    $event .= ':utility.' . $_POST['action'] . ':' . $reason;
  }
  if (($_GET['page'] ?? '') === 'utility-batch') $event .= ':utility.batch:' . $reason;
  securityLog($event, $view['user']['id'] ?? null);
  if (($_GET['page'] ?? '') === 'ledger-search'
      || (in_array($_GET['page'] ?? '', ['parks', 'facilities'], true) && ($_GET['suggest'] ?? '') === '1')) {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['message' => $error->getMessage(), 'reason' => $reason], JSON_THROW_ON_ERROR);
    exit;
  }
  if (in_array($_GET['page'] ?? '', ['inspections', 'equipment-batch', 'work-log', 'repairs', 'utility', 'utility-batch', 'budget', 'budget-config', 'attachments'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
      'message' => $error->getMessage(), 'field' => $error->field, 'reason' => $reason,
      'latest' => $error->latest, 'key' => newKey(), 'request' => requestId(),
    ], JSON_THROW_ON_ERROR);
    exit;
  }
  $page = $view['page'] ?? 'error';
  if (($_GET['page'] ?? '') === 'domain-settings' && !isset($view['settings']) && isset($_SESSION['csrf'], $_POST['csrf'])
      && in_array($error->status, [403, 409, 422, 500, 503], true) && hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
    // 初回の読取もできない場合は、送信値だけを表示し、現在の権限・氏名を推測しない。
    $labels = [
      'action' => '変更の種類', 'domain' => '領域', 'department_id' => '部署ID（0は自治体全体）',
      'department' => '部署名', 'user_id' => '対象職員ID', 'role' => '変更後の権限', 'feature' => '対象機能',
      'enabled' => '変更後の利用状態', 'reason' => '変更理由', 'end_condition' => '終了条件',
    ];
    foreach (standardTemplates('both') as $code => $template) {
      foreach (standardGroups($code, $template) as $items) {
        foreach ($items as $item => $name) $labels['add_' . bin2hex($item)] = '追加：' . $name;
      }
    }
    $view['submitted'] = array_intersect_key($labels, $_POST);
    $view['input'] = array_intersect_key($_POST, $view['submitted']);
    $view['returnSettings'] = $error->status !== 403;
    if ($error->status === 503 && isset($_POST['revision'])) {
      $view['retryPage'] = 'domain-settings';
      $view['retry'] = array_intersect_key($_POST, $labels + ['revision' => true, 'confirm' => true]);
    }
    foreach ([
      'action' => ['feature' => '機能', 'role' => '権限', 'department' => '部署追加', 'template' => '標準設定'],
      'domain' => DOMAIN_NAMES, 'role' => ['none' => '解除', 'viewer' => '閲覧', 'staff' => '閲覧・登録・編集'],
      'feature' => DOMAIN_FEATURES[$_POST['domain'] ?? ''] ?? [], 'enabled' => ['0' => '停止', '1' => '制限を解除'],
    ] as $key => $names) {
      if (isset($view['input'][$key])) $view['input'][$key] = $names[$view['input'][$key]] ?? '指定なし';
    }
  }
  $canRetry = match ($page) {
    'staff-accounts' => isset($view['staffUnits']) && in_array($error->status, [409, 422, 503], true),
    'change-password' => isset($view['accountDepartments']) && ($error->field === 'current_password'
      || in_array($error->status, [422, 429, 503], true)),
    'setup', 'login', 'activate', 'reset-password' => in_array($error->status, [401, 403, 422, 429, 503], true),
    'organization' => $error->status === 422,
    'inspection-coverage' => isset($view['groups']) && $error->status === 422 && in_array($error->field, ['from', 'to'], true),
    'utility-summary' => isset($view['utilitySummary']) && $error->status === 422,
    'inspection-history' => isset($view['catalog']) && $error->status === 422 && in_array($error->field, ['from', 'to'], true),
    'edit' => isset($view['detail'], $view['submittedName'], $_POST['expected_version'], $_POST['key'])
      && in_array($error->status, [409, 422, 500, 503], true),
    'fields' => isset($view['fields'], $view['key'], $view['detail']),
    'master-settings' => isset($view['masterState']) && !(isset($_GET['migration']) && $error->status === 503)
      && in_array($error->status, [409, 422, 500, 503], true),
    'park-report' => isset($view['report']) && (in_array($error->status, [409, 422, 500, 503], true)
      || ($error->status === 403 && $error->field === 'report-scope')),
    'history-import' => isset($view['historyKind']) && in_array($error->status, [409, 422], true),
    'park-csv' => isset($view['csvUnit']) && ($error->field === 'csv' || in_array($error->status, [409, 422], true)),
    'sharing' => isset($view['shareItems']) && in_array($error->status, [409, 422, 500, 503], true),
    'equipment' => isset($view['equipment'], $view['key'], $view['mode'], $view['detail']),
    'domain-settings' => isset($view['settings'], $view['enabled']) && in_array($error->status, [409, 422], true),
    'attachment-settings' => isset($view['attachmentSettings']),
    'repair-grants' => isset($view['grants']),
    'equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'budget-settings' => isset($view['settings']),
    'equipment-type' => isset($view['typeState']) && in_array($error->status, [409, 422, 500, 503], true),
    'standard' => isset($view['types']),
    'confirm', 'new' => isset($view['key']) && !in_array($error->status, [401, 403, 404], true),
    default => false,
  };
  if ((!$canRetry || $error->field === 'import_type') && in_array($_GET['page'] ?? '', ['park-csv', 'facility-csv', 'history-import'], true)
      && isset($_POST['csv'], $_POST['csrf'], $_SESSION['csrf'])
      && is_string($_POST['csv']) && is_string($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf'])
      && mb_check_encoding($_POST['csv'], 'UTF-8') && !str_contains($_POST['csv'], "\0")) {
    $view['submittedCsv'] = normalizeParkCsv($_POST['csv']);
    if ($_GET['page'] === 'facility-csv' && strlen($view['submittedCsv']) <= 262144 && is_string($_POST['import_type'] ?? null)) {
      $view['submittedType'] = $_POST['import_type'];
      $view['submittedMapping'] = submittedFacilityMapping($_POST, $view['submittedCsv']);
    }
    if ($error->status === 503 && strlen($view['submittedCsv']) <= 262144) {
      $view['retryPage'] = $_GET['page'];
      if ($_GET['page'] === 'history-import') {
        $view['retryPage'] .= ledgerSuffix(array_intersect_key($_GET, array_flip(['department_id', 'domain', 'kind'])));
      }
      $view['retry'] = array_filter($_POST, static fn($name) =>
        in_array($name, ['department_id', 'id', 'q', 'layout', 'action', 'key', 'csv', 'remember', 'revision', 'create', 'domain', 'import_type', 'mapping_type'], true)
        || preg_match('/\Acolumn_[0-9a-f]{64}\z/', (string) $name), ARRAY_FILTER_USE_KEY);
    }
  }
  if (!$canRetry) {
    $page = 'error';
    if ($error->status !== 401 && isset($view['ledgerAccess'])) {
      $view['returnLedger'] = errorLedgerLink($db, $view);
    }
    if (in_array($_GET['page'] ?? '', ['attachment-settings', 'repair-grants'], true) && isset($_SESSION['csrf'], $_POST['csrf'])
        && is_string($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
      $labels = ['photo_bytes' => '写真（バイト）', 'drawing_bytes' => '図面（バイト）', 'target' => '職員ID-部署ID-領域',
        'reason' => '変更理由', 'end_condition' => '終了条件'];
      if ($_GET['page'] === 'repair-grants') {
        $labels = ['target' => '職員ID-部署ID-領域', 'facility_id' => '台帳ID', 'fiscal_year' => '年度',
          'operation' => '操作', 'allow' => '変更（1：付与、0：解除）', 'reason' => '変更理由', 'end_condition' => '終了条件'];
      }
      $view['input'] = array_filter(array_intersect_key($_POST, $labels), 'is_string');
      $view['submitted'] = array_intersect_key($labels, $view['input']);
    }
    // 初回の読取りもできない場合は、認可情報を補わず元の送信内容だけで再試行する。
    if (in_array($_GET['page'] ?? '', ['equipment', 'equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'budget-settings', 'equipment-type', 'fields', 'master-settings'], true)
        && isset($_SESSION['csrf'], $_POST['csrf']) && is_string($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf'])
        && in_array($error->status, [401, 403, 404, 503], true)) {
      $labels = [
        'name' => '設備名', 'management_no' => '管理番号', 'note' => '備考', 'quantity' => '数量',
        'installed_on' => '当初設置日', 'transferred_on' => '移設日', 'reason' => '理由', 'end_condition' => '終了条件',
        'type_master_id' => '設備種別ID', 'destination_id' => '移設先の台帳ID', 'transfer_rule' => '移設元の記録方法',
        'record_source' => '移設元の記録', 'user_id' => '対象職員ID',
        'allow' => ($_POST['action'] ?? '') === 'confirmation-grant' ? '原資料確認資格の操作' : '移設権限の操作',
        'sort_order' => '表示順', 'active' => '利用状態',
      ];
      if ($_GET['page'] === 'csv-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? 'CSV権限';
      if ($_GET['page'] === 'utility-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? '光熱費の一括登録権限';
      if ($_GET['page'] === 'budget-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? '予算の権限';
      if ($_GET['page'] === 'work-settings') {
        $labels['allow'] = '作業日誌の権限操作';
        $labels['facility_id'] = '公園の台帳ID';
        $labels['fiscal_year'] = '作業年度';
      }
      if ($_GET['page'] === 'equipment-type') {
        $labels['name'] = '設備種別名';
      }
      if (in_array($_GET['page'], ['equipment', 'fields'], true)) {
        $labels = fieldInputLabels($_POST) + $labels;
      }
      $submitted = $_POST;
      if ($_GET['page'] === 'equipment-type' && isset($_POST['nonce'], $_SESSION['equipment_type_preview'])
          && hash_equals($_SESSION['equipment_type_preview']['nonce'], $_POST['nonce'])) {
        $submitted = array_map('strval', $_SESSION['equipment_type_preview']['values']);
        if ($error->status !== 503) {
          unset($_SESSION['equipment_type_preview']);
        }
      }
      $view['submitted'] = array_intersect_key($labels, $submitted);
      $view['input'] = array_intersect_key($submitted, $labels);
      foreach ([
        'record_source' => ['0' => '記録しない', '1' => '記録する'],
        'allow' => ['0' => '解除', '1' => '許可'],
        'transfer_rule' => EQUIPMENT_RULE_LABELS,
        'active' => ['0' => '無効', '1' => '有効'],
      ] as $field => $options) {
        if (isset($view['input'][$field])) {
          $view['input'][$field] = $options[$view['input'][$field]] ?? '指定なし';
        }
      }
      if ($error->status === 503) {
        $view['retryPage'] = $_GET['page'];
        $view['retry'] = array_intersect_key($_POST, $labels + array_flip([
          'key', 'mode', 'department_id', 'id', 'equipment_id', 'expected_version', 'type_version',
          'confirm', 'action', 'revision', 'nonce', 'q', 'layout', 'fields_start', 'fields_end', 'continue',
        ]));
      }
      if ($_GET['page'] === 'master-settings') {
        masterSettingsRecovery($view);
      }
    }
    if (in_array($error->status, [401, 403, 404, 503], true) && in_array($_GET['page'] ?? '', ['new', 'edit', 'facility-new', 'facility-edit'], true)
      && isset($_SESSION['csrf'], $_POST['csrf'], $_POST['name']) && hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
      $view['submittedName'] = $_POST['name'];
      $view['domain'] = str_starts_with($_GET['page'], 'facility-') ? 'facility' : 'park';
      $extra = LEDGER_ATTRIBUTES + fieldInputLabels(['domain' => $view['domain']] + $_POST);
      $view['submitted'] = array_intersect_key($extra, $_POST);
      $view['input'] = array_intersect_key($_POST, $extra);
      foreach (['status' => LEDGER_STATUSES, 'daily' => ['対象外', '対象']] as $key => $labels) {
        if (isset($view['input'][$key])) $view['input'][$key] = $labels[$view['input'][$key]] ?? $view['input'][$key];
      }
      if ($error->status === 503 && isset($_POST['department_id'], $_POST['key'])) {
        $view['retryPage'] = $_GET['page'];
        $view['retry'] = array_intersect_key($_POST, $extra + array_flip(['name', 'department_id', 'key', 'expected_version', 'id', 'q', 'layout', 'back_department', 'back_id', 'fields_start', 'fields_end']));
      }
    }
    if (isset($view['retry']) && in_array($view['retryPage'], ['new', 'edit', 'facility-new', 'facility-edit', 'equipment', 'fields', 'park-csv', 'facility-csv'], true)) {
      $view['retry'] += array_intersect_key($_POST, ledgerBackFilters(LEDGER_CLASSES + ledgerFilterChoices()));
    }
  } elseif ($page === 'edit') {
    $view['edit'] = array_intersect_key($_POST, LEDGER_ATTRIBUTES + PARK_CLASSIFICATIONS
      + array_flip(['name', 'id', 'department_id', 'expected_version', 'key'])) + ($view['original'] ?? []);
    $view['edit']['name'] ??= '';
    if ($error->latest !== null) {
      $view['edit']['expected_version'] = $error->latest['version'];
      $view['department'] = $error->latest['department'];
    }
    if ($error->status === 409 || $error->status === 422) {
      $view['edit']['key'] = newKey();
    }
  } elseif ($page === 'new' && in_array($error->status, [500, 503], true)) {
    $view['key'] = $_POST['key'] ?? $view['key'];
  }
}
renderPage($page, $view);
