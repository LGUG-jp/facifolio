<?php
declare(strict_types=1);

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

function ledgerEntryRoute(PDO $db, string $page, bool $post, array $user, array &$view): string
{
  $domain = $view['domain'];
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
    sendJson($response + ['key' => newKey()]);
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
    if ($page === 'inspections' && $park['status'] === 'retired') {
      throw new HttpError(409, '廃止済みの公園には点検を登録できません。', reason: 'DELETED_CONFLICT');
    }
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
    returnToDetail($view['requestPage'], $next);
  }
  $park = editLedgerContext($db, $view, $input);
  if ($park['status'] === 'retired') {
    throw new HttpError(409, '廃止済みの' . DOMAIN_NAMES[$domain] . 'は変更できません。', reason: 'DELETED_CONFLICT');
  }
  $view['edit'] = $park + ['expected_version' => $park['version'], 'key' => newKey()];
  return 'edit';
}

function newLedgerRoute(PDO $db, bool $post, array &$view): string
{
  $domain = $view['domain'];
  $access = $view['ledgerAccess'];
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
    returnToDetail($view['requestPage'], $detail);
  }
  return 'new';
}

function ledgerListRoute(PDO $db, string $page, array $user, array &$view): string
{
  $domain = $view['domain'];
  $access = $view['ledgerAccess'];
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
      if (isset($_GET['plan'], $_GET['selected']) && $view['canViewAttachments']) {
        $context = attachmentContext($db, $user['id'], $_GET);
        if (!planAccess($db, $user['id'], $context)) throw new HttpError(404, '図面が見つかりません。');
        $drawing = planDrawing($db, $context, $_GET);
        $selected = positiveId($_GET['selected']);
        $marker = planEquipment($db, $context['facility'], $drawing, $selected)[0] ?? null;
        if (!$marker || $marker['x'] === null) throw new HttpError(404, 'この設備の配置が見つかりません。');
        $view['planReturn'][$selected] = '/?page=attachments' . ledgerSuffix(
          parkLedgerReturn($_GET, $department)['back'] + ['plan' => $drawing['id'],
            'revision' => $drawing['current_revision'], 'selected' => $selected]);
      }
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
  $view['missingFields'] = $department ? missingLedgerFields($db, $department, $domain) : [];
  return 'parks';
}
