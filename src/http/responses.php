<?php
declare(strict_types=1);

function redirectTo(string $page): never
{
  header('Location: /?page=' . $page, true, 303);
  exit;
}

function sendJson(array $data): never
{
  header('Content-Type: application/json; charset=UTF-8');
  echo json_encode($data, JSON_THROW_ON_ERROR);
  exit;
}

function sendNoContent(): never
{
  http_response_code(204);
  exit;
}

function returnToDetail(string $requestPage, string $target): never
{
  if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === $requestPage) {
    header('X-FaciFolio-Detail: /?page=' . $target);
    sendNoContent();
  }
  redirectTo($target);
}

function sendSearchResult(string $screen, array $view): void
{
  if ($screen === 'ledger-search' && !isset($view['search'])) sendNoContent();
  if ($screen === 'suggest' || $screen === 'ledger-search') {
    sendJson($view['search'] ?? ['parks' => $view['parks']]);
  }
}

// 認証や入力形式の検査で失敗した場合も、要求元が扱える形式で返す。
function sendJsonError(string $requestPage, bool $post, HttpError $error, string $reason): void
{
  if (($post && $requestPage === 'color-preferences') || $requestPage === 'ledger-search'
      || (in_array($requestPage, ['parks', 'facilities'], true) && ($_GET['suggest'] ?? '') === '1')) {
    sendJson(['message' => $error->getMessage(), 'reason' => $reason]);
  }
  if ($post && in_array($requestPage, ['inspections', 'equipment-batch', 'work-log', 'repairs', 'utility',
      'utility-batch', 'budget', 'budget-config', 'maintenance', 'projects', 'attachments'], true)) {
    sendJson([
      'message' => $error->getMessage(), 'field' => $error->field, 'reason' => $reason,
      'latest' => $error->latest, 'key' => newKey(), 'request' => requestId(),
    ]);
  }
}
