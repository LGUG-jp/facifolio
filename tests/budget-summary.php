<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$checks = 0;
function summaryCheck(bool $ok, string $message): void
{
  global $checks;
  if (!$ok) throw new RuntimeException($message);
  ++$checks;
}

foreach (['6000' => '', '6001' => '注意', '10000' => '注意', '10001' => '超過'] as $yen => $warning) {
  $row = budgetSummaryRow(0, '全体', '10000', (string) $yen, 0, true);
  summaryCheck($row['warning'] === $warning && $row['rate'] === ($yen <= 6001 ? '60.0' : '100.0'), "光熱費 $yen 円");
  $repair = budgetSummaryRow(0, '全体', '10000', (string) $yen, 0, false);
  summaryCheck($repair['warning'] === ($yen > 10000 ? '超過' : ''), "修繕費 $yen 円");
}
summaryCheck(budgetRate('1000', '10000', '100') === ['10.0', false]
  && budgetRate('1001', '10000', '100') === ['10.0', true], '増加率10%ちょうどと表示丸め前の超過');
$row = budgetSummaryRow(0, '全体', null, '1', 0, true);
summaryCheck($row['balance'] === null && $row['rate'] === null && $row['warning'] === '', '未設定');
$row = budgetSummaryRow(0, '全体', '0', '1', 0, true);
summaryCheck($row['balance'] === '-1' && $row['rate'] === null && $row['warning'] === '超過', '0円超過');
$row = budgetSummaryRow(0, '全体', '0', '0', 0, true);
summaryCheck($row['balance'] === '0' && $row['rate'] === null && $row['warning'] === '', '双方0円');
$row = budgetSummaryRow(0, '全体', '20000000000000000000', '12000000000000000001', 0, true);
summaryCheck($row['balance'] === '7999999999999999999' && $row['warning'] === '注意', '整数上限を超える合計の1円差');
$row = budgetSummaryRow(0, '全体', '16', '1', 0, true);
summaryCheck($row['rate'] === '6.3', '小数第2位を四捨五入');

$lumpMode = ['mode' => 'lump_sum'];
$current = budgetSummaryRow(0, '全体', '1200000', '900000', 0, false);
$past = budgetSummaryRow(0, '全体', '1000000', '600000', 0, false);
$comparison = budgetComparison($current, 'by_type', $lumpMode, [0 => $past]);
summaryCheck($comparison['previous'] === $past && $comparison['reason'] === '' && $comparison['difference'] === [
  'budget' => '200000', 'actual' => '300000', 'balance' => '-100000', 'rate' => '15.0',
], '管理方式変更でも補正後の全体を比較');
$past = budgetSummaryRow(0, '全体', null, '600000', 0, false);
summaryCheck(budgetComparison($current, 'lump_sum', $lumpMode, [0 => $past])['difference'] === [
  'budget' => null, 'actual' => '300000', 'balance' => null, 'rate' => null,
], '前年度未設定でも判明した実績は比較可能');
$past = budgetSummaryRow(0, '全体', '0', '1', 0, false);
summaryCheck(budgetComparison($current, 'lump_sum', $lumpMode, [0 => $past])['difference'] === [
  'budget' => '1200000', 'actual' => '899999', 'balance' => '300001', 'rate' => null,
], '0円予算の負残を引き、率の差は出さない');
$past = budgetSummaryRow(0, '全体', '1', '20000000000000000000', 0, false);
$current = budgetSummaryRow(0, '全体', '1', '20000000000000000001', 0, false);
summaryCheck(budgetComparison($current, 'lump_sum', $lumpMode, [0 => $past])['difference'] === [
  'budget' => '0', 'actual' => '1', 'balance' => '-1', 'rate' => '100.0',
], '整数上限を超える負残と率の1円差');
$past = budgetSummaryRow(42, '旧名', '16', '1', 0, false);
$current = budgetSummaryRow(42, '新名', '1000', '62', 0, false);
$types = ['mode' => 'by_type'];
$other = budgetSummaryRow(43, '新名', '1000', '62', 0, false);
$comparison = budgetComparison($current, 'by_type', $types, [43 => $other, 42 => $past]);
summaryCheck($comparison['previous'] === $past && $comparison['difference']['rate'] === '-0.1',
  '名称ではなくIDで対応付け、6.2%と6.25%の差を四捨五入');
