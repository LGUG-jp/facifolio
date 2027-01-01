<?php
declare(strict_types=1);

const HISTORY_REPAIR_COLUMNS = [
  'equipment_id' => '設備ID', 'repaired_on' => '日付', 'target_name' => '対象名',
  'reason' => '理由', 'content' => '内容', 'amount_yen' => '費用', 'vendor_id' => '業者ID',
  'change_reason' => '変更理由',
];

function historyRepair(PDO $db, array $context, array $row): array
{
  $operation = match ($row['operation']) {
    '登録' => 'create', '訂正' => 'correct', '取消' => 'cancel',
    default => throw new HttpError(422, '修繕の操作を確認してください。'),
  };
  $domain = $context['domain'];
  $unit = $context['unit'];
  $user = $context['user'];
  $facility = $context['facility'];
  $id = $facility['id'];
  $previous = $context['previous'];
  $fields = array_intersect_key($row, HISTORY_REPAIR_COLUMNS);
  if ($operation === 'create' && $row['change_reason'] !== '') {
    throw new HttpError(422, '登録時の変更理由は空欄にしてください。');
  }
  if ($operation === 'cancel' && array_filter(array_diff_key($fields, ['change_reason' => true]), 'strlen')) {
    throw new HttpError(422, '取消の修繕項目は変更理由だけを入力してください。');
  }

  // 再取込でも移行当時の対象年度（訂正は変更前後）の資格を現在の所管で照合する。
  $revisions = [];
  if ($operation !== 'create') {
    $grants = repairGrants($db, $user, $unit)[$id] ?? [];
    $dates = [$previous['repair_date']];
    if ($operation === 'correct') {
      $dates[] = equipmentDate($row, 'repaired_on', '修繕日') ?? throw new HttpError(422, '修繕日を入力してください。');
    }
    foreach ($dates as $date) {
      $year = repairYear($date);
      $revisions[$year] = $grants[$year][$operation] ?? throw new HttpError(403, 'この年度の操作権限がありません。');
    }
  }
  if ($context['repeat']) {
    $equipment = featureEnabled($db, $unit, $domain, 'equipment');
    repairRecord($db, $id, $context['target_id'], $equipment);
    if ($row['equipment_id'] !== '' && !$equipment) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    return [];
  }

  $input = $fields + ['operation' => $operation, 'key' => $context['key'],
    'recent_department' => (string) $unit, 'facility_id' => (string) $id];
  if ($previous) {
    $before = repairRecord($db, $id, $previous['target_id'], featureEnabled($db, $unit, $domain, 'equipment'));
    $input['repair_id'] = (string) $previous['target_id'];
    $input['version'] = (string) $previous['version'];
  }

  // 通常画面の確認待ちを追い出さず、同じトランザクションで版照合・監査まで行う。
  $previews = $_SESSION['repair_previews'] ?? [];
  try {
    processRepair($db, $domain, $input, false);
    $record = processRepair($db, $domain, $input, true);
  } finally {
    $_SESSION['repair_previews'] = $previews;
  }
  $target = $record['id'];
  unset($record['id'], $record['can_correct'], $record['can_cancel']);
  $parts = [];
  if ($previous) {
    $parts[] = '変更前：' . historyRepairSummary($before);
    $parts[] = $operation === 'cancel' ? '取消（集計から除外）' : '訂正後：' . historyRepairSummary($record);
    $parts[] = $row['change_reason'];
  } else {
    $parts[] = historyRepairSummary($record);
  }
  return ['id' => $target, 'repair_date' => $record['repaired_on'],
    'summary' => implode(' ／ ', $parts),
    'proof' => [$facility['version'], $record, $revisions]];
}

function historyRepairSummary(array $record): string
{
  $parts = [$record['repaired_on'], $record['target_name'], $record['reason'], $record['content']];
  if ($record['equipment_id']) $parts[] = "設備ID {$record['equipment_id']}（{$record['equipment_name']}）";
  if ($record['vendor_id']) $parts[] = "業者ID {$record['vendor_id']}（{$record['vendor_name']}）";
  $parts[] = groupDigits($record['amount_yen']) . ' 円';
  return implode(' ／ ', $parts);
}
