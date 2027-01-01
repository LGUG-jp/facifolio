<?php
declare(strict_types=1);

const UTILITY_FISCAL_MONTHS = [4, 5, 6, 7, 8, 9, 10, 11, 12, 1, 2, 3];

// 使用量は最大100文字の非負小数。円の合計も整数の上限を超え得るため、桁を揃えて足す。
function utilityAdd(string $left, string $right): string
{
  [$a, $af] = array_pad(explode('.', $left), 2, '');
  [$b, $bf] = array_pad(explode('.', $right), 2, '');
  $scale = max(strlen($af), strlen($bf));
  $width = max(strlen($a), strlen($b));
  $a = str_pad($a, $width, '0', STR_PAD_LEFT) . str_pad($af, $scale, '0');
  $b = str_pad($b, $width, '0', STR_PAD_LEFT) . str_pad($bf, $scale, '0');
  $carry = 0;
  for ($i = $width + $scale - 1; $i >= 0; $i--) {
    $digit = (int) $a[$i] + (int) $b[$i] + $carry;
    $a[$i] = (string) ($digit % 10);
    $carry = intdiv($digit, 10);
  }
  $integer = ltrim($carry . substr($a, 0, $width), '0') ?: '0';
  $fraction = rtrim(substr($a, $width), '0');
  return $fraction === '' ? $integer : "$integer.$fraction";
}

// 先に両年度の月を並べる。当年の契約を起点にすると、前年中に終了した契約が落ちる。
function utilitySummaryRows(PDO $db, string $domain, int $unit, int $year, string $type): Generator
{
  $sql = "WITH RECURSIVE months(start, n) AS (
      SELECT ?, 1 UNION ALL SELECT date(start,'+1 month'), n+1 FROM months WHERE n < 24
    )
    SELECT substr(m.start,1,7) AS billing_ym, c.facility_id, f.status AS facility_status, c.id AS contract_id, r.reading_date,
      coalesce(b.manager,c.manager) AS manager, coalesce(b.facility_name,f.name) AS facility_name,
      b.usage_state, b.amount_yen, b.usage_amount, b.snapshot_source, b.department_name_at_event,
      b.type_id_at_event, b.type_name_at_event, b.type_unset_at_event
    FROM facilities f JOIN utility_contracts c ON c.facility_id=f.id
    JOIN months m ON c.effective_from < date(m.start,'+1 month') AND (c.effective_to IS NULL OR c.effective_to>m.start)
    LEFT JOIN utility_readings r ON r.contract_id=c.id AND r.billing_ym=substr(m.start,1,7)
    LEFT JOIN utility_records b ON b.contract_id=c.id AND b.billing_ym=r.billing_ym AND b.record_status='active'
    WHERE f.domain=? AND f.department_id=? AND c.utility_type=?";
  $query = $db->prepare($sql);
  $query->execute([sprintf('%04d-04-01', $year - 1), $domain, $unit, $type]);
  foreach ($query as $row) {
    // 検針日が確定していて明細がまだない契約だけ、個別入力と同じ時点の履歴で分類する。
    if ($row['reading_date'] !== null && $row['usage_state'] === null) {
      $facility = ['id' => $row['facility_id'], 'name' => $row['facility_name'], 'domain' => $domain];
      $row = ledgerSnapshotAt($db, $facility, $row['reading_date']) + $row;
    }
    yield $row;
  }
}

function utilitySummaryCategory(array $row): array
{
  if ($row['reading_date'] === null) return ['unread', '検針日未確認'];
  if ($row['type_unset_at_event']) return ['unset', '種別未設定'];
  if ($row['type_id_at_event'] !== null) {
    $id = $row['type_id_at_event'];
    return ['id:' . $id, $row['type_name_at_event'] . "（ID {$id}）"];
  }
  // 名称だけの原資料確認を同名のマスタに名寄せしない。
  return $row['type_name_at_event'] !== null ? ['confirmed', '原資料確認（名称のみ）'] : ['unknown', '当時情報不明'];
}

