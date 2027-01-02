<?php
declare(strict_types=1);

function contractKind(array $targets, array $facilities): array
{
  $types = [];
  foreach ($targets as $target) {
    $facility = $facilities[$target['facility_id']];
    if ($facility['type_id'] === null) return ['unknown', '種別不明'];
    $types[$facility['type_id']] = $facility['type_name'];
  }
  return count($types) === 1 ? [(string) array_key_first($types), reset($types)] : ['mixed', '複数種別'];
}

function contractCategory(array $s): string
{
  return ($s['feature'] ?? '') === 'projects' ? 'project' : 'maintenance';
}

// 業務と所管を認可した後、台帳を一件でも閲覧できない契約は集計前に除く。
function contractVisibility(PDO $db, string $domain, int $unit, string $category): string
{
  $equipment = $domain === 'park' && featureEnabled($db, $unit, $domain, 'equipment');
  $hidden = 'p.domain<>c.domain OR p.department_id<>c.department_id' . ($equipment ? '' : ' OR t.equipment_id IS NOT NULL');
  $visible = "NOT EXISTS (SELECT 1 FROM contract_targets t JOIN facilities p ON p.id=t.facility_id
    WHERE t.contract_id=c.id AND ($hidden))";
  if ($category === 'project' && ($domain !== 'park' || !featureEnabled($db, $unit, $domain, 'inspection'))) {
    $visible .= ' AND NOT EXISTS (SELECT 1 FROM work_orders o JOIN work_order_inspections i ON i.work_order_id=o.id WHERE o.contract_id=c.id)';
  }
  return $visible;
}

