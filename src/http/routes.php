<?php
declare(strict_types=1);

const GRANT_SETTINGS_PAGES = ['equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'budget-settings', 'maintenance-settings', 'projects-settings'];

function route(PDO $db, string $requestPage, bool $post, array &$view): string
{
  $settings = $db->query('SELECT municipality_name FROM app_settings')->fetchColumn();
  // ロゴからのホーム移動はログイン済みのときだけ領域選択へ。期限切れなら通常の認証画面を出す。
  if (!$post && $requestPage === '' && $settings !== false && isset($_SESSION['auth'])) {
    try {
      currentUser($db);
      redirectTo('domains');
    } catch (HttpError $error) {
      if ($error->status !== 401) throw $error;
    }
  }
  $page = $requestPage ?: ($settings === false ? 'setup' : 'login');
  $view['input'] = array_intersect_key($_POST, array_flip([
    'municipality', 'department', 'admin', 'staff', 'grant', 'login', 'name', 'department_id',
  ]));
  $view['page'] = $page;
  if (in_array($page, ['setup', 'organization', 'standard', 'confirm'], true)) {
    if ($settings !== false) throw new HttpError(404, '対象が見つかりません。');
    return setupRoute($page, $db, $post, $view);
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
  // 要求名は再送と非同期保存の照合に、画面名は業務処理と再表示に使う。
  $view['requestPage'] = $requestPage;
  // 領域は経路で決める。フォームの値で公園の操作を施設へ振り替えない。
  $facilityPages = ['facilities' => 'parks', 'facility-new' => 'new', 'facility-edit' => 'edit',
    'facility-report' => 'park-report', 'facility-csv' => 'park-csv'];
  $view['domain'] = isset($facilityPages[$page]) ? 'facility' : 'park';
  if (in_array($page, ['dashboard', 'history-import', 'history', 'repairs', 'utility', 'utility-batch', 'utility-summary', 'budget', 'budget-config', 'budget-csv', 'maintenance', 'projects', 'attachments'], true) && ($_GET['domain'] ?? '') === 'facility') {
    $view['domain'] = 'facility';
  }
  $page = $facilityPages[$page] ?? $page;
  $view['page'] = $page;
  $thumbnail = $page === 'attachments' && ($_GET['file'] ?? '') === 'thumbnail';
  $user = currentUser($db, !$post, deferTouch: $thumbnail || in_array($page, ['parks', 'ledger-search'], true));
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
      if ($page === 'color-preferences') {
        $saved = saveColorPreferences($db, $_POST);
        sendJson(['version' => $saved['version']]);
      }
      $screen = ledger($db, $page, true, $user, $view);
      if (in_array($screen, ['master-settings', 'staff-accounts'], true)) reloadPostMenu($db, $screen, $view);
      return $screen;
    } catch (Throwable $error) {
      // 独自の拒否監査を持たない更新では、業務のロールバック後に競合だけを記録する。
      if ($error instanceof HttpError && in_array($error->reason, ['VERSION_CONFLICT', 'DELETED_CONFLICT'], true)
          && in_array($page, ['attachments', 'attachment-settings', 'repair-grants', 'utility', 'park-report',
            'color-preferences', 'ledger-display'], true)) {
        try {
          $details = ['page' => $page, 'reason' => $error->reason];
          if (in_array($page, ['attachments', 'utility', 'park-report'], true)) $details['domain'] = $view['domain'];
          if ($page === 'ledger-display') $details['domain'] = $_POST['domain'];
          transaction($db, fn() => audit($db, $user['id'], 'request.conflict', null, $details));
        } catch (RuntimeException) {
          securityLog('audit_failed:' . $page . ':' . $error->reason, $user['id']);
        }
      }
      restoreFailedPost($db, $page, $view, $error);
    }
  }
  if ($page === 'attachments' && isset($_GET['file'])) {
    downloadAttachment($db, $GLOBALS['config']['storage_path'], $_GET);
  }
  // 利用時刻の更新後、認証・権限・一覧・詳細を同じ読取時点で判定する。
  return readSnapshot($db, function () use ($db, $page, &$view) {
    $user = currentUser($db);
    try {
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
    }
  });
}

