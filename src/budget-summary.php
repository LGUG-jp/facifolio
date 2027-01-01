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

function budgetProduct(string $a, string $b): string
{
  if ($a === '0' || $b === '0') return '0';
  $product = str_repeat('0', strlen($a) + strlen($b));
  for ($i = strlen($a) - 1; $i >= 0; --$i) {
    $carry = 0;
    for ($j = strlen($b) - 1; $j >= 0; --$j) {
      $digit = (int) $a[$i] * (int) $b[$j] + (int) $product[$i + $j + 1] + $carry;
      $product[$i + $j + 1] = (string) ($digit % 10);
      $carry = intdiv($digit, 10);
    }
    $product[$i] = (string) $carry;
  }
  return ltrim($product, '0');
}

// 分母は正。商（0.1%単位）と余りで丸め前の閾値超過を判定する。
function budgetRate(string $actual, string $budget, string $threshold): array
{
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
  $exceeds = budgetCompare($tenths, $threshold) > 0 || ($tenths === $threshold && $remainder !== '0');
  if (budgetCompare(utilityAdd($remainder, $remainder), $budget) >= 0) $tenths = utilityAdd($tenths, '1');
  return [(substr($tenths, 0, -1) ?: '0') . '.' . $tenths[-1], $exceeds];
}

function budgetSummaryRow(int $type, string $label, ?string $budget, ?string $actual, int $missing, bool $utility): array
{
  $rate = $balance = null;
  $warning = '';
  if ($budget !== null && $actual !== null) {
    $balance = budgetDifference($budget, $actual);
    if ($balance[0] === '-') $warning = '超過';
    if ($budget !== '0') {
      [$rate, $exceeds] = budgetRate($actual, $budget, '600');
      if ($utility && $warning === '' && $exceeds) $warning = '注意';
    }
  }
  return compact('type', 'label', 'budget', 'actual', 'balance', 'rate', 'warning', 'missing');
}

function budgetComparison(array $row, string $mode, ?array $previousItem, array $previousByType): array
{
  $difference = ['budget' => null, 'actual' => null, 'balance' => null, 'rate' => null];
  $type = $row['type'];
  $reason = match (true) {
    !$previousItem => '前年度に該当費目なし',
    $type === -1 => '種別ID不明',
    $type !== 0 && $mode !== $previousItem['mode'] => '管理方式変更',
    !isset($previousByType[$type]) => '前年度に該当種別なし',
    default => '',
  };
  $previous = $reason === '' ? $previousByType[$type] : null;
  if ($previous !== null) {
    foreach (['budget', 'actual'] as $key) {
      if (isset($row[$key], $previous[$key])) $difference[$key] = budgetDifference($row[$key], $previous[$key]);
    }
    if (isset($row['balance'], $previous['balance'])) {
      // 負の残額も非負整数の加減算だけで扱う。
      $difference['balance'] = budgetDifference(utilityAdd($row['budget'], $previous['actual']),
        utilityAdd($previous['budget'], $row['actual']));
    }
    if (isset($row['rate'], $previous['rate'])) {
      // 両年度の実績額÷予算額を通分し、差を求めてから0.1ポイント単位に丸める。
      $numerator = budgetDifference(budgetProduct($row['actual'], $previous['budget']),
        budgetProduct($previous['actual'], $row['budget']));
      [$rate] = budgetRate(ltrim($numerator, '-'), budgetProduct($row['budget'], $previous['budget']), '0');
      $difference['rate'] = $numerator[0] === '-' && $rate !== '0.0' ? '-' . $rate : $rate;
    }
  }
  return compact('previous', 'difference', 'reason');
}

const BUDGET_ALERTS = ['' => 'すべて', 'over' => '超過', 'watch' => '注意', 'unset' => '予算未設定', 'zero' => '0円予算'];

