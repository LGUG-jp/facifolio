<?php
declare(strict_types=1);

function handleRequestError(Throwable $failure, ?PDO $db, string $requestPage, bool $post, array &$view): string
{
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
  if ($requestPage === 'utility' && in_array($_POST['action'] ?? '', ['record', 'reading', 'create'], true)) {
    $event .= ':utility.' . $_POST['action'] . ':' . $reason;
  }
  if ($requestPage === 'utility-batch') $event .= ':utility.batch:' . $reason;
  securityLog($event, $view['user']['id'] ?? null);
  sendJsonError($requestPage, $post, $error, $reason);

  $page = $view['page'] ?? 'error';
  $canRetry = canRedisplayForm($page, $error, $view);
  // 認証・入力形式の確認前にも失敗し得る。控えは送信元を確認できる場合だけ作る。
  if (isset($_SESSION['csrf'], $_POST['csrf']) && is_string($_POST['csrf']) && hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
    if ($requestPage === 'domain-settings' && !isset($view['settings']) && in_array($error->status, [403, 409, 422, 500, 503], true)) {
      restoreDomainSettings($error, $view);
    }
    if ((!$canRetry || $error->field === 'import_type') && in_array($requestPage, ['park-csv', 'facility-csv', 'history-import'], true)) {
      restoreCsvInput($requestPage, $error, $view);
    }
    if (!$canRetry) restoreReceipt($requestPage, $error, $view);
  }
  if (!$canRetry) {
    if ($error->status !== 401 && isset($view['ledgerAccess'])) {
      $view['returnLedger'] = errorLedgerLink($db, $view);
    }
    return 'error';
  }
  if ($page === 'edit') {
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
  return $page;
}

function canRedisplayForm(string $page, HttpError $error, array $view): bool
{
  return match ($page) {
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
    'equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'budget-settings', 'maintenance-settings', 'projects-settings' => isset($view['settings']),
    'equipment-type' => isset($view['typeState']) && in_array($error->status, [409, 422, 500, 503], true),
    'standard' => isset($view['types']),
    'confirm', 'new' => isset($view['key']) && !in_array($error->status, [401, 403, 404], true),
    default => false,
  };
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
        'repairs', 'utility', 'utility-batch', 'utility-summary', 'budget', 'maintenance', 'projects', 'attachments', 'park-report', 'park-csv', 'history-import'], true)) {
    return null;
  }
  if ($post) {
    // 保存中に権限が変わった可能性がある。再照合できなければ元のエラーと入力控えだけを残す。
    try {
      $allowed = readSnapshot($db, function () use ($db, $domain, $unit) {
        $user = currentUser($db);
        return isset(domainAccess($db, $user['id'], $domain)[$unit]);
      });
      if (!$allowed) return null;
    } catch (HttpError | PDOException) {
      return null;
    }
  }
  return LEDGERS[$domain] . ledgerSuffix(['department_id' => $unit]);
}

