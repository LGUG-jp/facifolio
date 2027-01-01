<?php
declare(strict_types=1);

// 円の合計は SQLite・PHP の整数上限を超え得る。正規化済みの非負整数を扱う。
function budgetCompare(string $a, string $b): int
{
  return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
}

function budgetDifference(string $a, string $b): string
{
  if (budgetCompare($a, $b) < 0) return '-' . budgetDifference($b, $a);
  $borrow = 0;
  for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0; --$i, --$j) {
    $digit = (int) $a[$i] - ($j >= 0 ? (int) $b[$j] : 0) - $borrow;
    $borrow = (int) ($digit < 0);
    $a[$i] = (string) ($digit + 10 * $borrow);
  }
  return ltrim($a, '0') ?: '0';
}

function budgetSummaryRow(int $type, string $label, ?string $budget, ?string $actual, int $missing, bool $utility): array
{
  $rate = $balance = null;
  $warning = '';
  if ($budget !== null && $actual !== null) {
    $balance = budgetDifference($budget, $actual);
    if ($balance[0] === '-') $warning = '超過';
    if ($budget !== '0') {
      // 実績×1000÷予算の商（0.1%単位）と余りで、丸め前の60%超を判定する。
      $quotient = '';
      $remainder = '0';
      $digits = $actual . '000';
      for ($i = 0, $length = strlen($digits); $i < $length; ++$i) {
        $remainder = ltrim($remainder . $digits[$i], '0') ?: '0';
        $digit = 0;
        while (budgetCompare($remainder, $budget) >= 0) {
          $remainder = budgetDifference($remainder, $budget);
          ++$digit;
        }
        $quotient .= $digit;
      }
      $tenths = ltrim($quotient, '0') ?: '0';
      if ($utility && $warning === '' && (budgetCompare($tenths, '600') > 0 || ($tenths === '600' && $remainder !== '0'))) {
        $warning = '注意';
      }
      if (budgetCompare(utilityAdd($remainder, $remainder), $budget) >= 0) $tenths = utilityAdd($tenths, '1');
      $rate = (substr($tenths, 0, -1) ?: '0') . '.' . $tenths[-1];
    }
  }
  return compact('type', 'label', 'budget', 'actual', 'balance', 'rate', 'warning', 'missing');
}