// 絞り込みは選択年度の行に適用し、前年度は同じ費目・種別の行だけを対応付ける。
function budgetOverview(PDO $db, array $user, array $state, bool $compare, string $alert, string $kind,
                        bool $details = false, bool $prior = false): array
{
  $unmapped = [];
  $summary = budgetSummary($db, $user['id'], $state, $details && !$prior, $unmapped);
  $previous = null;
  if ($compare) {
    $previous = budgetState($db, $user, $state['domain'], $state['unit'], $state['year'] - 1);
    $previous['unmapped'] = [];
    $previous['summary'] = budgetSummary($db, $user['id'], $previous, $prior, $previous['unmapped']);
  }
  $counts = array_fill_keys(array_keys(BUDGET_ALERTS), [0, 0]);
  $kinds = ['' => 'すべて', 0 => '全体のみ'];
  $visible = [];
  foreach ($summary as $code => $group) {
    $mode = $state['items'][$code]['mode'];
    foreach ($group['rows'] as $row) {
      $type = $row['type'];
      if ($type !== 0) $kinds[$type] = $row['label'];
      if ($kind !== '' && $kind !== (string) $type) continue;
      foreach (BUDGET_ALERTS as $key => $_) {
        if (!budgetAlertMatches($row, $key, $mode)) continue;
        ++$counts[$key][(int) ($type !== 0)];
        if ($key === $alert) $visible[$code][] = $row;
      }
    }
  }
  // 年度切替や予算取消で種別がなくなっても、全件には戻さない。
  if (!isset($kinds[$kind])) {
    if ($kind !== '-1') positiveId($kind);
    $kinds[$kind] = '指定した種別（該当なし）';
  }
  return $state + compact('summary', 'unmapped', 'previous', 'prior', 'alert', 'kind', 'counts', 'kinds', 'visible');
}

function budgetComparisonRows(array $budget, string $code): Generator
{
  $previous = $budget['previous'];
  $oldItem = $previous['items'][$code] ?? null;
  $previousByType = array_column($previous['summary'][$code]['rows'] ?? [], null, 'type');
  foreach ($budget['visible'][$code] as $row) {
    yield [$row, budgetComparison($row, $budget['items'][$code]['mode'], $oldItem, $previousByType)];
  }
}

function budgetAlertMatches(array $row, string $alert, string $mode): bool
{
  return match ($alert) {
    '' => true,
    'over' => $row['warning'] === '超過',
    'watch' => $row['warning'] === '注意',
    'unset' => $row['budget'] === null && ($row['type'] === 0 || $mode === 'by_type'),
    'zero' => $row['budget'] === '0',
    default => false,
  };
}