function restoreDomainSettings(HttpError $error, array &$view): void
{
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

function restoreCsvInput(string $requestPage, HttpError $error, array &$view): void
{
  if (!is_string($_POST['csv'] ?? null) || !mb_check_encoding($_POST['csv'], 'UTF-8') || str_contains($_POST['csv'], "\0")) return;
  $view['submittedCsv'] = normalizeParkCsv($_POST['csv']);
  if ($requestPage === 'facility-csv' && strlen($view['submittedCsv']) <= 262144 && is_string($_POST['import_type'] ?? null)) {
    $view['submittedType'] = $_POST['import_type'];
    $view['submittedMapping'] = submittedFacilityMapping($_POST, $view['submittedCsv']);
  }
  if ($error->status === 503 && strlen($view['submittedCsv']) <= 262144) {
    $view['retryPage'] = $requestPage;
    if ($requestPage === 'history-import') {
      $view['retryPage'] .= ledgerSuffix(array_intersect_key($_GET, array_flip(['department_id', 'domain', 'kind'])));
    }
    $view['retry'] = array_filter($_POST, static fn($name) =>
      in_array($name, ['department_id', 'id', 'q', 'layout', 'action', 'key', 'csv', 'remember', 'revision', 'create', 'domain', 'import_type', 'mapping_type'], true)
      || preg_match('/\Acolumn_[0-9a-f]{64}\z/', (string) $name), ARRAY_FILTER_USE_KEY);
  }
}

function restoreReceipt(string $requestPage, HttpError $error, array &$view): void
{
  if (in_array($requestPage, ['attachment-settings', 'repair-grants'], true)) {
    $labels = ['photo_bytes' => '写真（バイト）', 'drawing_bytes' => '図面（バイト）', 'target' => '職員ID-部署ID-領域',
      'reason' => '変更理由', 'end_condition' => '終了条件'];
    if ($requestPage === 'repair-grants') {
      $labels = ['target' => '職員ID-部署ID-領域', 'facility_id' => '台帳ID', 'fiscal_year' => '年度',
        'operation' => '操作', 'allow' => '変更（1：付与、0：解除）', 'reason' => '変更理由', 'end_condition' => '終了条件'];
    }
    $view['input'] = array_filter(array_intersect_key($_POST, $labels), 'is_string');
    $view['submitted'] = array_intersect_key($labels, $view['input']);
  }
  // 初回の読取りもできない場合は、認可情報を補わず元の送信内容だけで再試行する。
  if (!in_array($error->status, [401, 403, 404, 503], true)) return;
  if (in_array($requestPage, ['equipment', ...GRANT_SETTINGS_PAGES, 'equipment-type', 'fields', 'master-settings'], true)) {
    restoreSettingsInput($requestPage, $error, $view);
  }
  if (in_array($requestPage, ['new', 'edit', 'facility-new', 'facility-edit'], true) && isset($_POST['name'])) {
    $view['submittedName'] = $_POST['name'];
    $view['domain'] = str_starts_with($requestPage, 'facility-') ? 'facility' : 'park';
    $extra = LEDGER_ATTRIBUTES + fieldInputLabels(['domain' => $view['domain']] + $_POST);
    $view['submitted'] = array_intersect_key($extra, $_POST);
    $view['input'] = array_intersect_key($_POST, $extra);
    foreach (['status' => LEDGER_STATUSES, 'daily' => ['対象外', '対象']] as $key => $labels) {
      if (isset($view['input'][$key])) $view['input'][$key] = $labels[$view['input'][$key]] ?? $view['input'][$key];
    }
    if ($error->status === 503 && isset($_POST['department_id'], $_POST['key'])) {
      $view['retryPage'] = $requestPage;
      $view['retry'] = array_intersect_key($_POST, $extra + array_flip(['name', 'department_id', 'key', 'expected_version', 'id', 'q', 'layout', 'back_department', 'back_id', 'fields_start', 'fields_end']));
    }
  }
  if (isset($view['retry']) && in_array($view['retryPage'], ['new', 'edit', 'facility-new', 'facility-edit', 'equipment', 'fields', 'park-csv', 'facility-csv'], true)) {
    $view['retry'] += array_intersect_key($_POST, ledgerBackFilters(LEDGER_CLASSES + ledgerFilterChoices()));
  }
}

function restoreSettingsInput(string $requestPage, HttpError $error, array &$view): void
{
  $labels = [
    'name' => '設備名', 'management_no' => '管理番号', 'note' => '備考', 'quantity' => '数量',
    'installed_on' => '当初設置日', 'transferred_on' => '移設日', 'reason' => '理由', 'end_condition' => '終了条件',
    'type_master_id' => '設備種別ID', 'destination_id' => '移設先の台帳ID', 'transfer_rule' => '移設元の記録方法',
    'record_source' => '移設元の記録', 'user_id' => '対象職員ID',
    'allow' => ($_POST['action'] ?? '') === 'confirmation-grant' ? '原資料確認資格の操作' : '移設権限の操作',
    'sort_order' => '表示順', 'active' => '利用状態',
  ];
  if ($requestPage === 'csv-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? 'CSV権限';
  if ($requestPage === 'utility-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? '光熱費の一括登録権限';
  if ($requestPage === 'budget-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? '予算の権限';
  if ($requestPage === 'maintenance-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? '維持管理の訂正・取消権限';
  if ($requestPage === 'projects-settings') $labels['allow'] = EQUIPMENT_GRANTS[$_POST['action'] ?? '']['label'] ?? '工事の訂正・取消権限';
  if ($requestPage === 'work-settings') {
    $labels['allow'] = '作業日誌の権限操作';
    $labels['facility_id'] = '公園の台帳ID';
    $labels['fiscal_year'] = '作業年度';
  }
  if ($requestPage === 'equipment-type') {
    $labels['name'] = '設備種別名';
  }
  if (in_array($requestPage, ['equipment', 'fields'], true)) {
    $labels = fieldInputLabels($_POST) + $labels;
  }
  $submitted = $_POST;
  if ($requestPage === 'equipment-type' && isset($_POST['nonce'], $_SESSION['equipment_type_preview'])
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
    $view['retryPage'] = $requestPage;
    $view['retry'] = array_intersect_key($_POST, $labels + array_flip([
      'key', 'mode', 'department_id', 'id', 'equipment_id', 'expected_version', 'type_version',
      'confirm', 'action', 'revision', 'nonce', 'q', 'layout', 'fields_start', 'fields_end', 'continue',
    ]));
  }
  if ($requestPage === 'master-settings') {
    masterSettingsRecovery($view);
  }
}

function restoreFailedPost(PDO $db, string $page, array &$view, Throwable $error): never
{
  if ((($page === 'master-settings' && isset($view['masterState'])) || ($page === 'park-report' && isset($view['report'])))
      && !($error instanceof HttpError && in_array($error->status, [401, 403, 404], true))) {
    reloadPostMenu($db, $page, $view);
    throw $error;
  }
  $status = $error instanceof HttpError ? $error->status : null;
  $accessSettings = in_array($page, ['attachment-settings', 'repair-grants', 'staff-accounts'], true);
  $reload = match (true) {
    $accessSettings => in_array($status, [409, 422, 503], true),
    $page === 'domain-settings' => in_array($status, [409, 422], true),
    in_array($page, ['equipment', 'fields', 'edit', ...GRANT_SETTINGS_PAGES], true) =>
      $status === null || in_array($status, [409, 422, 503], true),
    default => false,
  };
  if (!$reload) throw $error;

  // 保存とは別に最新の認可で入力候補を読み直す。失効・対象消失後は再表示しない。
  readSnapshot($db, function () use ($db, $page, &$view, $error, $accessSettings) {
    if ($page === 'domain-settings') {
      ledger($db, $page, false, currentUser($db), $view);
      loadPageMenu($db, $page, $view);
      $view['input'] = $_POST;
      $view['saved'] = false;
      $target = ($_POST['domain'] ?? '') . '-' . ($_POST['department_id'] ?? '') . '-' . ($_POST['user_id'] ?? '');
      if (in_array($error->field, ['reason', 'end_condition'], true)) {
        throw new HttpError(422, $error->getMessage(), $error->field . '-' . $target);
      }
      return;
    }
    $view['user'] = currentUser($db);
    loadAccountScope($db, $view);
    if ($accessSettings) {
      loadPageMenu($db, $page, $view);
      if ($page === 'staff-accounts') {
        $view['input'] = array_intersect_key($_POST, array_flip([
          'action', 'login', 'department_id', 'domain', 'role', 'old_department_id', 'reason', 'end_condition',
        ]));
        staffAccountPage($db, $view, $_POST, false);
        return;
      }
      $view['saved'] = false;
      $view['input'] = $_POST;
      if ($page === 'repair-grants') {
        $view['grants'] = repairGrantDisplay($db, $view['user']);
        return;
      }
      $view['attachmentSettings'] = attachmentSettings($db, $view['user']);
      if (in_array($error->field, ['reason', 'end_condition'], true)) {
        throw new HttpError(422, $error->getMessage(), $error->field . '-' . $_POST['target']);
      }
      return;
    }
    if ($page === 'edit') {
      $view['original'] = editLedgerContext($db, $view, $_POST);
    } elseif (in_array($page, GRANT_SETTINGS_PAGES, true)) {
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
  });
  throw $error;
}