$pastFraction = budgetSummaryRow(42, '旧名', '20000000000000000000', '1248000000000000000', 0, false);
summaryCheck(budgetComparison($pastFraction, 'by_type', $types, [42 => $past])['difference']['rate'] === '0.0',
  '6.24%と6.25%は丸め前の差を使い、負のゼロにしない');
$missing = budgetSummaryRow(42, '旧名', '100', null, 1, true);
summaryCheck(budgetComparison($current, 'by_type', $types, [42 => $missing])['difference'] === [
  'budget' => '900', 'actual' => null, 'balance' => null, 'rate' => null,
], '実績未入力の場合は予算だけ比較');
$unknown = budgetSummaryRow(-1, '不明', null, '10', 0, false);
foreach ([
  budgetComparison($current, 'by_type', $lumpMode, [0 => $past]),
  budgetComparison($current, 'by_type', $types, [43 => $other]),
  budgetComparison($unknown, 'by_type', $types, [-1 => $unknown]),
  budgetComparison($current, 'by_type', null, []),
] as $comparison) {
  summaryCheck($comparison['previous'] === null && $comparison['reason'] !== ''
    && $comparison['difference'] === ['budget' => null, 'actual' => null, 'balance' => null, 'rate' => null],
    '比較できない内訳は理由を示し差を出さない');
}

