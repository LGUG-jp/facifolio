<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function utilityCheck(bool $ok): void
{
  global $checks;
  if (!$ok) throw new RuntimeException('光熱費の検査に失敗しました。検査番号 ' . ($checks + 1));
  ++$checks;
}

function utilityReject(callable $operation): void
{
  try {
    $operation();
  } catch (InvalidArgumentException | HttpError) {
    utilityCheck(true);
    return;
  }
  throw new RuntimeException('無効な契約または明細を受け付けました。');
}

$month = '2024-02';
$identity = ['facility_id' => 1, 'utility_type' => 'electricity', 'contract_key' => '001'];
$base = $identity + [
  'manager' => '架空管理課', 'effective_from' => '2022-01-01', 'effective_to' => null,
  'reading_dates' => [$month => '2024-02-29'],
];
$record = $identity + [
  'billing_ym' => $month, 'record_status' => 'active',
  'usage_state' => 'measured', 'usage_amount' => '0.00', 'amount_yen' => 0,
];
$contracts = $records = $expected = [];
for ($id = 1; $id <= 100; ++$id) {
  $contracts[] = ['facility_id' => $id] + $base;
  $records[] = ['facility_id' => $id, 'amount_yen' => $id] + $record;
  $expected[] = $id;
  $contracts[] = [
    'facility_id' => $id, 'utility_type' => 'water',
    'reading_dates' => $id % 2 ? [$month => '2024-02-10'] : ['2024-03' => '2024-03-10'],
  ] + $base;
  if ($id % 2) $expected[] = null;
}
$contracts[] = ['contract_key' => '1', 'manager' => '別の管理課'] + $base;
$expected[] = 0;
$records[] = ['contract_key' => '1'] + $record;
$records[] = ['billing_ym' => '2023-02', 'usage_amount' => '123.456', 'amount_yen' => null] + $record;
$records[] = ['billing_ym' => '2024-01'] + $record;
$records[] = ['record_status' => 'void'] + $record;
$records[] = ['facility_id' => 101] + $record;
$rows = utilityMonth($month, $contracts, array_reverse($records));
utilityCheck(count($rows) === 151);
utilityCheck(array_map(fn($row) => $row['current']['amount_yen'] ?? null, $rows) === $expected);
utilityCheck(count(utilityMonth('2024-03', $contracts, $records)) === 50);
utilityCheck($rows[0]['previous'] === ['usage_state' => 'measured', 'usage_amount' => '123.456', 'amount_yen' => null]);
utilityCheck(count(array_filter(array_column($rows, 'previous'))) === 1);
utilityCheck($rows[0]['unit'] === 'kWh' && $rows[1]['unit'] === 'm³' && $rows[1]['current'] === null);
$second = utilitySelection($rows, 1, 'electricity', $month, '1');
utilityCheck($second['manager'] === '別の管理課' && $second['current'] === [
  'usage_state' => 'measured', 'usage_amount' => '0.00', 'amount_yen' => 0,
]);
utilityReject(fn() => utilitySelection($rows, 2, 'electricity', $month, '1'));
utilityReject(fn() => utilitySelection($rows, 1, 'water', $month, '1'));
utilityReject(fn() => utilitySelection($rows, 1, 'electricity', '2024-03', '1'));
utilityReject(fn() => utilitySelection($rows, 1, 'electricity', $month, '01'));

$unknown = ['usage_state' => 'unknown', 'usage_amount' => null, 'amount_yen' => 1200] + $record;
$none = ['usage_state' => 'no_bill', 'usage_amount' => null, 'amount_yen' => null, 'billing_ym' => '2023-02'] + $record;
$row = utilityMonth($month, [$base], [$unknown, $none])[0];
utilityCheck($row['current'] === ['usage_state' => 'unknown', 'usage_amount' => null, 'amount_yen' => 1200]);
utilityCheck($row['previous'] === ['usage_state' => 'no_bill', 'usage_amount' => null, 'amount_yen' => null]);
$old = ['effective_to' => '2024-02-15', 'reading_dates' => [$month => '2024-02-15']] + $base;
$new = ['effective_from' => '2024-02-15', 'manager' => '新管理課'] + $old;
$new['effective_to'] = null;
utilityCheck(array_column(utilityMonth($month, [$old, $new], []), 'manager') === ['新管理課']);
utilityCheck(utilityMonth($month, [['effective_from' => '2024-03-01'] + $base], []) === []);
utilityReject(fn() => utilityMonth('2024-13', [], []));
foreach (['2024-02-30', '2024-03-01', ''] as $day) {
  utilityReject(fn() => utilityMonth($month, [['reading_dates' => [$month => $day]] + $base], []));
}
utilityReject(fn() => utilityMonth($month, [$base, $base], []));
utilityReject(fn() => utilityMonth($month, [$base], [$record, $unknown]));
utilityReject(fn() => utilityMonth($month, [$base], [$none, $none]));
foreach ([['usage_amount' => null], ['usage_amount' => '1e2'], ['usage_state' => 'unknown'],
  ['usage_state' => 'no_bill', 'usage_amount' => null], ['amount_yen' => 0.1]] as $bad) {
  utilityReject(fn() => utilityMonth($month, [$base], [$bad + $record]));
}
echo "utility-month: $checks 件検証\n";