function setupRoute(string $page, PDO $db, bool $post, array &$view): string
{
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
      if (isset($_POST['plan'])) {
        $target = savePlanMarker($db, $_POST);
        $_SESSION['plan_saved'] = [$target, $_POST['action']];
        returnToDetail($page, $target);
      }
      [$id, $target] = saveAttachment($db, $GLOBALS['config']['storage_path'], $_POST, $_FILES['file'] ?? []);
      $_SESSION['attachment_saved'] = ['id' => $id, 'facility' => (int) $_POST['id'], 'action' => $_POST['action'],
        'type' => $_POST['target_type'] ?? 'ledger', 'target' => isset($_POST['target_id']) ? (int) $_POST['target_id'] : null];
      returnToDetail($page, $target);
    }
    attachmentPage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'maintenance' || $page === 'projects') {
    $domain = $view['domain'];
    if (($_GET['domain'] ?? '') !== $domain) throw new HttpError(404, '対象が見つかりません。');
    if ($post) sendJson(['ok' => true, 'id' => contractRequest($db, $page, $domain, $_POST)]);
    $view[$page] = contractPage($db, $page, $user, $domain, $_GET);
    return $page;
  }
  if ($page === 'budget-csv') {
    if (!$post || ($_GET['domain'] ?? '') !== $domain) throw new HttpError(404, '対象が見つかりません。');
    sendBudgetCsv($db, $domain, $_POST);
  }
  if ($page === 'budget' || $page === 'budget-config') {
    return budgetRoute($db, $page, $post, $user, $view);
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
      sendJson($result + ['key' => newKey()]);
    }
    $view['batch'] = utilityBatchPage($db, $user['id'], $domain, $_GET);
    return $page;
  }
  if ($page === 'utility') {
    if (!isset(DOMAIN_NAMES[$_GET['domain'] ?? ''])) throw new HttpError(404, '対象が見つかりません。');
    if ($post) {
      [$contract, $target] = transaction($db, fn() => saveUtility($db, $domain, $_POST));
      $_SESSION['utility_saved'] = ['id' => $contract, 'month' => $_POST['billing_ym'], 'action' => $_POST['action']];
      returnToDetail($page, $target);
    }
    utilityPage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'repairs') {
    if (!isset(DOMAIN_NAMES[$_GET['domain'] ?? ''])) throw new HttpError(404, '対象が見つかりません。');
    if ($post) {
      currentUser($db, true);
      $result = repairRequest($db, $domain, $_POST);
      sendJson(['record' => $result, 'key' => newKey()]);
    }
    repairPage($db, $view, $_GET);
    return $page;
  }
  if ($page === 'park-report') {
    if (($_GET['domain'] ?? $domain) !== $domain) throw new HttpError(404, '対象が見つかりません。');
    if ($post) {
      $target = ledgerReportPost($db, $_POST, $view, $domain);
      returnToDetail($view['requestPage'], $target);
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
    sendNoContent();
  }
  if ($page === 'ledger-preference' && $post) {
    saveLedgerPreference($db, $_POST);
    sendNoContent();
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
  if (in_array($page, ['master-settings', 'sharing', 'equipment-type', ...GRANT_SETTINGS_PAGES], true)) {
    return settingsRoute($db, $page, $post, $user, $view);
  }
  if (in_array($page, ['edit', 'equipment', 'equipment-batch', 'fields', 'inspections', 'inspection-history', 'work-log', 'work-history'], true)) {
    return ledgerEntryRoute($db, $page, $post, $user, $view);
  }
  if ($page === 'new') return newLedgerRoute($db, $post, $view);
  if (!in_array($page, ['parks', 'history'], true) || $post) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  return ledgerListRoute($db, $page, $user, $view);
}

function budgetRoute(PDO $db, string $page, bool $post, array $user, array &$view): string
{
  $domain = $view['domain'];
  if (($_GET['domain'] ?? '') !== $domain) throw new HttpError(404, '対象が見つかりません。');
  $config = $page === 'budget-config';
  if ($post) {
    budgetRequest($db, $domain, $_POST, $config);
    sendJson(['ok' => true]);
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
  if (!$config) {
    $details = isset($_GET['item'], $_GET['target']);
    $compare = $year !== '1000' && ($_GET['compare'] ?? '') === '1';
    $alert = $_GET['alert'] ?? '';
    $state = budgetOverview($db, $user, $state, $compare, isset(BUDGET_ALERTS[$alert]) ? $alert : '',
      $compare ? ($_GET['kind'] ?? '') : '', $details, $compare && $details && ($_GET['prior'] ?? '') === '1');
  }
  $return = $config ? ['back' => ['department_id' => $unit], 'detail' => 'domain-settings']
    : parkLedgerReturn($_GET, $unit, $domain);
  $view['budget'] = $state + [
    'departments' => $departments, 'base' => compact('page', 'domain') + $return['back'],
    'detail' => $return['detail'], 'key' => newKey(),
  ];
  if (!$config) dashboardOrigin($view, 'budget', $_GET);
  return $page;
}

function settingsRoute(PDO $db, string $page, bool $post, array $user, array &$view): string
{
  if ($page === 'master-settings' || $page === 'sharing') {
    if ($post) {
      $user = $view['user'] = currentUser($db, true,
        deferTouch: $page === 'master-settings' && ($_POST['action'] ?? '') === 'preview');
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
    $action = $_POST['action'] ?? '';
    $view['user'] = currentUser($db, true, deferTouch: $action === 'preview');
    if ($action === 'preview') {
      $view['input'] = $_POST;
      prepareEquipmentType($db, $_POST, $view);
    } elseif ($action === 'apply' || $action === 'revise') {
      applyEquipmentType($db, $_POST, $view);
      if ($action === 'apply') {
        $_SESSION['settingsSaved'] = true;
        if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === 'equipment-type') {
          sendNoContent();
        }
        redirectTo('equipment-settings');
      }
    } else {
      throw new HttpError(400, '設備種別の操作を確認してください。');
    }
    return $page;
  }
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