$db = new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
migrate($db);
$db->exec("INSERT INTO app_settings VALUES (1,'架空市',1,1,'test');
  INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',2,'test');
  INSERT INTO master_items(id,domain,category,template_key,name) VALUES
    (41,'park','equipment_type','park.local.eq','遊具'),(42,'park','facility_type','park.local.ft','都市公園');
  INSERT INTO users(login,is_admin) VALUES ('staff',0);
  INSERT INTO departments(name,effective_from) VALUES ('甲課','2020-01-01'),('乙課','2020-01-01');
  INSERT INTO memberships VALUES (1,1,1),(1,2,1);
  INSERT INTO user_department_roles VALUES (1,1,'park','staff'),(1,2,'park','viewer');
  DELETE FROM feature_limits WHERE domain='park';
  INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at) VALUES
    ('park',1,'中央','中央',1,'2020-04-01'),('park',2,'東','東',1,'2020-04-01'),('facility',1,'西','西',1,'2020-04-01');
  INSERT INTO equipments(id,facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (21,2,'設備',41,1,'new',1,'2020-04-01')");
$insert = $db->prepare("INSERT INTO repairs(facility_id,equipment_id,repaired_on,target_name,reason,content,amount_yen,
  facility_name,department_id_at_event,type_id_at_event,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
  VALUES (?,?,?,'対象','理由','内容',?,'当時名',?,?,0,'historical','active',1,'2026-04-01',1)");
foreach ([
  [1,null,'2026-04-01',30,1,42], [2,null,'2027-03-31',20,1,null],
  [1,null,'2026-03-31',100,1,42], [1,null,'2027-04-01',200,1,42],
  [1,null,'2026-04-01',300,2,42], [3,null,'2026-04-01',400,1,null],
  [2,21,'2026-04-01',500,1,42], [1,null,'2026-04-01',600,null,null],
] as $values) $insert->execute($values);
$db->exec("INSERT INTO feature_limits VALUES ('park','equipment',2)");
$lump = ['mode' => 'lump_sum', 'amounts' => [0 => 100]];
$state = ['domain' => 'park', 'unit' => 1, 'year' => 2026, 'admin' => false, 'types' => [42 => '都市公園'],
  'items' => ['repair' => $lump, 'electricity' => $lump, 'water' => $lump, 'custom1' => $lump]];
$summary = budgetSummary($db, 1, $state);
$repair = $summary['repair'];
$compact = budgetSummary($db, 1, $state, false)['repair'];
summaryCheck($compact['rows'] === $repair['rows'] && !$compact['details'], '一覧は予算画面と同じ判定で明細を含まない');
summaryCheck(array_column($repair['details'], 'type') === [-1, 42, -1]
  && array_column($repair['details'], 'excluded') === [false, false, true], '当時種別不明の内数と所管不明の計上外を区別');
summaryCheck(!budgetAlertMatches($repair['rows'][1], 'unset', 'lump_sum'), '部署一括の内数は未設定に数えない');
summaryCheck($repair['rows'][0]['balance'] === '50' && $repair['rows'][1]['actual'] === '20', '年度・現所管・当時所管・領域と種別不明');
summaryCheck(array_column($repair['details'], 'amount') === ['20','30','600']
  && str_contains($repair['details'][2]['note'], '集計外'), '設備非開示と当時所管不明の別掲');
$custom = $summary['custom1']['rows'][0];
summaryCheck($custom['actual'] === '0' && $custom['balance'] === '100' && $custom['forecast']['forecast_balance'] === '100',
  '維持管理が有効で委託のない追加費目');
$forecast = budgetForecast(budgetSummaryRow(0, '全体', '1', '20000000000000000000', 0, false),
  ['unpaid' => '20000000000000000000', 'planned' => '2']);
summaryCheck($forecast['ordered_balance'] === '-39999999999999999999' && $forecast['forecast_balance'] === '-40000000000000000001',
  '整数上限を超える負の実績残から未払と未発注を控除');
$state['items']['repair'] = ['mode' => 'by_type', 'amounts' => [42 => 100]];
$db->exec('UPDATE repairs SET amount_yen=15 WHERE id=2');
$repair = budgetSummary($db, 1, $state)['repair'];
summaryCheck(array_column($repair['rows'], 'balance') === ['55','70',null] && str_contains($repair['note'], '設定済み'), '訂正後の全体と種別内訳');
summaryCheck($repair['rows'][1]['label'] === '都市公園（ID 42）' && str_contains($repair['details'][1]['type_name'], 'ID 42'),
  '種別名が同じ場合にも内訳と明細をIDで照合できる');
$db->exec("UPDATE repairs SET record_status='void',voided_at='2026-05-01',void_reason='取消' WHERE id=1");
summaryCheck(budgetSummary($db, 1, $state)['repair']['rows'][0]['balance'] === '85', '取消後の実績残');
$db->exec("DELETE FROM feature_limits WHERE domain='park' AND feature='equipment'");
summaryCheck(budgetSummary($db, 1, $state)['repair']['rows'][0]['actual'] === '515', '移管先の設備が有効');
$db->exec('UPDATE memberships SET active=0 WHERE department_id=2');
$repair = budgetSummary($db, 1, $state)['repair'];
summaryCheck($repair['rows'][0]['actual'] === '0' && array_column($repair['details'], 'amount') === ['600'], '現所管の権限喪失');
$db->exec("INSERT INTO utility_contracts(facility_id,utility_type,manager,effective_from,created_by,created_at)
    VALUES (1,'electricity','甲','2026-03-01',1,'2026-03-01');
  INSERT INTO utility_readings VALUES (1,'2026-04','2026-04-01',1,1,'2026-04-01'),
    (1,'2026-05','2026-05-01',1,1,'2026-05-01'),(1,'2026-06','2026-06-01',1,1,'2026-06-01');
  INSERT INTO utility_records(facility_id,utility_type,contract_id,billing_ym,reading_date,usage_state,amount_yen,
    manager,facility_name,department_id_at_event,type_unset_at_event,snapshot_source,created_by,created_at) VALUES
    (1,'electricity',1,'2026-04','2026-04-01','unknown',NULL,'甲','中央',1,1,'historical',1,'2026-04-01'),
    (1,'electricity',1,'2026-05','2026-05-01','no_bill',NULL,'甲','中央',1,1,'historical',1,'2026-05-01'),
    (1,'electricity',1,'2026-06','2026-06-01','unknown',61,'甲','中央',1,1,'historical',1,'2026-06-01')");
$summary = budgetSummary($db, 1, $state);
$power = $summary['electricity']['rows'][0];
summaryCheck($power['missing'] === 1 && $power['actual'] === '61' && $power['warning'] === '注意', '判明額と請求なし・未入力');
summaryCheck(budgetSummary($db, 1, $state, false)['electricity']['rows'][0] === $power, '注意と料金未入力を一覧でも維持');
summaryCheck($summary['water']['rows'][0]['actual'] === '0' && !$summary['water']['details'], '別費目');
$db->exec("UPDATE utility_records SET record_status='void' WHERE billing_ym='2026-06'");
$power = budgetSummary($db, 1, $state)['electricity']['rows'][0];
summaryCheck($power['actual'] === null && $power['balance'] === null, '判明額なしは0円と区別');
$db->exec("INSERT INTO feature_limits VALUES ('park','utility',1)");
$power = budgetSummary($db, 1, $state)['electricity'];
summaryCheck(!$power['details'] && $power['rows'][0]['missing'] === 0 && $power['rows'][0]['actual'] === null, '元機能無効');
summaryCheck(budgetSummary($db, 1, ['admin' => true] + $state) === [], '設定画面には実績非開示');

echo "budget-summary: $checks 件検証\n";
