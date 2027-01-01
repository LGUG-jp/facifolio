<?php
declare(strict_types=1);

function masterSettingsPage(PDO $db, bool $post, array $user, array &$view): void
{
  if (isset($_GET['migration'])) {
    ledgerMigrationPage($db, $post, $user, $view);
    return;
  }
  processMasterSettings($db, $post, $user, $view);
  if ($post && $_POST['action'] === 'apply') {
    if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === 'master-settings') sendNoContent();
    redirectTo(masterSettingsReturn($view['masterState']));
  }
}

function sharingPage(PDO $db, bool $post, array $user, array &$view): void
{
  if (!$post) {
    loadSharing($db, $user, $view);
    return;
  }
  $action = $_POST['action'] ?? '';
  $json = processSharing($db, $view, $action);
  if ($json !== null) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="facifolio-config.json"');
    echo $json;
    exit;
  }
  if ($action === 'apply') {
    if (($_SERVER['HTTP_X_FACIFOLIO_SAVE'] ?? '') === 'sharing') sendNoContent();
    redirectTo('sharing');
  }
}

function csvHeaders(string $filename): void
{
  header('Content-Type: text/csv; charset=UTF-8');
  header('Content-Disposition: attachment; filename="' . $filename . '"');
}

function ledgerMigrationPage(PDO $db, bool $post, array $actor, array &$view): void
{
  $file = processLedgerMigration($db, $post, $actor, $view);
  if (!$post) return;
  $action = $_POST['action'];
  if (is_resource($file)) {
    try {
      csvHeaders('ledger-' . $action . '.csv');
      fpassthru($file);
    } finally {
      fclose($file);
    }
    exit;
  }
  if ($action === 'apply') redirectTo('master-settings&migration=1');
}

function downloadAttachment(PDO $db, string $root, array $input): never
{
  [$stream, $type, $name, $hash] = openAttachment($db, $root, $input);
  try {
    session_write_close();
    verifyAttachmentStream($stream, $hash);
    $disposition = $name === null ? 'inline' : "attachment; filename*=UTF-8''" . rawurlencode($name);
    header('Content-Type: ' . $type);
    header('Content-Disposition: ' . $disposition);
    header('Content-Length: ' . fstat($stream)['size']);
    fpassthru($stream);
  } finally {
    fclose($stream);
  }
  exit;
}

function ledgerReportPost(PDO $db, array $input, array &$view, string $domain): string
{
  if (($input['action'] ?? '') === 'export') exportLedgerReport($db, $input, $view, $domain);
  return saveLedgerReportColumns($db, $input, $view, $domain);
}

function exportLedgerReport(PDO $db, array $input, array &$view, string $domain): never
{
  $file = fopen('php://temp', 'w+b');
  if (!$file) throw new RuntimeException('CSV 作成に失敗しました。');
  try {
    prepareLedgerReport($db, $file, $input, $view, $domain);
    csvHeaders(LEDGERS[$domain] . '.csv');
    fpassthru($file);
  } finally {
    fclose($file);
  }
  exit;
}

function sendBudgetCsv(PDO $db, string $domain, array $input): never
{
  $file = fopen('php://temp', 'w+b');
  if (!$file) throw new RuntimeException('CSV 作成に失敗しました。');
  try {
    prepareBudgetCsv($db, $file, $domain, $input);
    csvHeaders('budget-comparison-' . $domain . '-' . $input['year'] . '.csv');
    fpassthru($file);
  } finally {
    fclose($file);
  }
  exit;
}

function workSummary(PDO $db, array &$view, array $input): void
{
  loadWorkSummary($db, $view, $input);
  if ($view['error']) http_response_code($view['error']->status);
}

function workPage(PDO $db, array &$view, array $input, bool $post): void
{
  $user = currentUser($db, $post)['id'];
  if ($view['page'] === 'work-log' && $post) sendJson(workRequest($db, $input));
  loadWorkPage($db, $view, $input, $user);
  if ($view['page'] === 'work-history') {
    $report = loadWorkHistory($db, $view['park'], $view['departmentId'], $input, $view['role'], $post);
    if ($post) sendWorkCsv($report, $input['csv']);
    $view['history'] = $report;
    $view['error'] = $report['error'] ?? null;
    if ($view['error']) http_response_code($view['error']->status);
  }
}

function sendWorkCsv(array $report, string $format): never
{
  csvHeaders('work-' . $format . '.csv');
  $out = fopen('php://output', 'wb');
  try {
    writeWorkCsv($out, $report, $format);
  } finally {
    fclose($out);
  }
  exit;
}

function ledgerCsvPage(PDO $db, array $actor, bool $post, array &$view, string $domain): void
{
  processLedgerCsv($db, $actor, $post, $view, $domain);
  if ($post && $_POST['action'] === 'cancel') redirectTo($view['detail']);
}

function historyImportPage(PDO $db, array $actor, bool $post, array &$view, string $domain): void
{
  processHistoryImport($db, $actor, $post, $view, $domain);
  if ($post && $_POST['action'] === 'cancel') redirectTo($view['detail']);
}

function staffAccountPage(PDO $db, array &$view, array $input, bool $post): void
{
  $saved = processStaffAccount($db, $view, $input, $post);
  if ($saved !== null) redirectTo('staff-accounts&user_id=' . $saved . '&q=' . rawurlencode($view['staffQuery']));
}