function budgetActuals(PDO $db, array $state, array $access, bool $utility, bool $withDetails): Generator
{
  $domain = $state['domain'];
  $unit = $state['unit'];
  if (!isset($access[$unit])) return;
  // 現所管で閲覧可否を判定し、当時所管で帰属を決める。所管不明は現所管でのみ別掲する。
  $current = implode(',', array_keys($access));
  if ($utility) {
    $source = 'utility_records';
    $date = 'billing_ym';
    $fields = 'r.utility_type AS item,r.usage_state' . ($withDetails ? ',r.contract_id,f.status' : '');
    $equipment = '';
  } else {
    $source = 'repairs';
    $date = 'repaired_on';
    $fields = "'repair' AS item" . ($withDetails ? ',r.target_name' : '');
    $enabled = [];
    foreach ($access as $id => $department) {
      if (featureEnabled($db, $id, $domain, 'equipment')) $enabled[] = $id;
    }
    $equipment = ' AND r.work_order_id IS NULL AND (r.equipment_id IS NULL'
      . ($enabled ? ' OR f.department_id IN (' . implode(',', $enabled) . ')' : '') . ')';
  }
  if ($withDetails) $fields .= ",r.id,r.facility_id,r.facility_name,r.$date AS date,f.department_id";
  $query = $db->prepare("SELECT $fields,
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

// 全対象の認可後、支払日ではなく対象年度でまとめる。対象施設を結合して金額を複製しない。
function budgetContracts(PDO $db, array $state, string $category, bool $withDetails): Generator
{
  $visible = contractVisibility($db, $state['domain'], $state['unit'], $category);
  $fields = $withDetails ? ',p.id AS payment_id,p.date AS payment_date' : '';
  $query = $db->prepare("SELECT c.id,c.service,c.status,c.kind,c.kind_name,y.item,
      CAST(y.planned AS TEXT) AS planned,CAST(y.ordered AS TEXT) AS ordered,CAST(p.amount AS TEXT) AS amount $fields
    FROM contracts c JOIN contract_years y ON y.contract_id=c.id
    LEFT JOIN contract_payments p ON p.contract_id=c.id AND p.year=y.year AND p.status='active'
    WHERE c.domain=? AND c.department_id=? AND c.category=? AND y.year=? AND $visible
      AND (c.status<>'cancelled' OR y.ordered>0 OR p.id IS NOT NULL)
    ORDER BY c.id,p.id");
  $query->execute([$state['domain'], $state['unit'], $category, $state['year']]);
  $contract = null;
  foreach ($query as $row) {
    if ($contract === null || $contract['id'] !== $row['id']) {
      if ($contract !== null) yield $contract;
      $contract = $row + ['paid' => '0', 'payments' => []];
    }
    if ($row['amount'] === null) continue;
    $contract['paid'] = utilityAdd($contract['paid'], $row['amount']);
    if ($withDetails) $contract['payments'][] = [
      'id' => $row['payment_id'], 'date' => $row['payment_date'], 'amount' => $row['amount'],
    ];
  }
  if ($contract !== null) yield $contract;
}

function budgetForecast(array $row, array $totals): array
{
  $unpaid = $totals['unpaid'] ?? '0';
  $unknown = $totals['unknown'] ?? 0;
  $planned = $unknown ? null : ($totals['planned'] ?? '0');
  $lines = $totals['lines'] ?? [];
  $ordered_balance = $forecast_balance = null;
  if ($row['budget'] !== null) {
    // 実績残が既に負でも、非負の控除額を合算してから引く。
    $committed = utilityAdd($row['actual'], $unpaid);
    $ordered_balance = budgetDifference($row['budget'], $committed);
    if ($planned !== null) $forecast_balance = budgetDifference($row['budget'], utilityAdd($committed, $planned));
  }
  return compact('ordered_balance', 'forecast_balance', 'unpaid', 'planned', 'unknown', 'lines');
}

function budgetSummary(PDO $db, int $userId, array $state, bool $withDetails = true, ?array &$unmapped = null): array
{
  if ($state['admin']) return [];
  $domain = $state['domain'];
  $unit = $state['unit'];
  $sums = $details = $unknown = $enabled = [];
  foreach (['utility', 'repair'] as $feature) {
    $access = domainAccess($db, $userId, $domain, $feature);
    $enabled[$feature] = isset($access[$unit]);
    $utility = $feature === 'utility';
    $grants = [];
    foreach (budgetActuals($db, $state, $access, $utility, $withDetails) as $record) {
      $code = $record['item'];
      $type = $record['type_id_at_event'] ?? -1;
      $type_name = $record['type_name_at_event'] ?? ($record['type_unset_at_event'] ? '種別未設定' : '当時種別不明');
      $type_name .= $type === -1 ? '（種別ID不明）' : "（ID {$type}）";
      $amount = $record['amount'];
      $missingAmount = $amount === null && $record['usage_state'] !== 'no_bill';
      $excluded = $record['department_id_at_event'] === null;
      if ($excluded) {
        $unknown[$code] = true;
      } else {
        $sums[$code][$type] ??= ['label' => $type_name, 'amount' => null, 'missing' => 0];
        if ($amount !== null) {
          $sums[$code][$type]['amount'] = utilityAdd($sums[$code][$type]['amount'] ?? '0', $amount);
        } elseif ($missingAmount) {
          ++$sums[$code][$type]['missing'];
        }
      }
      if (!$withDetails) continue;
      $date = $record['date'];
      $facility = $record['facility_id'];
      $department = $record['department_id'];
      $name = $record['facility_name'] . "（台帳ID {$facility}・" . ($utility
        ? "契約ID {$record['contract_id']}）" : "修繕ID {$record['id']}）{$record['target_name']}");
      $note = $amount !== null ? '' : ($missingAmount ? '料金未入力' : '請求なし');
      if ($excluded) $note = '当時所管不明（集計外）' . $note;
      $link = null;
      if ($access[$department]['role'] === 'staff') {
        $base = ['domain' => $domain, 'department_id' => $department];
        if ($utility && $record['status'] !== 'retired') {
          $link = '/?' . http_build_query(['page' => 'utility'] + $base + ['id' => $facility,
            'billing_ym' => $date, 'utility_type' => $code, 'contract_key' => $record['contract_id']]) . '#billing';
        } elseif (!$utility) {
          $grants[$department] ??= repairGrants($db, $userId, $department);
          $rights = $grants[$department][$facility][$state['year']] ?? [];
          if (isset($rights['correct']) || isset($rights['cancel'])) {
            $link = '/?' . http_build_query(['page' => 'repairs'] + $base + ['facility_id' => $facility,
              'selected_repair' => $record['id']]) . '#results';
          }
        }
      }
      $details[$code][] = compact('date', 'name', 'type', 'type_name', 'amount', 'note', 'excluded', 'link');
    }
  }

  $forecasts = [];
  $year = $state['year'];
  foreach (['projects' => 'project', 'maintenance' => 'maintenance'] as $page => $category) {
    $enabled[$page] = isset(domainAccess($db, $userId, $domain, $page)[$unit]);
    if (!$enabled[$page]) continue;
    $project = $category === 'project';
    $label = $project ? '工事' : '委託';
    foreach (budgetContracts($db, $state, $category, $withDetails) as $contract) {
      $code = $project ? 'repair' : $contract['item'];
      $mapped = $project || (str_starts_with($code, 'custom') && isset($state['items'][$code]));
      if (!$mapped && $unmapped === null) continue;
      $type = (int) $contract['kind'];
      $type_name = $contract['kind_name'] . ($type ? "（ID {$type}）" : '');
      $paid = $contract['paid'];
      $unpaid = budgetDifference($contract['ordered'], $paid);
      $planned = $contract['planned'];
      if ($withDetails || !$mapped) {
        $link = '/?' . http_build_query(['page' => $page, 'domain' => $domain, 'department_id' => $unit,
          'year' => $year, 'selected' => $contract['id']]);
        $name = "{$contract['service']}（{$label}契約ID {$contract['id']}）";
        $status = match ($contract['status']) {
          'planned' => '未発注',
          'ordered' => $project ? '発注済み' : '契約済み',
          'cancelled' => $project ? '中止' : '取消済み',
        };
        $line = compact('name', 'type', 'type_name', 'link', 'paid', 'unpaid', 'planned', 'status');
        if (!$mapped) {
          $unmapped[] = $line;
          continue;
        }
        foreach ($contract['payments'] as $payment) {
          $details[$code][] = [
            $category => true, 'date' => $payment['date'], 'type' => $type, 'type_name' => $type_name,
            'name' => "{$contract['service']}（{$label}契約ID {$contract['id']}・支払ID {$payment['id']}）",
            'amount' => $payment['amount'], 'note' => "{$year}年度の支払", 'excluded' => false, 'link' => $link,
          ];
        }
      }
      $sums[$code][$type] ??= ['label' => $type_name, 'amount' => '0', 'missing' => 0];
      $sums[$code][$type]['amount'] = utilityAdd($sums[$code][$type]['amount'], $paid);
      // 複数種別・種別不明は全体だけ。予定しかない種別も内訳に残す。
      foreach ($type && $state['items'][$code]['mode'] === 'by_type' ? [0, $type] : [0] as $target) {
        $total = &$forecasts[$code][$target];
        $total['unpaid'] = utilityAdd($total['unpaid'] ?? '0', $unpaid);
        if ($planned === null) $total['unknown'] = ($total['unknown'] ?? 0) + 1;
        else $total['planned'] = utilityAdd($total['planned'] ?? '0', $planned);
        if ($withDetails) $total['lines'][] = $line;
        unset($total);
      }
    }
  }

  $summary = [];
  foreach ($state['items'] as $code => $item) {
    $utility = in_array($code, ['electricity', 'water'], true);
    $linked = $code === 'repair' ? $enabled['projects'] : (str_starts_with($code, 'custom') && $enabled['maintenance']);
    $available = $linked || ($utility ? $enabled['utility'] : ($code === 'repair' && $enabled['repair']));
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
    unset($groups[0]);
    $breakdown = $byType ? $amounts + $groups : (isset($groups[-1]) ? [-1 => $groups[-1]] : []);
    foreach ($breakdown as $type => $_) {
      $name = $state['types'][$type] ?? $state['retiredTypes'][$type] ?? null;
      $label = $type === -1 ? '当時種別ID不明（内数）' : ($name !== null
        ? "{$name}（ID {$type}）" : ($groups[$type]['label'] ?? "種別ID $type"));
      $rows[] = budgetSummaryRow($type, $label, isset($amounts[$type]) ? (string) $amounts[$type] : null,
        isset($groups[$type]) ? $groups[$type]['amount'] : ($available ? '0' : null), $groups[$type]['missing'] ?? 0, $utility);
    }
    foreach ($rows as &$row) {
      $row['forecast'] = $linked && $row['type'] >= 0 ? budgetForecast($row, $forecasts[$code][$row['type']] ?? []) : null;
    }
    unset($row);
    $note = $available ? '' : '実績の参照元を利用できません。';
    if ($unallocated) $note .= '全体の予算は設定済みの合計です。実績には予算未設定の種別も含みます。';
    if ($missing) $note .= '料金未入力を除き、判明した金額だけで集計・判定しています。';
    if (isset($unknown[$code])) $note .= '当時所管不明の明細は集計外です。';
    $summary[$code] = ['rows' => $rows, 'details' => $details[$code] ?? [], 'note' => $note, 'available' => $available];
  }
  return $summary;
}
