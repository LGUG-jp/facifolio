<?php
declare(strict_types=1);

function utilityContractKey(array $row): string
{
  if (!is_int($row['facility_id']) || $row['facility_id'] < 1
    || !in_array($row['utility_type'], ['electricity', 'water'], true)
    || !is_string($row['contract_key']) || trim($row['contract_key']) === '') {
    throw new InvalidArgumentException('施設、料金種別、契約識別子を確認してください。');
  }
  return $row['facility_id'] . ':' . $row['utility_type'] . ':' . $row['contract_key'];
}

// 呼び出し側で権限内に絞った契約と明細を渡す。検針予定は契約ごとに対象年月をキーとする。
function utilityMonth(string $month, array $contracts, array $records): array
{
  equipmentDate(['billing_ym' => $month . '-01'], 'billing_ym', '対象年月');
  $previous = sprintf('%04d', (int) substr($month, 0, 4) - 1) . substr($month, 4);
  $rows = [];
  foreach ($contracts as $contract) {
    $day = $contract['reading_dates'][$month] ?? null;
    if ($day === null) continue;
    $from = equipmentDate($contract, 'effective_from', '開始日');
    $to = equipmentDate($contract, 'effective_to', '終了日');
    if ($from === null || !is_string($day) || !str_starts_with($day, $month . '-')
      || ($to !== null && $to <= $from)) {
      throw new InvalidArgumentException('検針日と契約期間を確認してください。');
    }
    equipmentDate(['day' => $day], 'day', '検針日');
    if ($day < $from || ($to !== null && $day >= $to)) continue;
    $key = utilityContractKey($contract);
    if (isset($rows[$key])) {
      throw new InvalidArgumentException('対象月の契約が重複しています。');
    }
    $rows[$key] = [
      'facility_id' => $contract['facility_id'],
      'utility_type' => $contract['utility_type'],
      'contract_key' => $contract['contract_key'],
      'manager' => $contract['manager'],
      'billing_ym' => $month,
      'unit' => $contract['utility_type'] === 'electricity' ? 'kWh' : 'm³',
      'current' => null,
      'previous' => null,
    ];
  }

  foreach ($records as $record) {
    if ($record['record_status'] !== 'active') continue;
    $slot = match ($record['billing_ym']) {
      $month => 'current',
      $previous => 'previous',
      default => null,
    };
    if ($slot === null) continue;
    $key = utilityContractKey($record);
    if (!isset($rows[$key])) continue;
    if ($rows[$key][$slot] !== null) {
      throw new InvalidArgumentException('同じ契約・対象年月に有効な明細が複数あります。');
    }
    $state = $record['usage_state'];
    $usage = $record['usage_amount'];
    $yen = $record['amount_yen'];
    $valid = match ($state) {
      'measured' => is_string($usage) && preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $usage),
      'unknown' => $usage === null,
      'no_bill' => $usage === null && $yen === null,
      default => false,
    };
    if (!$valid || ($yen !== null && !is_int($yen))) {
      throw new InvalidArgumentException('使用量の状態、実測値、料金が一致しません。');
    }
    $rows[$key][$slot] = ['usage_state' => $state, 'usage_amount' => $usage, 'amount_yen' => $yen];
  }
  return array_values($rows);
}

function utilitySelection(array $rows, int $facility, string $type, string $month, string $contract): array
{
  foreach ($rows as $row) {
    if ($row['facility_id'] === $facility && $row['utility_type'] === $type
      && $row['billing_ym'] === $month && $row['contract_key'] === $contract) {
      return $row;
    }
  }
  throw new HttpError(422, '対象施設、料金種別、対象年月に合う契約を選んでください。', 'contract_key');
}
