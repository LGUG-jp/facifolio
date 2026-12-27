<?php
declare(strict_types=1);

ini_set('display_errors', '0');
// 存在しないパスも index.php に転送する組み込みサーバーに限り、公開経路を補う。
// IIS と Apache では既定ドキュメントと PHP ハンドラーを Web サーバー側で解決する。
if (PHP_SAPI === 'cli-server' && !in_array(explode('?', $_SERVER['REQUEST_URI'], 2)[0], ['/', '/index.php'], true)) {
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
          redirectTo('organization');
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
      $templates = parkDefaults();
      $view['types'] = defaultLabels($templates);
      if ($post) {
        if (($_POST['domain'] ?? '') !== 'park') {
          throw new HttpError(422, '公園管理を選択してください。', 'domain');
        }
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
  if (in_array($page, ['login', 'activate'], true)) {
    if ($post) {
      checkCsrf($_POST['csrf'] ?? '');
      if ($page === 'activate') {
        activate($db, $_POST['login'] ?? '', $_POST['token'] ?? '', $_POST['password'] ?? '');
        redirectTo('login');
      }
      login($db, $_POST['login'] ?? '', $_POST['password'] ?? '');
      redirectTo('parks');
    }
    return $page;
  }
  $user = currentUser($db, !$post);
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
    return ledger($db, $page, true, $user, $view);
  }
  // 利用時刻の更新後、認証・権限・一覧・詳細を同じ読取時点で判定する。
  $db->beginTransaction();
  try {
    return ledger($db, $page, false, currentUser($db), $view);
  } finally {
    $db->rollBack();
  }
}

function ledger(PDO $db, string $page, bool $post, array $user, array &$view): string
{
  $view['user'] = $user;
  if ($page === 'edit') {
    $input = $post ? $_POST : $_GET;
    $id = positiveId($input['id'] ?? '');
    $department = positiveId($input['department_id'] ?? '');
    $q = textField($input, 'q', '検索語', 100, false);
    $view['q'] = $q;
    $view['detail'] = 'parks&department_id=' . $department . '&id=' . $id . ($q === '' ? '' : '&q=' . rawurlencode($q));
    $view['layout'] = $input['layout'] ?? '';
    if (preg_match('/\A[01][01]-[0-9]{1,9}\z/', $view['layout'])) {
      $view['detail'] .= '&layout=' . $view['layout'];
    }
    if ($post) {
      currentUser($db, true);
      updatePark($db, $input);
      $_SESSION['updated'] = $id;
      if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === 'edit') {
        header('X-FaciFolio-Detail: /?page=' . $view['detail']);
        http_response_code(204);
        exit;
      }
      redirectTo($view['detail']);
    }
    $park = editablePark($db, parkAccess($db, $user['id']), $department, $id);
    $view['edit'] = [
      'name' => $park['name'], 'id' => $id, 'department_id' => $department,
      'expected_version' => $park['version'], 'key' => newKey(),
    ];
    $view['department'] = $park['department'];
    return 'edit';
  }
  $access = parkAccess($db, $user['id']);
  if ($page === 'new') {
    $view['departments'] = array_column(array_filter($access, fn($r) => $r['role'] === 'staff'), 'name', 'id');
    if (!$view['departments']) {
      throw new HttpError(403, '公園を登録する権限がありません。');
    }
    if (!$post && isset($_GET['department_id'])) {
      $view['input']['department_id'] = $_GET['department_id'];
    }
    $view['key'] = newKey();
    if ($post) {
      currentUser($db, true);
      $id = registerPark($db, $_POST);
      $_SESSION['registered'] = $id;
      redirectTo('parks&department_id=' . positiveId($_POST['department_id']) . '&id=' . $id);
    }
    return 'new';
  }
  if ($page !== 'parks' || $post) {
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
  $view['canCreate'] = ($access[$department]['role'] ?? '') === 'staff';
  $view['selected'] = null;
  if (isset($_GET['id'])) {
    if (!$department) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    $view['selected'] = findPark($db, $department, positiveId($_GET['id']));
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
    return 'parks';
  }
  $view['parks'] = $department ? listParks($db, $department, $view['q']) : [];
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
  securityLog('request.' . $error->status . ':' . basename($failure->getFile()) . ':' . $failure->getLine(), $view['user']['id'] ?? null);
  $page = $view['page'] ?? 'error';
  $canRetry = match ($page) {
    'setup', 'login', 'activate' => in_array($error->status, [401, 403, 422, 429, 503], true),
    'organization' => $error->status === 422,
    'edit' => isset($view['detail'], $view['submittedName'], $_POST['expected_version'], $_POST['key'])
      && in_array($error->status, [409, 422, 500, 503], true),
    'standard' => isset($view['types']),
    'confirm', 'new' => isset($view['key']) && !in_array($error->status, [401, 403, 404], true),
    default => false,
  };
  if (!$canRetry) {
    $page = 'error';
    // 初回の読取りもできない場合は、認可情報を補わず元の送信内容だけで再試行する。
    if (in_array($error->status, [401, 503], true) && in_array($_GET['page'] ?? '', ['new', 'edit'], true)
      && isset($_SESSION['csrf'], $_POST['csrf'], $_POST['name']) && hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
      $view['submittedName'] = $_POST['name'];
      if ($error->status === 503 && isset($_POST['department_id'], $_POST['key'])) {
        $view['retryPage'] = $_GET['page'];
        $view['retry'] = array_intersect_key($_POST, array_flip(['name', 'department_id', 'key', 'expected_version', 'id', 'q', 'layout']));
      }
    }
  } elseif ($page === 'edit') {
    $view['edit'] = array_intersect_key($_POST, array_flip(['name', 'id', 'department_id', 'expected_version', 'key']));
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
