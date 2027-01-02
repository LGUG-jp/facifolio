<?php
declare(strict_types=1);

ini_set('display_errors', '0');
// 組み込みサーバーなどが存在しないファイルを index.php に転送しても画面を返さない。
if (!in_array(explode('?', $_SERVER['REQUEST_URI'], 2)[0], ['/', '/index.php'], true)) {
  http_response_code(404);
  exit;
}
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/http/responses.php';
require_once __DIR__ . '/../src/http/handlers.php';
require_once __DIR__ . '/../src/http/menu.php';
require_once __DIR__ . '/../src/http/ledger-routes.php';
require_once __DIR__ . '/../src/http/errors.php';
require_once __DIR__ . '/../src/http/routes.php';
require_once __DIR__ . '/../templates/page.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$view = ['input' => [], 'municipality' => '', 'user' => null, 'error' => null];
$requestPage = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
try {
  $config = loadConfig();
  if (!sessionTransportAllowed($config, $_SERVER['REMOTE_ADDR'] ?? '')) {
    throw new HttpError(403, 'この接続元からは利用できません。');
  }
  $view['closedHttp'] = $config['allow_closed_http'];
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
  $screen = route($db, $requestPage, $post, $view);
  sendSearchResult($screen, $view);
} catch (Throwable $failure) {
  $screen = handleRequestError($failure, $db ?? null, $requestPage, $post, $view);
}
renderPage($screen, $view);