const UTILITY_FOLLOW_UP = ['missing' => '明細未入力', 'unread' => '検針日未確認', 'amount' => '料金未入力'];

function utilityMonthAccumulate(array &$sum, array $row, string $filter = ''): bool
{
  $reason = match (true) {
    $row['reading_date'] === null => '検針日未確認',
    $row['usage_state'] === null => '明細未入力',
    $row['usage_state'] === 'no_bill' => '請求なし',
    $row['usage_state'] === 'unknown' => '使用量不明',
    default => null,
  };
  if ($reason !== null) $sum['reasons'][$reason] = ($sum['reasons'][$reason] ?? 0) + 1;
  $missingAmount = $row['amount_yen'] === null && in_array($row['usage_state'], ['measured', 'unknown'], true);
  if ($missingAmount) {
    $sum['reasons']['料金未入力'] = ($sum['reasons']['料金未入力'] ?? 0) + 1;
  }
  foreach (['amount_yen', 'usage_amount'] as $metric) {
    if ($row[$metric] !== null) $sum[$metric] = utilityAdd($sum[$metric] ?? '0', (string) $row[$metric]);
  }
  return $filter === '' || $reason === $filter || ($filter === '料金未入力' && $missingAmount);
}

function utilityPeriodMonths(int $year, string $today): array
{
  $current = repairYear($today);
  if ($year !== $current) return $year < $current ? UTILITY_FISCAL_MONTHS : [];
  $month = (int) substr($today, 5, 2);
  return array_slice(UTILITY_FISCAL_MONTHS, 0, array_search($month, UTILITY_FISCAL_MONTHS, true));
}

function utilityDelta(array $current, array $previous, string $metric, ?bool &$overTen = null): ?string
{
  $overTen = false;
  $missing = $metric === 'amount_yen' ? '料金未入力' : '使用量不明';
  foreach ([$current, $previous] as $sum) {
    if ($sum[$metric] === null) return null;
    foreach (['検針日未確認', '明細未入力', '請求なし', $missing] as $reason) {
      if (isset($sum['reasons'][$reason])) return null;
    }
  }
  // 使用量も同じ桁数の整数に直してから、表示の丸め前に増減幅を判定する。
  [$a, $af] = array_pad(explode('.', $current[$metric]), 2, '');
  [$b, $bf] = array_pad(explode('.', $previous[$metric]), 2, '');
  $scale = max(strlen($af), strlen($bf));
  $a = ltrim($a . str_pad($af, $scale, '0'), '0') ?: '0';
  $b = ltrim($b . str_pad($bf, $scale, '0'), '0') ?: '0';
  if ($b === '0') return null;
  $diff = budgetDifference($a, $b);
  [$rate, $overTen] = budgetRate(ltrim($diff, '-'), $b, '100');
  return ($diff[0] === '-' ? '-' : '+') . $rate . '%';
}

