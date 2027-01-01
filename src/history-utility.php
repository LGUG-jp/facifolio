<?php
declare(strict_types=1);

const HISTORY_UTILITY_COLUMNS = [
  'utility_type' => '料金種別', 'contract_key' => '契約ID', 'billing_ym' => '対象月', 'reading_date' => '確認済み検針日',
  'usage_state' => '使用量状態', 'usage_amount' => '使用量', 'amount_yen' => '料金',
  'source' => '当時情報の根拠', 'confirmation_reference' => '原資料参照番号',
  'department_name_at_event' => '当時所管名', 'type_name_at_event' => '当時種別名',
];

function historyUtility(PDO $db, array $context, array $row): array
{
  ['user' => $user, 'unit' => $unit, 'domain' => $domain, 'facility' => $facility] = $context;
  [, $batch] = utilityBatchAccess($db, $user, $domain, $unit);
  $date = equipmentDate($row, 'reading_date', '確認済み検針日');
  if (!$date || substr($date, 0, 7) !== $row['billing_ym']) {
    throw new HttpError(422, '対象月内の確認済み検針日を指定してください。', 'reading_date');
  }
  if ($row['source'] === 'confirmed') {
    $row['grant_revision'] = utilityGrant($db, $facility, $date, $user);
    requireUtilityConfirmation($db, $facility, $date, $row, $user);
  }
  if ($context['repeat']) return [];

  $period = utilityPeriod($row, true);
  $contract = positiveId($row['contract_key']);
  $current = utilityBatchContracts($db, $domain, $unit, $period, [$contract])[$contract] ?? null;
  if (!$current || $current['facility_id'] !== $facility['id']) {
    throw new HttpError(422, '台帳・料金種別・対象月に対応する契約を指定してください。', 'contract_key');
  }
  if ($current['reading_date'] !== $date) {
    throw new HttpError(422, '契約期間内の確認済み検針日と一致しません。', 'reading_date');
  }
  $history = utilityBatchHistory($db, $current);
  foreach (['confirmation_reference' => true, 'department_name_at_event' => isset($history['missing']['department']),
    'type_name_at_event' => isset($history['missing']['type'])] as $field => $missing) {
    if ($row[$field] !== '' && (!$missing || $row['source'] !== 'confirmed')) {
      throw new HttpError(422, '原資料確認で補う項目以外は空欄にしてください。', $field);
    }
  }
  if ($history['missing'] && $row['source'] === '') $row['source'] = 'unknown';
  $row['facility_version'] = (string) $facility['version'];
  $row['version'] = (string) $current['version'];
  $row['estimate_revision'] = $history['revision'];
  $values = utilityBatchValues($db, $current, $row, $user);
  insertUtilityRecord($db, $current['facility'], $current, $values, $user, nowJst());

  // 監査の挿入後なので、契約と対象月で一意の有効明細を引く。
  $query = $db->prepare("SELECT id FROM utility_records WHERE contract_id=? AND billing_ym=? AND record_status='active'");
  $query->execute([$contract, $period['billing_ym']]);
  $id = (int) $query->fetchColumn();
  if (!$id) throw new RuntimeException('光熱費の登録結果を確認できませんでした。');

  $usage = UTILITY_STATES[$values['usage_state']];
  if ($values['usage_amount'] !== null) $usage .= ' ' . groupDigits($values['usage_amount']) . ($period['utility_type'] === 'water' ? ' m³' : ' kWh');
  $source = ['historical' => '当時の履歴', 'confirmed' => '原資料確認', 'estimated' => '最古の履歴から推定', 'unknown' => '不明'];
  $charge = $values['amount_yen'] === null ? '料金未入力' : groupDigits($values['amount_yen']) . ' 円';
  $summary = implode(' ／ ', [$date, UTILITY_TYPES[$period['utility_type']], "契約ID {$contract}（{$current['manager']}）", $usage,
    $values['usage_state'] === 'no_bill' ? '料金対象外' : $charge,
    $source[$values['snapshot_source']], $values['department_name_at_event'] ?? '所管不明',
    $values['type_unset_at_event'] ? '種別未設定' : ($values['type_name_at_event'] ?? '種別不明')]);
  $proof = [$batch, $row['grant_revision'] ?? null, $current, $history['revision'], $values];
  return compact('id', 'summary', 'proof');
}