// 施設で絞る前に全対象を照合する。一部だけを読める契約の金額や件数は返さない。
function contractRecords(PDO $db, array $s): array
{
  $category = contractCategory($s);
  $scope = [$s['domain'], $s['unit'], $category];
  $visible = contractVisibility($db, $s['domain'], $s['unit'], $category);
  $query = $db->prepare("SELECT c.*,t.facility_id,t.equipment_id,t.type_id,t.type_name FROM contracts c
    JOIN contract_targets t ON t.contract_id=c.id WHERE c.domain=? AND c.department_id=? AND c.category=? AND $visible ORDER BY c.id,t.rowid");
  $query->execute($scope);
  $records = [];
  $hidden = null;
  foreach ($query as $row) {
    $id = $row['id'];
    if ($hidden === $id) continue;
    $facilityId = $row['facility_id'];
    $equipmentId = $row['equipment_id'];
    $facility = $s['facilities'][$facilityId] ?? null;
    if (!$facility || ($equipmentId !== null && ($s['equipment'][$equipmentId]['facility_id'] ?? null) !== $facilityId)) {
      unset($records[$id]);
      $hidden = $id;
      continue;
    }
    $type = $row['type_id'];
    $oldType = $row['type_name'] ?? '種別不明';
    if (!isset($records[$id])) {
      unset($row['facility_id'], $row['equipment_id'], $row['type_id'], $row['type_name']);
      $records[$id] = $row + ['targets' => [], 'terms' => [], 'years' => [], 'payments' => [], 'history' => [], 'kind_changed' => []];
    }
    if ($facility['type_id'] !== $type) {
      $records[$id]['kind_changed'][$facilityId] = "#{$facilityId} {$facility['name']}：{$oldType} → " . ($facility['type_name'] ?? '種別不明');
    }
    $name = $facility['name'];
    if ($equipmentId !== null) $name .= ' / ' . $s['equipment'][$equipmentId]['name'];
    $records[$id]['targets'][] = ['facility_id' => $facilityId, 'equipment_id' => $equipmentId, 'name' => $name];
  }
  if (!$records) return [];

  // 対象・年度・支払の直積を作らず、各明細を一度だけ読む。
  $queries = [
    'terms' => 'SELECT t.contract_id,t.id,t.starts_on AS "from",t.ends_before AS until,t.method,t.vendor_id,t.provider,t.frequency,t.note
      FROM contracts c JOIN maintenance_terms t ON t.contract_id=c.id WHERE c.domain=? AND c.department_id=? AND c.category=? ORDER BY t.starts_on',
    'years' => 'SELECT y.* FROM contracts c JOIN contract_years y ON y.contract_id=c.id WHERE c.domain=? AND c.department_id=? AND c.category=? ORDER BY y.year',
    'payments' => 'SELECT p.* FROM contracts c JOIN contract_payments p ON p.contract_id=c.id WHERE c.domain=? AND c.department_id=? AND c.category=? ORDER BY p.id',
    'history' => 'SELECT h.contract_id,h.at,h.action,h.description FROM contracts c JOIN contract_history h ON h.contract_id=c.id
      WHERE c.domain=? AND c.department_id=? AND c.category=? ORDER BY h.id DESC',
  ];
  if ($category === 'project') unset($queries['terms']);
  foreach ($queries as $key => $sql) {
    $query = $db->prepare($sql);
    $query->execute($scope);
    foreach ($query as $row) {
      $id = $row['contract_id'];
      if (!isset($records[$id])) continue;
      unset($row['contract_id']);
      if ($key === 'years') {
        $records[$id]['years'][$row['year']] = [
          'planned' => $row['planned'] === null ? null : (string) $row['planned'], 'ordered' => (string) $row['ordered'],
          'paid' => '0', 'unpaid' => (string) $row['ordered'], 'item' => $row['item'], 'version' => $row['version'],
        ];
        continue;
      }
      if ($key === 'payments') {
        $row['amount'] = (string) $row['amount'];
        if ($row['status'] === 'active') {
          $year = &$records[$id]['years'][$row['year']];
          $year['paid'] = utilityAdd($year['paid'], $row['amount']);
          $year['unpaid'] = budgetDifference($year['ordered'], $year['paid']);
          unset($year);
        }
      }
      $records[$id][$key][] = $row;
    }
  }
  return $records;
}

function contractRows(array $input, string $key, array $fields): array
{
  $rows = json_decode($input[$key] ?? '', false, 4);
  if (!is_array($rows)) throw new HttpError(422, '対象と年度別内訳の形式を確認してください。', $key);
  foreach ($rows as $index => $object) {
    $row = (array) $object;
    if (!is_object($object) || count($row) !== count($fields) || array_diff($fields, array_keys($row))) {
      throw new HttpError(422, '行の入力項目を確認してください。', $key);
    }
    foreach ($row as $value) {
      if (!is_string($value)) throw new HttpError(422, '行の入力値を確認してください。', $key);
    }
    $rows[$index] = $row;
  }
  return $rows;
}

function contractTargets(array $s, array $targets): array
{
  if (!$targets) throw new HttpError(422, '対象を選んでください。', 'targets');
  $seen = [];
  foreach ($targets as $target) {
    $facility = positiveId((string) $target['facility_id']);
    $equipment = (string) $target['equipment_id'] === '' ? null : positiveId((string) $target['equipment_id']);
    if (!isset($s['facilities'][$facility]) || ($equipment !== null && ($s['equipment'][$equipment]['facility_id'] ?? null) !== $facility)) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    if ($s['facilities'][$facility]['status'] !== 'active' || ($equipment !== null && $s['equipment'][$equipment]['status'] !== 'active')) {
      throw new HttpError(422, '稼働中の対象を選んでください。', 'targets');
    }
    $key = "$facility:$equipment";
    if (isset($seen[$key])) throw new HttpError(422, '対象が重複しています。', 'targets');
    $seen[$key] = ['facility_id' => $facility, 'equipment_id' => $equipment];
  }
  return $seen;
}

function contractDate(array $input, string $key, string $label): string
{
  return equipmentDate($input, $key, $label) ?? throw new HttpError(422, "{$label}を入力してください。", $key);
}

function contractVendor(array $s, array $input): array
{
  $id = $input['vendor_id'] ?? '';
  if (!isset($s['vendors'][$id])) {
    throw new HttpError(422, contractCategory($s) === 'project' ? '発注先を選んでください。' : '委託先を選んでください。', 'vendor_id');
  }
  return [(int) $id, $s['vendors'][$id]];
}

function contractTerm(PDO $db, array $s, int $id, array $input, array $terms): string
{
  $from = contractDate($input, 'from', '開始日');
  $until = equipmentDate($input, 'until', '終了日') ?? '';
  if ($until !== '' && $until <= $from) throw new HttpError(422, '終了日は開始日より後にしてください。', 'until');
  $method = $input['method'] ?? '';
  $label = match ($method) {
    'direct' => '直営', 'outsourced' => '委託', 'community' => '地域管理',
    default => throw new HttpError(422, '管理区分を選んでください。', 'method'),
  };
  $vendor = null;
  if (($input['vendor_id'] ?? '') !== '') {
    if ($method !== 'outsourced') throw new HttpError(422, '委託以外では委託先を指定できません。', 'vendor_id');
    [$vendor, $provider] = contractVendor($s, $input);
    if (($input['provider'] ?? '') !== '' && $input['provider'] !== $provider) {
      throw new HttpError(422, '担当先と選択した委託先が一致しません。', 'provider');
    }
  } else {
    $provider = textField($input, 'provider', '担当先', 200);
  }
  $frequency = textField($input, 'frequency', '頻度', 200, false);
  $note = ($input['note'] ?? '') === '' ? '' : repairText($input, 'note', '備考', 1000);
  if ($terms) {
    $last = end($terms);
    if ($from <= $last['from']) throw new HttpError(422, '前任の開始日より後の日付を指定してください。', 'from');
    if ($last['until'] === '' || $last['until'] > $from) {
      contractExecute($db, 'UPDATE maintenance_terms SET ends_before=? WHERE contract_id=? AND id=?', [$from, $id, $last['id']]);
    }
  }
  contractExecute($db, 'INSERT INTO maintenance_terms(contract_id,starts_on,ends_before,method,vendor_id,provider,frequency,note)
    VALUES (?,?,?,?,?,?,?,?)', [$id, $from, $until, $method, $vendor, $provider, $frequency, $note]);
  return "{$from}から {$label}：{$provider}" . ($until === '' ? '' : "（{$until}の前日まで）");
}

function contractAmount(string $value, string $field): string
{
  if (!preg_match('/\A[0-9]{1,12}\z/', $value)) throw new HttpError(422, '金額は12桁以内の整数円で入力してください。', $field);
  return ltrim($value, '0') ?: '0';
}

function contractYears(array $s, array $input, bool $order): array
{
  $years = [];
  $project = contractCategory($s) === 'project';
  foreach (contractRows($input, 'years', ['year','amount','item']) as $index => $row) {
    $year = $row['year'];
    if (!preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999' || isset($years[$year])) {
      throw new HttpError(422, '対象年度の範囲と重複を確認してください。', "years.$index.year");
    }
    $item = $row['item'];
    if ($project) {
      if ($item !== 'repair') throw new HttpError(422, '工事の費目は修繕費です。', "years.$index.item");
    } elseif ($item !== '' && !isset($s['items'][$year][$item])) {
      throw new HttpError(422, '対象年度の有効な追加費目を選んでください。', "years.$index.item");
    }
    $amount = !$order && $row['amount'] === '' ? null : contractAmount($row['amount'], "years.$index.amount");
    $years[$year] = ['amount' => $amount, 'item' => $item];
  }
  if (($order || $project) && !$years) throw new HttpError(422, '年度別内訳を入力してください。', 'years');
  return $years;
}

function contractSaveYears(PDO $db, int $id, array $years, bool $order): string
{
  $total = '0';
  $details = [];
  foreach ($years as $year => $row) {
    $amount = $row['amount'];
    $ordered = $order ? $amount : '0';
    contractExecute($db, 'INSERT INTO contract_years(contract_id,year,planned,initial,ordered,item) VALUES (?,?,?,?,?,?)',
      [$id, $year, $order ? '0' : $amount, $ordered, $ordered, $row['item']]);
    if ($order) $total = utilityAdd($total, $amount);
    $details[] = "{$year}年度 " . ($amount === null ? '不明' : "{$amount}円") . ($row['item'] === '' ? '' : "（{$row['item']}）");
  }
  return ($order ? "当初総額 {$total}円：" : '予定：') . implode('、', $details);
}

function contractCreate(PDO $db, array $s, array $input): array
{
  $category = contractCategory($s);
  $project = $category === 'project';
  $service = textField($input, 'service', $project ? '工事件名' : '業務名', 200);
  $targets = contractTargets($s, contractRows($input, 'targets', ['facility_id','equipment_id']));
  [$kind, $name] = contractKind($targets, $s['facilities']);
  $date = equipmentDate($input, 'ordered_on', '契約日') ?? '';
  $order = $date !== '';
  $years = contractYears($s, $input, $order);
  if ($project && !$order && ($input['vendor_id'] ?? '') !== '') throw new HttpError(422, '発注日を入力してください。', 'ordered_on');
  if (!$project && $order && ($input['method'] ?? '') !== 'outsourced') throw new HttpError(422, '契約時は委託を選んでください。', 'method');
  [$vendorId, $vendor] = $order ? contractVendor($s, $input) : [null, ''];
  $status = $order ? 'ordered' : ($years ? 'planned' : 'direct');
  contractExecute($db, 'INSERT INTO contracts(domain,department_id,category,service,status,kind,kind_name,vendor_id,vendor,ordered_on)
    VALUES (?,?,?,?,?,?,?,?,?,?)', [$s['domain'], $s['unit'], $category, $service, $status, $kind, $name, $vendorId, $vendor, $date]);
  $id = (int) $db->lastInsertId();
  foreach ($targets as $target) {
    $facility = $target['facility_id'];
    contractExecute($db, 'INSERT INTO contract_targets(contract_id,facility_id,equipment_id,type_id,type_name) VALUES (?,?,?,?,?)',
      [$id, $facility, $target['equipment_id'], $s['facilities'][$facility]['type_id'], $s['facilities'][$facility]['type_name']]);
  }
  $description = $project ? $service : contractTerm($db, $s, $id, $input, []);
  if ($years) {
    $description .= "／{$name} " . ($order ? "{$date}契約 " : '') . contractSaveYears($db, $id, $years, $order);
  }
  return [$id, $order ? '契約登録' : '登録', $description];
}

function contractCanOrder(array $record): bool
{
  return in_array($record['status'], ['planned','direct'], true)
    && ($record['category'] === 'project' || $record['terms'][array_key_last($record['terms'])]['method'] === 'outsourced');
}

function contractOrder(PDO $db, array $s, array $record, array $input): string
{
  if (!contractCanOrder($record)) throw new HttpError(422, '未契約の案件を選んでください。維持管理では先に担当交代で委託を選んでください。');
  $targets = contractTargets($s, $record['targets']);
  [$kind, $name] = contractKind($targets, $s['facilities']);
  if ($record['kind_changed'] && ($input['confirm_kind'] ?? '') !== '1') {
    throw new HttpError(422, '予定登録時と現在の種別を確認してください。', 'confirm_kind');
  }
  [$vendorId, $vendor] = contractVendor($s, $input);
  $date = contractDate($input, 'ordered_on', '契約日');
  $years = contractYears($s, $input, true);
  $id = $record['id'];
  contractExecute($db, "UPDATE contracts SET status='ordered',ordered_on=?,vendor_id=?,vendor=?,kind=?,kind_name=? WHERE id=?",
    [$date, $vendorId, $vendor, $kind, $name, $id]);
  if ($record['kind_changed']) {
    foreach ($targets as $target) {
      $facility = $target['facility_id'];
      contractExecute($db, 'UPDATE contract_targets SET type_id=?,type_name=? WHERE contract_id=? AND facility_id=? AND equipment_id IS ?',
        [$s['facilities'][$facility]['type_id'], $s['facilities'][$facility]['type_name'], $id, $facility, $target['equipment_id']]);
    }
  }
  // 予定全体を置き換える。元の年度・金額・費目は登録履歴に残す。
  if ($record['years']) {
    $delete = $db->prepare('DELETE FROM contract_years WHERE contract_id=?');
    $delete->execute([$id]);
    if ($delete->rowCount() !== count($record['years'])) throw new RuntimeException('予定を契約に切り替えられませんでした。');
  }
  return "{$date} {$vendor}（{$record['kind_name']} → {$name}）" . implode('、', $record['kind_changed'])
    . contractSaveYears($db, $id, $years, true);
}

function contractChange(PDO $db, array $record, array $input, bool $restoreRepairs = false): string
{
  $cancel = $input['action'] === 'cancel';
  $resettle = $cancel && $record['status'] === 'cancelled' && $record['ordered_on'] !== '';
  if ($record['status'] !== 'ordered' && !($cancel && $record['status'] === 'planned') && !$resettle) {
    throw new HttpError(422, '変更・取消できる契約または予定を選んでください。');
  }
  $id = $record['id'];
  $date = contractDate($input, 'date', $resettle ? '訂正日' : ($cancel ? '取消日' : '変更日'));
  if ($date < max($record['ordered_on'], $record['last_change_on'])) {
    throw new HttpError(422, '契約日と直近の変更日以降の日付を指定してください。', 'date');
  }
  $details = [];
  if ($cancel) {
    $settled = [];
    if ($record['status'] !== 'planned') {
      foreach (contractRows($input, 'settlements', ['year', 'amount']) as $entry) {
        $year = $entry['year'];
        if (!isset($record['years'][$year]) || isset($settled[$year])) throw new HttpError(422, '精算する年度を確認してください。', 'settlements');
        $settled[$year] = contractAmount($entry['amount'], 'settlements');
      }
    } elseif (isset($input['settlements'])) {
      throw new HttpError(422, '未発注予定の中止には精算額を指定できません。');
    }
    foreach ($record['years'] as $year => $row) {
      $final = $record['status'] === 'planned' ? '0' : ($settled[$year] ?? throw new HttpError(422, "{$year}年度の精算額を入力してください。", 'settlements'));
      if (budgetCompare($final, $row['paid']) < 0 || budgetCompare($final, $row['ordered']) > 0) {
        throw new HttpError(422, "{$year}年度の精算額は執行済額以上、契約額以下で指定してください。", 'settlements');
      }
      $amount = $record['status'] === 'planned' ? $row['planned'] : budgetDifference($row['ordered'], $final);
      if ($resettle && $amount === '0') continue;
      $details[] = "{$year}年度 取消額 " . ($amount === null ? '不明' : "{$amount}円")
        . ($record['status'] !== 'planned' ? "（精算額 {$final}円）" : '');
      contractExecute($db, 'UPDATE contract_years SET planned=0,ordered=?,version=version+1 WHERE contract_id=? AND year=? AND version=?',
        [$final, $id, $year, $row['version']]);
    }
  } else {
    $year = $input['year'] ?? '';
    $row = $record['years'][$year] ?? throw new HttpError(422, '契約の対象年度を選んでください。', 'year');
    $amount = contractAmount($input['amount'] ?? '', 'amount');
    if (budgetCompare($amount, $row['paid']) < 0) throw new HttpError(422, '執行済額を下回る契約額には変更できません。', 'amount');
    $delta = budgetDifference($amount, $row['ordered']);
    if ($delta === '0') throw new HttpError(422, '変更後の契約額を入力してください。', 'amount');
    $details[] = "{$year}年度 {$row['ordered']}円 → {$amount}円（増減 {$delta}円）";
    contractExecute($db, 'UPDATE contract_years SET ordered=?,version=version+1 WHERE contract_id=? AND year=? AND version=?',
      [$amount, $id, $year, $row['version']]);
  }
  if ($resettle) {
    if (!$details && !$restoreRepairs) throw new HttpError(422, '精算額を減額してください。', 'settlements');
    // 完了日の上限となる当初の中止日は動かさない。
    return $date . ' ' . ($restoreRepairs ? '精算額0円・単独修繕へ復帰' : implode('、', $details));
  }
  contractExecute($db, 'UPDATE contracts SET status=?,last_change_on=? WHERE id=?', [$cancel ? 'cancelled' : 'ordered', $date, $id]);
  return $date . ' ' . implode('、', $details);
}

// 契約後に予算を有効にした場合も、支払を作り直さず年度ごとに対応させる。
function contractClassify(PDO $db, array $s, array $record, array $input): string
{
  $year = $input['year'] ?? '';
  $row = $record['years'][$year] ?? throw new HttpError(422, '契約の対象年度を選んでください。', 'year');
  $item = $input['item'] ?? null;
  if ($item !== '' && !isset($s['items'][$year][$item])) throw new HttpError(422, 'この年度の有効な費目を選んでください。', 'item');
  if ($item === $row['item']) throw new HttpError(422, '変更先の費目を選んでください。', 'item');
  $before = $row['item'] === '' ? '未対応' : '「' . $s['itemNames'][$year][$row['item']] . '」';
  $after = $item === '' ? '未対応' : '「' . $s['items'][$year][$item] . '」';
  contractExecute($db, 'UPDATE contract_years SET item=?,version=version+1 WHERE contract_id=? AND year=? AND version=?',
    [$item, $record['id'], $year, $row['version']]);
  return "{$year}年度 {$before} → {$after}";
}

function contractCanPay(string $status, array $year): bool
{
  return ($status === 'ordered' && $year['ordered'] === '0') || $year['unpaid'] !== '0';
}

function contractPayment(PDO $db, array $record, array $input): string
{
  if ($record['ordered_on'] === '') throw new HttpError(422, '契約決定後に支払を登録してください。');
  $id = $record['id'];
  $before = null;
  $description = '';
  if ($input['action'] !== 'pay') {
    $payment = positiveId($input['payment_id'] ?? '');
    foreach ($record['payments'] as $row) {
      if ($row['id'] === $payment) {
        $before = $row;
        break;
      }
    }
    if (!$before) throw new HttpError(404, '対象が見つかりません。');
    if ($before['status'] !== 'active') throw new HttpError(422, '取消済みの支払です。');
    $description = "{$before['year']}年度 {$before['date']} {$before['amount']}円";
    if ($input['action'] === 'void') {
      contractExecute($db, "UPDATE contract_payments SET status='cancelled',version=version+1 WHERE contract_id=? AND id=? AND version=?",
        [$id, $payment, $before['version']]);
      return "支払 #{$payment} {$description}";
    }
    $description .= ' → ';
  }
  $date = contractDate($input, 'date', '支払日');
  if ($date < $record['ordered_on']) throw new HttpError(422, '支払日は契約日以降にしてください。', 'date');
  $year = $input['year'] ?? '';
  $available = $record['years'][$year]['unpaid'] ?? throw new HttpError(422, '契約の対象年度を選んでください。', 'year');
  if ($before && (string) $before['year'] === $year) {
    $available = utilityAdd($available, $before['amount']);
  } elseif (!contractCanPay($record['status'], $record['years'][$year])) {
    throw new HttpError(422, 'この年度は支払済みです。', 'year');
  }
  $amount = contractAmount($input['amount'] ?? '', 'amount');
  if (budgetCompare($amount, $available) > 0) throw new HttpError(422, '対象年度の未払額を超えています。', 'amount');
  if ($before) {
    contractExecute($db, 'UPDATE contract_payments SET year=?,date=?,amount=?,version=version+1 WHERE contract_id=? AND id=? AND version=?',
      [$year, $date, $amount, $id, $payment, $before['version']]);
  } else {
    contractExecute($db, 'INSERT INTO contract_payments(contract_id,year,date,amount) VALUES (?,?,?,?)', [$id, $year, $date, $amount]);
    $payment = (int) $db->lastInsertId();
  }
  return "支払 #{$payment} {$description}{$year}年度 {$date} {$amount}円";
}

function contractExecute(PDO $db, string $sql, array $params): void
{
  $query = $db->prepare($sql);
  $query->execute($params);
  if ($query->rowCount() !== 1) throw new HttpError(409, '契約の版を確認してください。', reason: 'VERSION_CONFLICT');
}

// 呼び出し元の取引内で、認可・版照合を済ませたスコープだけを使う。
function contractWrite(PDO $db, array $s, array $input): int
{
  $term = ['from','until','method','provider','vendor_id','frequency','note'];
  $fields = [
    'create' => [...$term,'service','targets','years','ordered_on'], 'term' => $term,
    'order' => ['vendor_id','years','ordered_on','confirm_kind'], 'change' => ['year','amount','date','reason'],
    'cancel' => ['date','reason','settlements'], 'pay' => ['year','date','amount'],
    'correct' => ['payment_id','year','date','amount','reason'], 'void' => ['payment_id','reason'],
  ];
  $category = contractCategory($s);
  if ($category === 'project') {
    unset($fields['term']);
    $fields['create'] = ['service','targets','years','vendor_id','ordered_on'];
  } elseif ($s['budget']) {
    $fields['classify'] = ['year','item','reason'];
  }
  $action = $input['action'] ?? '';
  if (!is_string($action) || !isset($fields[$action])) throw new HttpError(422, '操作を選んでください。', 'action');
  $allowed = ['csrf','key','department_id','action','revision',...$fields[$action]];
  if ($action !== 'create') $allowed[] = 'contract_id';
  foreach ($input as $key => $value) {
    if (!is_string($value) || !in_array($key, $allowed, true)) throw new HttpError(422, '操作と入力項目を確認してください。');
  }
  $reason = '';
  if (in_array('reason', $fields[$action], true)) {
    if (!$s['change']) throw new HttpError(403, '訂正・取消の権限がありません。');
    $reason = '／理由：' . repairText($input, 'reason', '理由', 1000);
  }
  if ($action === 'create') {
    [$id, $label, $description] = contractCreate($db, $s, $input);
  } else {
    $id = positiveId($input['contract_id'] ?? '');
    $record = $s['contracts'][$id] ?? throw new HttpError(404, '対象が見つかりません。');
    if ($action === 'term') contractTargets($s, $record['targets']);
    contractExecute($db, 'UPDATE contracts SET version=version+1 WHERE id=? AND domain=? AND department_id=? AND category=? AND version=?',
      [$id, $s['domain'], $s['unit'], $category, $record['version']]);
    [$label, $description] = match ($action) {
      'term' => ['担当交代', contractTerm($db, $s, $id, $input, $record['terms'])],
      'order' => ['契約決定', contractOrder($db, $s, $record, $input)],
      'change' => ['契約変更', contractChange($db, $record, $input)],
      'classify' => ['予算費目の変更', contractClassify($db, $s, $record, $input)],
      'cancel' => [match ($record['status']) {
        'planned' => '予定中止', 'cancelled' => '精算訂正', default => '契約取消',
      }, contractChange($db, $record, $input, $category === 'project' && projectCanRestoreRepairs($s, $id))],
      'pay' => ['支払', contractPayment($db, $record, $input)],
      'correct' => ['支払訂正', contractPayment($db, $record, $input)],
      'void' => ['支払取消', contractPayment($db, $record, $input)],
    };
  }
  contractExecute($db, 'INSERT INTO contract_history(contract_id,user_id,at,action,description) VALUES (?,?,?,?,?)',
    [$id, $s['user'], nowJst(), $label, $description . $reason]);
  return $id;
}