function utilitySummary(PDO $db, array &$view, array $input): void
{
  $domain = $view['domain'];
  $unit = positiveId($input['department_id'] ?? '');
  $access = domainAccess($db, $view['user']['id'], $domain, 'utility')[$unit]
    ?? throw new HttpError(404, '対象が見つかりません。');
  $department = $access['name'];
  // 台帳の選択は集計条件ではない。移管後は選択だけを外し、元の一覧に戻す。
  if (isset($input['id'])) {
    $exists = $db->prepare('SELECT 1 FROM facilities WHERE id=? AND department_id=? AND domain=?');
    $exists->execute([positiveId($input['id']), $unit, $domain]);
    if (!$exists->fetchColumn()) unset($input['id']);
  }
  $return = parkLedgerReturn($input, $unit, $domain);
  $today = nowJst();
  $year = $input['year'] ?? (string) repairYear($today);
  $type = $input['utility_type'] ?? 'electricity';
  $category = $input['category'] ?? 'all';
  $month = $input['month'] ?? '';
  $follow = $input['follow'] ?? '';
  if ($follow !== '' && (!is_string($follow) || !isset(UTILITY_FOLLOW_UP[$follow]) || $month === '')) {
    throw new HttpError(422, '確認する月と未入力の区分を指定してください。');
  }
  $reasonFilter = UTILITY_FOLLOW_UP[$follow] ?? '';
  $view['utilitySummary'] = compact('department', 'year', 'category', 'month') + [
    'base' => ['page' => 'utility-summary', 'domain' => $domain] + $return['back'], 'detail' => $return['detail'],
    'utility_type' => $type, 'categories' => ['all' => '全体'],
  ];
  if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') {
    throw new HttpError(422, '年度は1000から9998までの西暦4桁で指定してください。', 'year');
  }
  if (!isset(UTILITY_TYPES[$type])) throw new HttpError(422, '電気か水道を選んでください。', 'utility_type');
  if ($month !== '' && !preg_match('/\A([1-9]|1[0-2])\z/', $month)) {
    throw new HttpError(422, '明細の月は1から12までで指定してください。', 'month');
  }

  $empty = ['amount_yen' => null, 'usage_amount' => null, 'reasons' => []];
  $totals = ['current' => $empty, 'previous' => $empty];
  $months = array_fill_keys(UTILITY_FISCAL_MONTHS, $totals);
  $start = $year . '-04';
  $details = $latest = [];
  $categories = $view['utilitySummary']['categories'];
  foreach (utilitySummaryRows($db, $domain, $unit, (int) $year, $type) as $row) {
    [$key, $label] = utilitySummaryCategory($row);
    // 改名の前後は同じIDに計上し、選択肢には両年度で直近の検針時の名称を使う。
    if (!isset($categories[$key]) || $row['reading_date'] > $latest[$key]) {
      $categories[$key] = $label;
      $latest[$key] = $row['reading_date'];
    }
    if ($category !== 'all' && $category !== $key) continue;
    $number = (int) substr($row['billing_ym'], 5);
    $slot = $row['billing_ym'] >= $start ? 'current' : 'previous';
    $matches = utilityMonthAccumulate($months[$number][$slot], $row, $reasonFilter);
    if ($number === (int) $month && $matches && ($reasonFilter === '' || $slot === 'current')) {
      $details[] = [
        'category_label' => $label,
        'can_enter' => $access['role'] === 'staff' && $row['facility_status'] !== 'retired' && $row['usage_state'] === null,
      ] + $row;
    }
  }
  $view['utilitySummary']['categories'] = $categories;
  if (!isset($categories[$category])) {
    throw new HttpError(422, '指定した年度と料金種別の一覧から種別を選び直してください。', 'category');
  }
  $periodMonths = utilityPeriodMonths((int) $year, $today);
  $lastMonth = end($periodMonths);
  $period = $totals;
  foreach ($months as $number => $pair) {
    foreach ($pair as $slot => $sum) {
      foreach (['amount_yen', 'usage_amount'] as $metric) {
        if ($sum[$metric] !== null) $totals[$slot][$metric] = utilityAdd($totals[$slot][$metric] ?? '0', $sum[$metric]);
      }
      foreach ($sum['reasons'] as $reason => $count) {
        $totals[$slot]['reasons'][$reason] = ($totals[$slot]['reasons'][$reason] ?? 0) + $count;
      }
    }
    // 4月から順に足した途中の合計を、両年度とも同じ月で切り出す。
    if ($number === $lastMonth) $period = $totals;
  }
  $period['months'] = $periodMonths;
  foreach (['amount_yen', 'usage_amount'] as $metric) {
    $period['delta'][$metric] = utilityDelta($period['current'], $period['previous'], $metric);
  }
  usort($details, static fn($a, $b) => $b['billing_ym'] <=> $a['billing_ym'] ?: $a['contract_id'] <=> $b['contract_id']);
  $view['utilitySummary'] += compact('months', 'totals', 'details', 'period', 'reasonFilter');
}
