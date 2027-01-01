<?php
declare(strict_types=1);

const UTILITY_STATES = ['measured' => '実測', 'unknown' => '使用量不明', 'no_bill' => '請求なし'];

function utilityRecordInput(array $input): array
{
  $state = $input['usage_state'] ?? '';
  if (!isset(UTILITY_STATES[$state])) throw new HttpError(422, '使用量の状態を選んでください。', 'usage_state');
  $usage = textField($input, 'usage_amount', '使用量', required: $state === 'measured');
  if ($state === 'measured') {
    if (!preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $usage)) {
      throw new HttpError(422, '使用量は 0 以上の整数または小数で入力してください。', 'usage_amount');
    }
  } elseif ($usage !== '') {
    throw new HttpError(422, '使用量不明または請求なしの場合、使用量は空欄にしてください。', 'usage_amount');
  }
  $yen = yenField($input, '料金', false);
  if ($state === 'no_bill' && $yen !== null) {
    throw new HttpError(422, '請求なしの場合、料金は空欄にしてください。', 'amount_yen');
  }
  return ['usage_state' => $state, 'usage_amount' => $usage === '' ? null : $usage, 'amount_yen' => $yen];
}

function utilityGrant(PDO $db, array $facility, string $date, int $user): ?string
{
  $query = $db->prepare('SELECT revision FROM utility_confirmation_grants
    WHERE user_id=? AND department_id=? AND facility_id=? AND fiscal_year=?');
  $query->execute([$user, $facility['department_id'], $facility['id'], repairYear($date)]);
  return $query->fetchColumn() ?: null;
}

function requireUtilityConfirmation(PDO $db, array $facility, string $date, array $input, int $user): void
{
  if ($input['source'] !== 'confirmed') return;
  $grant = utilityGrant($db, $facility, $date, $user);
  if (!$grant) throw new HttpError(403, '光熱費の原資料確認資格が必要です。');
  if (($input['grant_revision'] ?? '') !== $grant) {
    throw new HttpError(409, '原資料確認資格が変わりました。入力を控えて確認し直してください。', 'grant_revision', 'VERSION_CONFLICT');
  }
}

function utilityHistory(PDO $db, array $facility, string $date): array
{
  $snapshot = ledgerSnapshotAt($db, $facility, $date);
  $missing = [];
  if ($snapshot['department_name_at_event'] === null) $missing['department'] = '当時の所管名';
  if (!$snapshot['type_unset_at_event'] && $snapshot['type_name_at_event'] === null) $missing['type'] = '当時の種別名';
  $estimate = [];
  if ($missing) {
    $first = oldestLedgerSnapshot($db, $facility);
    foreach ($missing as $key => $label) {
      if (!isset($first[$key . '_name'])) {
        $estimate = [];
        break;
      }
      $estimate[$key . '_name_at_event'] = $first[$key . '_name'];
      $estimate[$key . '_id_at_event'] = $first[$key . '_id'];
    }
  }
  $revision = hash('sha256', serialize([$snapshot, $estimate]));
  return compact('snapshot', 'missing', 'estimate', 'revision');
}

function utilitySnapshot(array $history, array $input, int $user): array
{
  ['snapshot' => $snapshot, 'missing' => $missing, 'estimate' => $estimate, 'revision' => $revision] = $history;
  $source = $input['source'];
  if (!$missing && $source === '') $source = 'historical';
  if ((!$missing && $source !== 'historical') || (isset($input['estimate_revision']) && $input['estimate_revision'] !== $revision)) {
    throw new HttpError(409, '当時情報が変わりました。最新の内容を確認してください。', reason: 'VERSION_CONFLICT');
  }
  if ($missing && !in_array($source, ['confirmed', 'estimated', 'unknown'], true)) {
    throw new HttpError(422, '当時情報の根拠を選択してください。', 'source');
  }
  $snapshot += ['snapshot_source' => $source, 'confirmed_by' => null, 'confirmation_reference' => null];
  if ($source === 'estimated') {
    if (!$estimate || !isset($input['estimate_revision'])) throw new HttpError(422, '最古の履歴を確認してください。', 'source');
    return $estimate + $snapshot;
  }
  if ($source === 'confirmed') {
    $snapshot['confirmed_by'] = $user;
    $snapshot['confirmation_reference'] = textField($input, 'confirmation_reference', '参照番号');
    foreach ($missing as $key => $label) {
      $field = $key . '_name_at_event';
      $snapshot[$field] = textField($input, $field, $label);
    }
  }
  return $snapshot;
}

function insertUtilityRecord(PDO $db, array $facility, array $current, array $values, int $user, string $now): void
{
  $row = $values + [
    'facility_id' => $facility['id'], 'utility_type' => $current['utility_type'], 'contract_id' => $current['id'],
    'billing_ym' => $current['billing_ym'], 'reading_date' => $current['reading_date'], 'manager' => $current['manager'],
    'created_by' => $user, 'created_at' => $now,
  ];
  $insert = $db->prepare('INSERT INTO utility_records(facility_id,utility_type,contract_id,billing_ym,reading_date,manager,
    usage_state,usage_amount,amount_yen,facility_name,department_id_at_event,department_name_at_event,type_id_at_event,
    type_name_at_event,type_unset_at_event,snapshot_source,confirmed_by,confirmation_reference,created_by,created_at)
    VALUES (:facility_id,:utility_type,:contract_id,:billing_ym,:reading_date,:manager,:usage_state,:usage_amount,
      :amount_yen,:facility_name,:department_id_at_event,:department_name_at_event,:type_id_at_event,:type_name_at_event,
      :type_unset_at_event,:snapshot_source,:confirmed_by,:confirmation_reference,:created_by,:created_at)');
  $insert->execute($row);
  if (!$insert->rowCount()) throw new RuntimeException('光熱費の明細を登録できませんでした。');
  audit($db, $user, 'utility.record', (int) $db->lastInsertId(), [
    'domain' => $facility['domain'], 'department_id' => $facility['department_id'], 'reason' => '検針月の光熱費登録',
    'before' => null, 'after' => $row, 'version' => 1,
  ]);
}
