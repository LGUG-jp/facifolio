<?php
declare(strict_types=1);

const DEMO_WEEDING_ITEM = 'custom00000000000000000000000000000001';

function demoRecords(PDO $db, int $scale): void
{
  $user = (int) $db->query("SELECT id FROM users WHERE login='demo-staff'")->fetchColumn();
  // 業務データの入力者とは別に、初回設定前に停止した職員を用意する。
  $db->exec("INSERT INTO users(login,is_admin,active) VALUES ('demo-inactive',0,0)");
  $unit = (int) $db->query('SELECT id FROM departments')->fetchColumn();
  $masters = $db->query('SELECT template_key,id FROM master_items WHERE template_key IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
  $db->exec("INSERT INTO persons(name,kind,can_work,can_inspect) VALUES ('点検担当（架空）','internal',1,1)");
  $worker = (int) $db->lastInsertId();
  $equipment = ['すべり台' => 'playground', 'ベンチ' => 'bench', '園灯' => 'lighting', '水飲み場' => 'water'];
  foreach (['park' => 3 * $scale, 'facility' => $scale] as $domain => $count) {
    $park = $domain === 'park';
    for ($i = 1; $i <= $count; $i++) {
      $name = $park ? match ($i) {
        1, 2 => 'みどり公園',
        3 => '青空市みずべの自然観察と多世代交流のための中央ふれあい公園',
        default => "青葉第{$i}公園",
      } : "星見第{$i}公民館";
      $attributes = ledgerAttributes($db, $domain, [
        'management_no' => sprintf('%s-%04d', $park ? 'P' : 'F', $i),
        'address' => ($i % 2 ? '東町' : '西町') . $i . '番地', 'daily' => '1',
        'area_sqm' => (string) (300 + $i * 13), 'installed_on' => '2022-04-01',
      ]);
      $id = insertLedger($db, $user, $unit, $domain, $name, $attributes, [
        'type_master_id' => $masters[$park ? 'park.ftype.block' : 'facility.ftype.community_center'],
        'area_master_id' => null, 'management_category_id' => $masters['common.mgmt.direct'],
      ], []);
      if (!$park) continue;
      for ($n = 0; $n < 10; $n++) {
        $label = array_keys($equipment)[$n % count($equipment)];
        $type = $equipment[$label];
        insertEquipment($db, $user, $unit, $id, [
          'name' => $i === 1 && in_array($n, [0,4], true) ? $label : $label . (intdiv($n, 4) + 1), 'number' => "E-$i-$n", 'quantity' => 1,
          'type' => $masters['park.etype.' . $type], 'installed' => '2022-04-01', 'note' => '', 'changes' => [],
        ], 'new', playground: $type === 'playground' ? $masters['park.ptype.slide'] : null);
      }
    }
  }

  demoPlan($db, $user, loadConfig()['storage_path']);

  // 新規 DB の初期履歴だけを、最初の業務日以前から有効にする。
  $db->exec("UPDATE departments SET effective_from='2022-04-01';
    UPDATE inspection_department_history SET effective_from='2022-04-01';
    UPDATE inspection_type_history SET effective_from='2022-04-01';
    UPDATE repair_facility_history SET effective_from='2022-04-01';
    UPDATE classification_history SET recorded_at='2022-04-01 00:00:00'");
  foreach ($db->query('SELECT * FROM facilities ORDER BY id') as $facility) {
    if ($facility['domain'] === 'park') demoParkHistory($db, $facility, $user, $worker, $masters, $scale === 1 && $facility['id'] === 1);
    demoUtilities($db, $facility, $user);
  }
  // 確定済みの日誌と件数を分けて確認できる、分数未入力の例。
  $input = ['action'=>'draft', 'work_on'=>substr(nowJst(), 0, 10), 'workers'=>json_encode([(string)$worker]),
    'rows'=>json_encode([['facility_id'=>'1', 'equipment_id'=>'', 'work_type_id'=>(string)$masters['common.work.cleaning'],
      'status'=>'done', 'content'=>'広場の清掃（時間を確認中）', 'duration_minutes'=>'']], JSON_THROW_ON_ERROR)];
  writeWorkDraft($db, [$user, $unit, 1], $input, newKey(), hash('sha256', serialize($input)));
  demoBudgets($db, $unit, $user, $scale);
  if ($scale === 1) demoContracts($db, $unit);
  if ($db->query('PRAGMA foreign_key_check')->fetch()) throw new RuntimeException();
}

function demoContracts(PDO $db, int $unit): void
{
  $db->exec("DELETE FROM feature_limits WHERE feature IN ('maintenance','projects') AND domain='park' AND department_id IS NULL");
  $db->exec("INSERT INTO vendors(name) VALUES ('青空造園（架空）')");
  $vendor = $db->lastInsertId();
  $staff = $db->query("SELECT * FROM users WHERE login='demo-staff'")->fetch();
  $write = fn(array $input) => contractWrite($db, maintenanceState($db, $staff, 'park', $unit), $input);
  $id = $write([
    'action' => 'create', 'service' => '園路の除草', 'targets' => '[{"facility_id":"1","equipment_id":""}]',
    'from' => '2025-04-01', 'until' => '', 'method' => 'direct', 'provider' => '青空市公園班',
    'vendor_id' => '', 'frequency' => '月1回', 'note' => '', 'years' => '[]', 'ordered_on' => '',
  ]);
  $contract = ['contract_id' => (string) $id];
  $write($contract + [
    'action' => 'term', 'from' => '2026-04-01', 'until' => '2027-04-01', 'method' => 'outsourced',
    'provider' => '', 'vendor_id' => $vendor, 'frequency' => '月2回', 'note' => '',
  ]);
  $write($contract + [
    'action' => 'order', 'vendor_id' => $vendor, 'ordered_on' => '2026-04-01',
    'years' => json_encode([['year' => '2026', 'amount' => '1000000', 'item' => DEMO_WEEDING_ITEM]], JSON_THROW_ON_ERROR),
  ]);
  $write($contract + ['action' => 'pay', 'year' => '2026', 'date' => '2026-08-31', 'amount' => '400000']);

  $state = projectState($db, $staff, 'park', $unit);
  $targets = $inspections = [];
  foreach ($state['inspections'] as $inspection) {
    if ($inspection['facility_id'] !== 1) continue;
    $targets[] = ['facility_id' => '1', 'equipment_id' => (string) $inspection['equipment_id']];
    $inspections[] = (string) $inspection['id'];
  }
  $title = 'すべり台の手すりと踏み板の補修';
  $project = projectWrite($db, $state, [
    'action' => 'create', 'service' => $title, 'targets' => json_encode($targets, JSON_THROW_ON_ERROR),
    'vendor_id' => $vendor, 'ordered_on' => '2026-04-10', 'links' => '[]',
    'years' => '[{"year":"2026","amount":"300000","item":"repair"}]',
    'orders' => json_encode([[
      'facility_id' => '1', 'management_no' => 'K-2026-001', 'title' => $title, 'priority' => 'high',
      'due_on' => '2026-06-30', 'emergency' => 'すべり台2台の使用を制限',
      'estimate' => '320000', 'quote' => '300000', 'start_on' => '2026-05-01', 'end_on' => '2026-06-30',
      'inspection_ids' => $inspections,
    ]], JSON_THROW_ON_ERROR),
  ]);
  projectWrite($db, projectState($db, $staff, 'park', $unit), [
    'action' => 'pay', 'contract_id' => (string) $project, 'year' => '2026', 'date' => '2026-05-29', 'amount' => '120000',
  ]);
  $title = '園路の舗装補修';
  projectWrite($db, projectState($db, $staff, 'park', $unit), [
    'action' => 'create', 'service' => $title, 'targets' => '[{"facility_id":"1","equipment_id":""}]',
    'vendor_id' => '', 'ordered_on' => '', 'years' => '[{"year":"2026","amount":"200000","item":"repair"}]',
    'orders' => json_encode([[
      'facility_id' => '1', 'management_no' => 'K-2026-002', 'title' => $title, 'priority' => 'normal',
      'due_on' => '2027-03-31', 'emergency' => '', 'estimate' => '200000', 'quote' => '',
      'start_on' => '', 'end_on' => '', 'inspection_ids' => [],
    ]], JSON_THROW_ON_ERROR),
  ]);
}

// 新しいデモ専用領域の公園1に、同名の遊具を2台置く。
function demoPlan(PDO $db, int $user, string $root): void
{
  $key = newKey();
  $path = attachmentPath($root, $key, false);
  $thumb = attachmentPath($root, $key, true);
  $image = imagecreatetruecolor(1000, 600);
  imagefill($image, 0, 0, 0xe3efde);
  imagefilledrectangle($image, 465, 0, 535, 600, 0xfffdf5);
  imagefilledrectangle($image, 0, 270, 1000, 330, 0xfffdf5);
  foreach ([[250,180], [750,420]] as [$x,$y]) {
    imagefilledellipse($image, $x, $y, 240, 150, 0xf9dfac);
    imagerectangle($image, $x-45, $y-25, $x+45, $y+25, 0x754b15);
  }
  if (!imagepng($image, $path)) throw new RuntimeException();
  writeAttachmentThumbnail($path, 'image/png', $thumb);
  $db->prepare("INSERT INTO attachments(facility_id,attachment_kind,target_type,created_by,created_at)
    VALUES(1,'drawing','ledger',?,?)")->execute([$user, nowJst()]);
  $id = (int)$db->lastInsertId();
  $db->prepare("INSERT INTO attachment_versions(attachment_id,revision,storage_key,original_filename,mime_type,
    size_bytes,sha256,thumbnail_sha256,created_by,created_at) VALUES(?,1,?,'遊具広場.png','image/png',?,?,?,?,?)")
    ->execute([$id, $key, filesize($path), hash_file('sha256',$path), hash_file('sha256',$thumb), $user, nowJst()]);
  $db->prepare("INSERT INTO plan_markers(attachment_id,revision,equipment_id,x,y)
    SELECT ?,1,id,CASE management_no WHEN 'E-1-0' THEN 0.25 ELSE 0.75 END,
      CASE management_no WHEN 'E-1-0' THEN 0.3 ELSE 0.7 END
    FROM equipments WHERE facility_id=1 AND management_no IN ('E-1-0','E-1-4')")->execute([$id]);
}

function demoBudgets(PDO $db, int $unit, int $user, int $scale): void
{
  $admin = $db->query("SELECT id FROM users WHERE login='demo-admin'")->fetchColumn();
  $now = nowJst();
  $db->exec("DELETE FROM feature_limits WHERE feature='budget' AND domain='park' AND department_id IS NULL");
  $db->prepare("UPDATE budget_batch_grants SET allowed=1 WHERE domain='park' AND user_id=? AND department_id=?")
    ->execute([$user, $unit]);
  $mode = $db->prepare("INSERT INTO budget_modes(domain,department_id,fiscal_year,item_code,mode,created_by,created_at)
    VALUES ('park',?,?,?,?,?,?)");
  $initial = $db->prepare("INSERT INTO budgets(domain,department_id,fiscal_year,item_code,initial_yen,created_by,created_at)
    VALUES ('park',?,?,?,?,?,?)");
  $budgets = [
    [2024, 'electricity', 180000 * $scale],
    [2025, 'electricity', 200000 * $scale],
    [2025, 'water', 0],
    [2025, 'repair', null, 'by_type'],
  ];
  if ($scale === 1) {
    $db->prepare("INSERT INTO budget_items(fiscal_year,item_code,name,active) VALUES (2026,?,'除草委託費',1)")
      ->execute([DEMO_WEEDING_ITEM]);
    $budgets[] = [2026, 'repair', 1120000];
    $budgets[] = [2026, DEMO_WEEDING_ITEM, 1250000];
  }
  foreach ($budgets as $budget) {
    [$year, $item, $amount] = $budget;
    $mode->execute([$unit, $year, $item, $budget[3] ?? 'lump_sum', $admin, $now]);
    if ($amount === null) continue;
    $initial->execute([$unit, $year, $item, $amount, $user, $now]);
    if ($year === 2025 && $item === 'electricity') {
      $db->prepare("INSERT INTO budget_revisions(budget_id,action,amount_yen,effective_date,reason,created_by,created_at)
        VALUES (?,'adjust',?,'2025-09-01','夏季の追加配分',?,?)")
        ->execute([$db->lastInsertId(), 20000 * $scale, $user, $now]);
    }
  }
}

function demoParkHistory(PDO $db, array $park, int $user, int $worker, array $masters, bool $project): void
{
  $person = 'm' . $worker;
  $catalog = inspectionCatalog($db, $park, $user);
  $name = $catalog['candidates'][$person];
  $targets = $catalog['targets'];
  // 公園全体と最後の遊具には点検を登録しない。
  $play = array_filter($targets, fn($target) => $target['group'] === 'play');
  unset($targets[0], $targets[array_key_last($play)]);
  foreach (['2025-04-10', '2025-07-10', '2025-10-10', '2026-01-10'] as $date) {
    $rows = [];
    foreach ($targets as $id => $target) {
      $repair = $date === '2026-01-10' && ($id === array_key_first($play) || ($project && isset($play[$id])));
      $rows[$id] = [
        'revision' => $target['revision'], 'minutes' => '10', 'result' => $repair ? 'repair_needed' : 'normal',
        'finding' => $repair ? ($id === array_key_first($play) ? '手すりのぐらつき' : '踏み板の亀裂') : '',
        'action' => $repair ? '使用を制限し補修を依頼' : '',
      ];
    }
    $data = validateInspection($db, $park['id'], [
      'person' => $person, 'type' => $masters['park.itype.daily'], 'inspected_on' => $date,
    ], $catalog, $rows);
    $batch = insertInspections($db, $park, $targets, $data,
      [$user, $park['department_id'], newKey()], hash('sha256', serialize($data)));
    foreach ($batch['revisions'] as $id => $revision) {
      $catalog['targets'][$id]['revision'] = $targets[$id]['revision'] = $revision;
    }
  }

  for ($i = 1; $i <= 7; $i++) {
    $values = repairValues($db, $park, true, [
      'repaired_on' => sprintf('2025-%02d-15', $i + 3), 'target_name' => '園路',
      'reason' => '舗装のひび割れ', 'content' => '段差を解消', 'amount_yen' => (string) (1500 * $i),
    ], null, $user) + ['created_by' => $user, 'created_at' => nowJst(), 'version' => 1];
    $columns = implode(',', array_keys($values));
    $slots = implode(',', array_fill(0, count($values), '?'));
    $db->prepare("INSERT INTO repairs ($columns) VALUES ($slots)")->execute(array_values($values));
  }

  for ($i = 1; $i <= 17; $i++) {
    $day = sprintf('2025-05-%02d', $i);
    writeWork($db, $user, [
      'facility_id' => $park['id'], 'facility_name' => $park['name'],
      'work_type_id' => $masters['common.work.cleaning'], 'work_type_name' => '清掃',
      'work_on' => $day, 'duration_minutes' => $i === 1 ? null : 30, 'status' => 'done', 'content' => '園路の落ち葉清掃',
    ] + workSnapshot($db, $park['id'], null, $day, [], ['user' => $user]), [$worker => $name], null, '');
  }
  audit($db, $user, 'demo.history', $park['id'], ['repairs' => 7, 'work_logs' => 17]);
}

function demoUtilities(PDO $db, array $facility, int $user): void
{
  $now = nowJst();
  $contract = $db->prepare("INSERT INTO utility_contracts(facility_id,utility_type,manager,effective_from,created_by,created_at)
    VALUES (?,?,'青空市','2023-04-01',?,?)");
  $reading = $db->prepare('INSERT INTO utility_readings(contract_id,billing_ym,reading_date,version,updated_by,updated_at)
    VALUES (?,?,?,1,?,?)');
  foreach (['electricity', 'water'] as $type) {
    $contract->execute([$facility['id'], $type, $user, $now]);
    $id = (int) $db->lastInsertId();
    for ($i = 0; $i < 36; $i++) {
      $month = sprintf('%04d-%02d', 2023 + intdiv($i + 3, 12), ($i + 3) % 12 + 1);
      $day = $month . '-15';
      $reading->execute([$id, $month, $day, $user, $now]);
      if ($month === '2025-06') continue;
      $usage = match ($month) {
        '2025-05' => 0, '2025-08' => 900,
        default => 100 + $facility['id'] % 20 + $i % 12,
      };
      $current = ['id' => $id, 'utility_type' => $type, 'billing_ym' => $month, 'reading_date' => $day, 'manager' => '青空市'];
      $values = utilityRecordInput(['usage_state' => 'measured', 'usage_amount' => (string) $usage,
        'amount_yen' => (string) ($usage * ($type === 'electricity' ? 30 : 15))]);
      insertUtilityRecord($db, $facility, $current,
        $values + utilitySnapshot(utilityHistory($db, $facility, $day), ['source' => ''], $user), $user, $now);
    }
  }
}
