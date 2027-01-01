<?php
declare(strict_types=1);

function projectCatalog(PDO $db, array $s): array
{
  $scope = [$s['domain'], $s['unit']];
  $inspections = $orders = [];
  if ($s['inspection']) {
    $query = $db->prepare("SELECT i.id,i.equipment_id,i.facility_id,i.inspected_on AS date,i.finding,i.result_code,i.version
      FROM facilities f JOIN inspections i ON i.facility_id=f.id WHERE f.domain=? AND f.department_id=?
      AND i.record_status='active' AND (i.finding<>'' OR i.result_code<>'normal') ORDER BY i.inspected_on DESC,i.id DESC");
    $query->execute($scope);
    foreach ($query as $row) {
      if ($row['equipment_id'] !== null && ($s['equipment'][$row['equipment_id']]['facility_id'] ?? null) !== $row['facility_id']) continue;
      if ($row['finding'] === '') $row['finding'] = INSPECTION_RESULTS[$row['result_code']];
      unset($row['result_code']);
      $inspections[$row['id']] = $row;
    }
  }
  if ($s['contracts']) {
    // 契約は全対象の現在所属を照合済み。取消済み修繕も関連を保持し、新規作成に戻さない。
    $query = $db->prepare('SELECT o.*,r.id AS repair_id,r.version AS repair_version,r.equipment_id AS repair_equipment,
      r.record_status AS repair_status FROM contracts c
      JOIN work_orders o ON o.contract_id=c.id LEFT JOIN repairs r ON r.work_order_id=o.id
      WHERE c.domain=? AND c.department_id=? ORDER BY o.id');
    $query->execute($scope);
    foreach ($query as $row) {
      if (!isset($s['contracts'][$row['contract_id']])) continue;
      $row['repair_visible'] = $s['repair'] && $row['repair_id'] !== null
        && ($row['repair_equipment'] === null || isset($s['equipment'][$row['repair_equipment']]));
      $row['estimate'] = (string) $row['estimate'];
      $row['quote'] = (string) $row['quote'];
      $orders[$row['id']] = $row + ['inspection_ids' => [], 'equipment_ids' => [], 'inspection_unavailable' => false];
    }
    foreach (['equipment', 'inspection'] as $type) {
      $table = $type === 'equipment' ? 'work_order_equipment' : 'work_order_inspections';
      $query = $db->prepare("SELECT o.id,t.{$type}_id AS target FROM contracts c JOIN work_orders o ON o.contract_id=c.id
        JOIN {$table} t ON t.work_order_id=o.id WHERE c.domain=? AND c.department_id=? ORDER BY o.id,target");
      $query->execute($scope);
      foreach ($query as $row) {
        $id = $row['id'];
        if (!isset($orders[$id])) continue;
        if ($type === 'inspection' && !isset($inspections[$row['target']])) {
          $orders[$id]['inspection_unavailable'] = true;
          continue;
        }
        $orders[$id][$type . '_ids'][] = $row['target'];
      }
    }
  }
  $repairs = $s['repair'] && $s['staff'] ? projectRepairCandidates($db, $s) : [];
  return compact('orders', 'inspections', 'repairs');
}

function projectCheckTargets(array $s, array $order): void
{
  $facility = $order['facility_id'];
  if ($order['inspection_unavailable']) throw new HttpError(422, '関連する点検指摘の有効状態と利用設定を確認してください。');
  $equipment = array_fill_keys($order['equipment_ids'], true);
  foreach ($equipment as $id => $_) {
    if (($s['equipment'][$id]['facility_id'] ?? null) !== $facility) throw new HttpError(404, '対象が見つかりません。');
  }
  foreach ($order['inspection_ids'] as $id) {
    $inspection = $s['inspections'][$id] ?? throw new HttpError(404, '対象が見つかりません。');
    if ($inspection['facility_id'] !== $facility || ($inspection['equipment_id'] !== null && !isset($equipment[$inspection['equipment_id']]))) {
      throw new HttpError(422, '案件の施設・設備に対応する点検指摘を選んでください。', 'orders');
    }
  }
}

function projectHistory(PDO $db, array $s, int $contract, string $action, string $description): void
{
  contractExecute($db, 'INSERT INTO contract_history(contract_id,user_id,at,action,description) VALUES (?,?,?,?,?)',
    [$contract, $s['user'], nowJst(), $action, $description]);
}

function projectCreateOrders(PDO $db, array $s, int $contract, string $json): void
{
  // 検証済みの契約対象を施設ごとに束ね、施設の欠落・重複を許さない。
  $query = $db->prepare('SELECT facility_id,equipment_id FROM contract_targets WHERE contract_id=?');
  $query->execute([$contract]);
  $targets = [];
  foreach ($query as $target) {
    $facility = $target['facility_id'];
    $targets[$facility] ??= [];
    if ($target['equipment_id'] !== null) $targets[$facility][] = $target['equipment_id'];
  }
  $rows = json_decode($json, false, 4);
  if (!is_array($rows) || count($rows) !== count($targets)) throw new HttpError(422, '施設ごとに案件を1件登録してください。', 'orders');
  $fields = ['facility_id','management_no','title','priority','due_on','emergency','estimate','quote','start_on','end_on'];
  $number = $db->prepare('SELECT 1 FROM work_orders o JOIN contracts c ON c.id=o.contract_id
    WHERE o.management_no=? AND c.domain=? AND c.department_id=?');
  foreach ($rows as $index => $object) {
    $row = (array) $object;
    $ids = $row['inspection_ids'] ?? null;
    unset($row['inspection_ids']);
    if (!is_object($object) || !is_array($ids) || count($fields) !== count($row) || array_diff($fields, array_keys($row))) {
      throw new HttpError(422, '案件の入力項目を確認してください。', 'orders');
    }
    foreach ($row as $value) {
      if (!is_string($value)) throw new HttpError(422, '案件の入力値を確認してください。', 'orders');
    }
    $facility = positiveId($row['facility_id']);
    $equipment = $targets[$facility] ?? throw new HttpError(422, '案件の対象施設と重複を確認してください。', 'orders');
    unset($targets[$facility]);
    $inspections = [];
    foreach ($ids as $id) {
      if (!is_string($id) || isset($inspections[$id])) throw new HttpError(422, '点検指摘と重複を確認してください。', 'orders');
      $inspections[$id] = positiveId($id);
    }
    projectCheckTargets($s, ['facility_id' => $facility, 'equipment_ids' => $equipment, 'inspection_ids' => $inspections, 'inspection_unavailable' => false]);
    try {
      $no = textField($row, 'management_no', '管理番号', 50);
      $title = textField($row, 'title', '件名');
      $due = equipmentDate($row, 'due_on', '対応期限') ?? '';
      $start = equipmentDate($row, 'start_on', '工期開始日') ?? '';
      $end = equipmentDate($row, 'end_on', '工期終了日') ?? '';
      $emergency = mb_trim($row['emergency']) === '' ? '' : repairText($row, 'emergency', '応急措置', 500);
    } catch (HttpError $error) {
      throw new HttpError($error->status, ($index + 1) . '件目：' . $error->getMessage(), "orders.$index.{$error->field}", $error->reason);
    }
    $number->execute([$no, $s['domain'], $s['unit']]);
    if ($number->fetchColumn()) throw new HttpError(422, 'この所管で使用済みの管理番号です。', "orders.$index.management_no");
    if (!in_array($row['priority'], ['high','normal','low'], true)) throw new HttpError(422, '優先度を選んでください。', "orders.$index.priority");
    if ($end !== '' && $end < $start) throw new HttpError(422, '工期の終了日は開始日以降にしてください。', "orders.$index.end_on");
    $estimate = $row['estimate'] === '' ? null : contractAmount($row['estimate'], "orders.$index.estimate");
    $quote = $row['quote'] === '' ? null : contractAmount($row['quote'], "orders.$index.quote");
    contractExecute($db, 'INSERT INTO work_orders(contract_id,facility_id,management_no,title,priority,due_on,emergency,estimate,quote,start_on,end_on)
      VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$contract, $facility, $no, $title, $row['priority'], $due, $emergency, $estimate, $quote, $start, $end]);
    $order = (int) $db->lastInsertId();
    foreach ($equipment as $id) contractExecute($db, 'INSERT INTO work_order_equipment(work_order_id,equipment_id) VALUES (?,?)', [$order, $id]);
    foreach ($inspections as $id) contractExecute($db, 'INSERT INTO work_order_inspections(work_order_id,inspection_id) VALUES (?,?)', [$order, $id]);
    projectHistory($db, $s, $contract, '案件登録', "{$no}：{$title}");
  }
}

function projectComplete(PDO $db, array $s, array $record, array $input): void
{
  $id = positiveId($input['order_id'] ?? '');
  $order = $s['orders'][$id] ?? throw new HttpError(404, '対象が見つかりません。');
  if ($order['contract_id'] !== $record['id']) throw new HttpError(404, '対象が見つかりません。');
  $revise = $input['action'] === 'revise';
  if ($revise ? $order['status'] !== 'completed' : ($record['status'] !== 'ordered' || $order['status'] !== 'open')) {
    throw new HttpError(422, '契約と案件の完了状態を確認してください。');
  }
  if (!$s['repair']) throw new HttpError(403, '完了には修繕機能が必要です。');
  projectCheckTargets($s, $order);
  $date = contractDate($input, 'completed_on', '完了日');
  if ($date < $record['ordered_on'] || ($record['status'] === 'cancelled' && $date > $record['last_change_on'])) {
    throw new HttpError(422, '完了日は発注日以降、中止した場合は中止日までにしてください。', 'completed_on');
  }
  $content = repairText($input, 'content', '作業内容', 1000);
  $reason = $revise ? repairText($input, 'reason', '理由', 1000) : '';
  projectCompleteRepair($db, $s, $order, $date, $content, $reason);
  contractExecute($db, "UPDATE work_orders SET completed_on=?,content=?,status='completed',version=version+1 WHERE id=? AND version=?",
    [$date, $content, $id, $order['version']]);
  $before = $revise ? "{$order['completed_on']} {$order['content']} → " : '';
  $suffix = $revise ? "／理由：{$reason}" : '';
  projectHistory($db, $s, $record['id'], $revise ? '完了訂正' : '案件完了', "{$order['management_no']}：{$before}{$date} {$content}{$suffix}");
}

// 親の受付・再認可・版照合と同じ取引内で契約、案件、修繕を確定する。
function projectWrite(PDO $db, array $s, array $input): int
{
  $action = $input['action'] ?? '';
  $linkFields = ['links','confirm_link','reason'];
  $fields = [
    'create' => ['orders', ...$linkFields], 'order' => $linkFields, 'link' => $linkFields,
    'complete' => ['order_id','completed_on','content'], 'revise' => ['order_id','completed_on','content','reason'],
    'change' => [], 'cancel' => [], 'pay' => [], 'correct' => [], 'void' => [],
  ];
  if (!is_string($action) || !isset($fields[$action])) throw new HttpError(422, '操作を選んでください。', 'action');
  $local = in_array($action, ['complete','revise','link'], true);
  $allowed = ['csrf','key','department_id','action','revision',...$fields[$action]];
  if ($action !== 'create') $allowed[] = 'contract_id';
  if ($action === 'create') array_push($allowed, 'service','targets','years','ordered_on','vendor_id');
  if ($action === 'order') array_push($allowed, 'years','ordered_on','vendor_id','confirm_kind');
  // 金額と支払だけの操作は独自項目がなく、共通の契約処理が全項目を検証する。
  foreach ($input as $key => $value) {
    if (!is_string($value) || ($fields[$action] && !in_array($key, $allowed, true))) throw new HttpError(422, '操作と入力項目を確認してください。');
  }
  if ($action !== 'create') {
    $id = positiveId($input['contract_id'] ?? '');
    $record = $s['contracts'][$id] ?? throw new HttpError(404, '対象が見つかりません。');
  }
  if ($local) {
    if ($action !== 'complete' && !$s['change']) throw new HttpError(403, '訂正の権限がありません。');
    contractExecute($db, "UPDATE contracts SET version=version+1 WHERE id=? AND category='project' AND version=?", [$id, $record['version']]);
    if ($action !== 'link') {
      projectComplete($db, $s, $record, $input);
      return $id;
    }
    if ($record['status'] !== 'ordered') throw new HttpError(422, '発注済みの契約を選んでください。');
  } else {
    if ($action === 'order') {
      foreach ($s['orders'] as $order) {
        if ($order['contract_id'] === $id) projectCheckTargets($s, $order);
      }
    }
    $id = contractWrite($db, $s, array_diff_key($input, array_flip($fields[$action])));
    if ($action === 'create') {
      projectCreateOrders($db, $s, $id, $input['orders'] ?? '');
      if (($input['ordered_on'] ?? '') === '') {
        if (isset($input['links']) || isset($input['confirm_link']) || isset($input['reason'])) throw new HttpError(422, '予定には修繕を関連付けできません。');
        return $id;
      }
    }
  }
  if (in_array($action, ['create','order','link'], true)) {
    projectLinkRepairs($db, $s, $id, $input);
  } elseif ($action === 'change' || $action === 'cancel') {
    projectSyncRepairs($db, $s, $id, $input['reason']);
    if ($action === 'cancel' && $record['status'] !== 'cancelled') {
      foreach ($s['orders'] as $order) {
        if ($order['contract_id'] !== $id) continue;
        if ($order['completed_on'] > $input['date']) throw new HttpError(422, '中止日は完了済み案件の完了日以降にしてください。', 'date');
        if ($order['status'] !== 'open') continue;
        contractExecute($db, "UPDATE work_orders SET status='cancelled',version=version+1 WHERE id=? AND version=?", [$order['id'], $order['version']]);
        projectHistory($db, $s, $id, '案件中止', "{$order['management_no']}：{$input['date']}／理由：{$input['reason']}");
      }
    }
    if ($action === 'cancel') projectRestoreRepairs($db, $s, $id, $input['reason']);
  }
  return $id;
}