function budgetActuals(PDO $db, array $state, array $access, bool $utility): Generator
{
  $domain = $state['domain'];
  $unit = $state['unit'];
  if (!isset($access[$unit])) return;
  // 現所管で閲覧可否を判定し、当時所管で帰属を決める。所管不明は現所管でのみ別掲する。
  $current = implode(',', array_keys($access));
  if ($utility) {
    $source = 'utility_records';
    $date = 'billing_ym';
    $fields = 'r.utility_type AS item,r.contract_id,r.usage_state';
    $equipment = '';
  } else {
    $source = 'repairs';
    $date = 'repaired_on';
    $fields = "'repair' AS item,r.target_name";
    $enabled = [];
    foreach ($access as $id => $department) {
      if (featureEnabled($db, $id, $domain, 'equipment')) $enabled[] = $id;
    }
    $equipment = $enabled ? ' AND (r.equipment_id IS NULL OR f.department_id IN (' . implode(',', $enabled) . '))'
      : ' AND r.equipment_id IS NULL';
  }
  $query = $db->prepare("SELECT r.id,r.facility_id,r.facility_name,r.$date AS date,$fields,
      r.department_id_at_event,r.type_id_at_event,r.type_name_at_event,r.type_unset_at_event,
      CAST(r.amount_yen AS TEXT) AS amount
    FROM $source r JOIN facilities f ON f.id=r.facility_id
    WHERE f.domain=? AND f.department_id IN ($current) AND r.record_status='active'
      AND (r.department_id_at_event=? OR (r.department_id_at_event IS NULL AND f.department_id=?))
      AND r.$date>=? AND r.$date<? $equipment
    ORDER BY r.department_id_at_event IS NULL,r.$date DESC,r.id DESC");
  $suffix = $utility ? '-04' : '-04-01';
  $query->execute([$domain, $unit, $unit, $state['year'] . $suffix, ($state['year'] + 1) . $suffix]);
  yield from $query;
}

function budgetSummary(PDO $db, int $userId, array $state): array
{
  if ($state['admin']) return [];
  $domain = $state['domain'];
  $unit = $state['unit'];
  $sums = $details = $unknown = $enabled = [];
  foreach (['utility', 'repair'] as $feature) {
    $access = domainAccess($db, $userId, $domain, $feature);
    $enabled[$feature] = isset($access[$unit]);
    $utility = $feature === 'utility';
    foreach (budgetActuals($db, $state, $access, $utility) as $record) {
      $code = $record['item'];
      $type = $record['type_id_at_event'] ?? -1;
      $type_name = $record['type_name_at_event'] ?? ($record['type_unset_at_event'] ? '種別未設定' : '当時種別不明');
      $type_name .= $type === -1 ? '（種別ID不明）' : "（ID {$type}）";
      $date = $record['date'];
      $amount = $record['amount'];
      $name = $record['facility_name'] . "（台帳ID {$record['facility_id']}・" . ($utility
        ? "契約ID {$record['contract_id']}）" : "修繕ID {$record['id']}）{$record['target_name']}");
      $missingAmount = $amount === null && $record['usage_state'] !== 'no_bill';
      $note = $amount !== null ? '' : ($missingAmount ? '料金未入力' : '請求なし');
      if ($record['department_id_at_event'] === null) {
        $unknown[$code] = true;
        $note = '当時所管不明（集計外）' . $note;
      } else {
        $sums[$code][$type] ??= ['label' => $type_name, 'amount' => null, 'missing' => 0];
        if ($amount !== null) {
          $sums[$code][$type]['amount'] = utilityAdd($sums[$code][$type]['amount'] ?? '0', $amount);
        } elseif ($missingAmount) {
          ++$sums[$code][$type]['missing'];
        }
      }
      $details[$code][] = compact('date', 'name', 'type_name', 'amount', 'note');
    }
  }

  $summary = [];
  foreach ($state['items'] as $code => $item) {
    $utility = in_array($code, ['electricity', 'water'], true);
    $available = $utility ? $enabled['utility'] : ($code === 'repair' && $enabled['repair']);
    $byType = $item['mode'] === 'by_type';
    $amounts = $item['amounts'];
    $budget = null;
    foreach ($amounts as $value) $budget = utilityAdd($budget ?? '0', (string) $value);
    $groups = $sums[$code] ?? [];
    $actual = $available && !$groups ? '0' : null;
    $missing = 0;
    $unallocated = false;
    $rows = [];
    foreach ($groups as $type => $group) {
      if ($group['amount'] !== null) $actual = utilityAdd($actual ?? '0', $group['amount']);
      $missing += $group['missing'];
      if ($byType && !isset($amounts[$type])) $unallocated = true;
    }
    $rows[] = budgetSummaryRow(0, '全体', $budget, $actual, $missing, $utility);
    $breakdown = $byType ? $amounts + $groups : (isset($groups[-1]) ? [-1 => $groups[-1]] : []);
    foreach ($breakdown as $type => $_) {
      $name = $state['types'][$type] ?? $state['retiredTypes'][$type] ?? null;
      $label = $type === -1 ? '当時種別ID不明（内数）' : ($name !== null
        ? "{$name}（ID {$type}）" : ($groups[$type]['label'] ?? "種別ID $type"));
      $rows[] = budgetSummaryRow($type, $label, isset($amounts[$type]) ? (string) $amounts[$type] : null,
        isset($groups[$type]) ? $groups[$type]['amount'] : ($available ? '0' : null), $groups[$type]['missing'] ?? 0, $utility);
    }
    $note = '';
    if (!$available) $note = $utility || $code === 'repair' ? '実績の参照元を利用できません。' : '追加費目は実績と連動しません。';
    if ($unallocated) $note .= '全体の予算は設定済みの合計です。実績には予算未設定の種別も含みます。';
    if ($missing) $note .= '料金未入力を除き、判明した金額だけで集計・判定しています。';
    if (isset($unknown[$code])) $note .= '当時所管不明の明細は集計外です。';
    $summary[$code] = ['rows' => $rows, 'details' => $details[$code] ?? [], 'note' => $note];
  }
  return $summary;
}
