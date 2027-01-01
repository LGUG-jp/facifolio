<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/credential-journal.php';
require_once __DIR__ . '/staff-accounts.php';
require_once __DIR__ . '/setup.php';
require_once __DIR__ . '/domains.php';
require_once __DIR__ . '/color-preferences.php';
require_once __DIR__ . '/parks.php';
require_once __DIR__ . '/park-csv.php';
require_once __DIR__ . '/park-report.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/park-import.php';
require_once __DIR__ . '/equipment.php';
require_once __DIR__ . '/equipment-batch.php';
require_once __DIR__ . '/equipment-settings.php';
require_once __DIR__ . '/equipment-types.php';
require_once __DIR__ . '/masters.php';
require_once __DIR__ . '/master-settings.php';
require_once __DIR__ . '/utility-month.php';
require_once __DIR__ . '/utility-contracts.php';
require_once __DIR__ . '/utility-records.php';
require_once __DIR__ . '/utility-batch.php';
require_once __DIR__ . '/utility-summary.php';
require_once __DIR__ . '/budget.php';
require_once __DIR__ . '/contracts.php';
require_once __DIR__ . '/maintenance.php';
require_once __DIR__ . '/projects.php';
require_once __DIR__ . '/project-repairs.php';
require_once __DIR__ . '/budget-summary.php';
require_once __DIR__ . '/budget-csv.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/dashboard-work.php';
require_once __DIR__ . '/attachment-files.php';
require_once __DIR__ . '/attachment-settings.php';
require_once __DIR__ . '/attachment-targets.php';
require_once __DIR__ . '/attachments.php';
require_once __DIR__ . '/plan-markers.php';
require_once __DIR__ . '/fields.php';
require_once __DIR__ . '/sharing.php';
require_once __DIR__ . '/inspections.php';
require_once __DIR__ . '/work-log.php';
require_once __DIR__ . '/work-drafts.php';
require_once __DIR__ . '/work-history.php';
require_once __DIR__ . '/repairs.php';
require_once __DIR__ . '/repair-grants.php';

require_once __DIR__ . '/history-inspection.php';
require_once __DIR__ . '/history-work.php';
require_once __DIR__ . '/history-repair.php';
require_once __DIR__ . '/history-utility.php';
require_once __DIR__ . '/history-import.php';

final class HttpError extends RuntimeException
{
  public function __construct(
    public readonly int $status,
    string $message,
    public readonly string $field = '',
    public readonly ?string $reason = null,
    public readonly ?array $latest = null,
    public readonly bool $unchanged = false,
    public readonly array $fieldErrors = [],
  ) {
    parent::__construct($message);
  }
}

// 表示専用。大きな金額や使用量の小数を浮動小数点に変換しない。
function groupDigits(string|int $value): string
{
  $text = (string) $value;
  if (strlen($text) < 4) return $text;
  $parts = explode('.', $text, 2);
  $parts[0] = preg_replace('/(?<=\d)(?=(?:\d{3})+(?!\d))/', ',', $parts[0]);
  return implode('.', $parts);
}

function nowJst(): string
{
  return (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format(DATE_ATOM);
}

function newKey(): string
{
  return bin2hex(random_bytes(16));
}

function requestId(): string
{
  static $id;
  return $id ??= newKey();
}

function securityLog(string $event, ?int $userId = null): void
{
  global $config;
  $entry = json_encode([nowJst(), requestId(), $event, $userId], JSON_THROW_ON_ERROR);
  if (!isset($config['log_path']) || !@error_log($entry . PHP_EOL, 3, $config['log_path'] . '/security.log')) {
    error_log('FaciFolio: security log unavailable ' . requestId());
  }
}

function audit(PDO $db, ?int $userId, string $action, ?int $targetId, array $details): void
{
  $insert = $db->prepare('INSERT INTO audit_events(request_id, occurred_at, user_id, action, target_id, details)
    VALUES (?, ?, ?, ?, ?, ?)');
  $insert->execute([
    requestId(), nowJst(), $userId, $action, $targetId,
    json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
  ]);
  // トリガーが挿入を無視した場合も、監査対象の変更を確定しない。
  if ($insert->rowCount() !== 1) throw new RuntimeException('監査記録を保存できませんでした。');
}

function textField(array $data, string $key, string $label, int $max = 100, bool $required = true): string
{
  $value = $data[$key] ?? '';
  if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value)) {
    throw new HttpError(422, "{$label}に使えない文字が含まれています。", $key);
  }
  $value = mb_trim($value);
  if ($required && $value === '') {
    throw new HttpError(422, "{$label}を入力してください。", $key);
  }
  if (mb_strlen($value) > $max) {
    throw new HttpError(422, $label . 'は' . groupDigits($max) . '文字以内で入力してください。', $key);
  }
  return $value;
}

// 円は浮動小数点数を経由せず、画面・JSON でも桁を保つ。
function yenField(array $input, string $label, bool $required = true): ?string
{
  $value = textField($input, 'amount_yen', $label, required: $required);
  if ($value === '') return null;
  if (str_starts_with($value, '-')) {
    throw new HttpError(422, "{$label}に負の金額は指定できません。", 'amount_yen');
  }
  if (!preg_match('/\A[0-9]+\z/', $value)) {
    throw new HttpError(422, "{$label}は円単位の整数で入力してください。", 'amount_yen');
  }
  $amount = ltrim($value, '0') ?: '0';
  if ((string) (int) $amount !== $amount) {
    throw new HttpError(422, "{$label}が保存できる範囲を超えています。", 'amount_yen');
  }
  return $amount;
}

function positiveId(string $value): int
{
  $id = (int) $value;
  if ($id < 1 || (string) $id !== $value) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  return $id;
}
