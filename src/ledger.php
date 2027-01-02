<?php
declare(strict_types=1);

const LEDGER_STATUSES = ['active' => '供用中', 'suspended' => '休止', 'retired' => '廃止'];
const LEDGER_ATTRIBUTES = [
  'management_no' => '管理番号', 'reading' => 'よみ', 'alias' => '別名', 'address' => '所在地',
  'area_sqm' => '面積（m²）', 'installed_on' => '設置日', 'status' => '状態', 'daily' => '日常管理対象', 'note' => '備考',
];
const LEDGER_CLASSES = ['area' => 'area_master_id', 'type' => 'type_master_id', 'management' => 'management_category_id'];

// 修繕実施日・検針日に有効な履歴だけを使う。履歴のない所管・種別は現行値で補わない。
function ledgerSnapshotAt(PDO $db, array $facility, string $date): array
{
  $query = $db->prepare('SELECT * FROM repair_facility_history WHERE facility_id=? AND effective_from<=?
    ORDER BY effective_from DESC LIMIT 1');
  $query->execute([$facility['id'], $date]);
  $event = $query->fetch();
  $department = $event;
  if (!$event && $facility['domain'] === 'park') {
    $query = $db->prepare('SELECT department_id,name AS department_name FROM inspection_department_history
      WHERE facility_id=? AND effective_from<=? ORDER BY effective_from DESC LIMIT 1');
    $query->execute([$facility['id'], $date]);
    $department = $query->fetch();
  }
  if (!$event) {
    $query = $db->prepare("SELECT type_id,type_name FROM classification_history WHERE facility_id=?
      AND date(recorded_at,'+9 hours')<=? ORDER BY recorded_at DESC,id DESC LIMIT 1");
    $query->execute([$facility['id'], $date]);
    $event = $query->fetch();
  }
  return [
    'facility_name' => $event['facility_name'] ?? $facility['name'],
    'department_id_at_event' => $department['department_id'] ?? null,
    'department_name_at_event' => $department['department_name'] ?? null,
    'type_id_at_event' => $event['type_id'] ?? null, 'type_name_at_event' => $event['type_name'] ?? null,
    'type_unset_at_event' => (int) ($event !== false && $event['type_id'] === null),
  ];
}

function oldestLedgerSnapshot(PDO $db, array $facility): array
{
  $first = $db->prepare('SELECT * FROM repair_facility_history WHERE facility_id=? ORDER BY effective_from LIMIT 1');
  $first->execute([$facility['id']]);
  $oldest = $first->fetch() ?: [];
  if ($facility['domain'] === 'park') {
    $first = $db->prepare('SELECT department_id,name AS department_name FROM inspection_department_history
      WHERE facility_id=? ORDER BY effective_from LIMIT 1');
    $first->execute([$facility['id']]);
    $oldest = ($first->fetch() ?: []) + $oldest;
  }
  $first = $db->prepare('SELECT type_id,type_name FROM classification_history WHERE facility_id=? ORDER BY recorded_at,id LIMIT 1');
  $first->execute([$facility['id']]);
  return ($first->fetch() ?: []) + $oldest;
}

function ledgerFilterChoices(): array
{
  return ['group' => array_keys(LEDGER_CLASSES), 'daily' => ['1'], 'show' => ['recent', 'favorite'],
    'status' => array_keys(LEDGER_STATUSES), 'judgement' => ['prohibited', 'repair_needed']];
}

// 点検履歴の type・group・status や台帳の編集値と復帰条件を混ぜない。
function ledgerFilters(array $input, string $prefix = ''): array
{
  $filters = [];
  foreach (LEDGER_CLASSES as $key => $_) {
    $id = $input[$prefix . $key] ?? '';
    if ($id === '') continue;
    // 点区切りは URL エンコードしても 1 バイト。単一 ID の旧リンクも同じ条件で扱う。
    if ($key === 'area' && str_contains($id, '.')) {
      $areas = [];
      foreach (explode('.', $id) as $value) {
        $area = positiveId($value);
        $areas[$area] = $area;
      }
      $filters[$key] = count($areas) === 1 ? reset($areas) : implode('.', $areas);
    } else {
      $filters[$key] = positiveId($id);
    }
  }
  foreach (ledgerFilterChoices() as $key => $choices) {
    $value = $input[$prefix . $key] ?? '';
    if ($value === '') continue;
    if (!in_array($value, $choices, true)) throw new HttpError(422, '台帳の絞り込み条件を確認してください。');
    $filters[$key] = $value;
  }
  return $filters;
}

function ledgerBackFilters(array $filters): array
{
  $back = [];
  foreach ($filters as $key => $value) $back['back_' . $key] = $value;
  return $back;
}

function ledgerLayout(array $input): string
{
  $layout = $input['layout'] ?? '';
  // 左ナビ・一覧の開閉、スクロール位置、閉じたグループの ID、業務分類、詳細タブ。
  // 設備タブの末尾だけに、検索語（最大32文字）のUTF-8バイト列を16進表記で保持する。
  return preg_match('/\A[01]{2}-[0-9]{1,9}(?:\.[0-9]{1,19}){0,300}(?:-(?:ledger|work|repair|utility|csv|none)(?:-(?:equipment(?:-active|-missing|-repair|-prohibited)?(?:\.(?:[a-f0-9]{2}){1,96})?|work|repair|utility|attachments))?)?\z/', $layout) ? $layout : '';
}

function ledgerSuffix(array $params): string
{
  return $params ? '&' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '';
}

function parkLedgerReturn(array $input, int $department, string $domain = 'park', string $detailAnchor = 'detail'): array
{
  $filters = ledgerFilters($input, 'back_');
  $back = ['department_id' => $department];
  if (isset($input['id'])) $back['id'] = positiveId($input['id']);
  $q = textField($input, 'q', '検索語', 100, false);
  if ($q !== '') $back['q'] = $q;
  if (ledgerLayout($input) !== '') $back['layout'] = $input['layout'];
  return [
    'back' => $back + ledgerBackFilters($filters),
    'detail' => LEDGERS[$domain] . ledgerSuffix($back + $filters) . (isset($back['id']) ? '#' . $detailAnchor : '#results'),
  ];
}

const LEDGER_SEARCH_MATCH = 'instr(f.search_name, :q) OR instr(f.search_reading, :q)
  OR instr(f.search_alias, :q) OR instr(f.search_management_no, :q)';

function searchLedgers(PDO $db, int $user, string $q): array
{
  $q = mb_trim(searchName($q));
  $empty = ['parks' => [], 'count' => 0];
  if ($q === '') return $empty;

  // 領域ごとに閲覧可能な所管を限定してから、総件数と表示対象を決める。
  $scope = [];
  $params = ['q' => $q];
  foreach (LEDGERS as $domain => $_) {
    $slots = [];
    foreach (domainAccess($db, $user, $domain) as $unit => $row) {
      $key = $domain . $unit;
      $slots[] = ":$key";
      $params[$key] = $unit;
    }
    if ($slots) $scope[] = "(f.domain = '$domain' AND f.department_id IN (" . implode(',', $slots) . '))';
  }
  if (!$scope) return $empty;

  // 所在地には正規化済みの検索列がないため、横断検索時だけ同じ変換を適用する。
  $db->createFunction('ledger_search_name', 'searchName', 1);
  $query = $db->prepare("SELECT f.id, f.domain, f.department_id, d.name AS department, f.name,
      f.management_no, f.address, f.status, c.type_name AS type_master_id_name, c.area_name AS area_master_id_name,
      count(*) OVER () AS total
    FROM facilities f JOIN departments d ON d.id = f.department_id
    LEFT JOIN park_classification c ON c.id = f.id
    WHERE (" . implode(' OR ', $scope) . ') AND (' . LEDGER_SEARCH_MATCH . " OR instr(ledger_search_name(f.address), :q))
    ORDER BY f.search_name, f.domain != 'park', f.id LIMIT 30");
  $query->execute($params);
  $parks = [];
  $count = 0;
  foreach ($query as $row) {
    $count = $row['total'];
    unset($row['total']);
    $parks[] = $row;
  }
  return ['parks' => $parks, 'count' => $count];
}

// 一覧と入力中の候補は同じ認可・検索条件を使う。個人設定を起点に権限を広げない。
function listParks(PDO $db, int $user, string $domain, int $department, string $q, array $filters, array $options,
  ?array $progress = null): array
{
  $where = ['f.domain = :domain', 'f.department_id = :department'];
  $params = ['domain' => $domain, 'department' => $department];
  if (isset($filters['judgement'])) {
    // 一覧は認可済みの集計を再利用。候補と帳票は判定指定時だけ同じ範囲を照合する。
    if ($progress === null) {
      if ($domain !== 'park' || !isset(inspectionAccess($db, $user)[$department])
        || !featureEnabled($db, $department, 'park', 'equipment')) {
        throw new HttpError(403, 'この絞り込み条件は利用できません。');
      }
      $progress = ledgerInspectionProgress($db, $department);
    }
    $ids = [];
    foreach ($progress as $id => $counts) {
      if ($counts[$filters['judgement']] > 0) $ids[] = $id;
    }
    if (!$ids) return [];
    $where[] = 'f.id IN (SELECT value FROM json_each(:ids))';
    $params['ids'] = json_encode($ids, JSON_THROW_ON_ERROR);
  }
  foreach (LEDGER_CLASSES as $key => $column) {
    if (!isset($filters[$key])) continue;
    $ids = $key === 'area' ? explode('.', (string) $filters[$key]) : [$filters[$key]];
    $slots = [];
    foreach ($ids as $index => $id) {
      if (!isset($options[$key][$id])) return [];
      $slots[] = ":$key$index";
      $params[$key . $index] = $id;
    }
    $where[] = "f.$column IN (" . implode(',', $slots) . ')';
  }
  if (isset($filters['daily'])) $where[] = 'f.daily = 1';
  if (isset($filters['status'])) {
    $where[] = 'f.status = :status';
    $params['status'] = $filters['status'];
  }
  if ($q !== '') {
    $where[] = '(' . LEDGER_SEARCH_MATCH . ')';
    $params['q'] = searchName($q);
  }
  $join = '';
  $order = "f.status != 'active', f.search_name, f.id";
  if (isset($filters['show'])) {
    $params['user'] = $user;
    $join = 'JOIN ledger_preferences p ON p.facility_id = f.id AND p.department_id = f.department_id AND p.user_id = :user';
    if ($filters['show'] === 'favorite') {
      $where[] = 'p.favorite = 1';
    } else {
      $where[] = 'p.recent_at IS NOT NULL';
      $order = 'p.recent_at DESC, f.id DESC LIMIT 10';
    }
  }
  $query = $db->prepare("SELECT f.id, f.name, f.management_no, f.address, f.status, f.daily, d.name AS department,
      f.type_master_id, f.area_master_id, f.management_category_id, c.type_name AS type_master_id_name,
      c.area_name AS area_master_id_name, c.management_name AS management_category_id_name
    FROM facilities f JOIN departments d ON d.id = f.department_id $join
    LEFT JOIN park_classification c ON c.id = f.id
    WHERE " . implode(' AND ', $where) . " ORDER BY $order");
  $query->execute($params);
  return $query->fetchAll();
}

function ledgerScene(PDO $db, string $domain, ?int $type): string
{
  if ($type === null) return $domain;
  $query = $db->prepare("SELECT template_key FROM master_items WHERE id = ? AND domain = ? AND category = 'facility_type'");
  $query->execute([$type, $domain]);
  return match ($query->fetchColumn()) {
    'park.ftype.block' => 'block',
    'park.ftype.neighborhood' => 'neighborhood',
    'park.ftype.district' => 'district',
    'park.ftype.playground' => 'playground',
    'park.ftype.green' => 'green',
    'facility.ftype.community_center' => 'community_center',
    'facility.ftype.meeting_hall' => 'meeting_hall',
    'facility.ftype.sports' => 'sports',
    'facility.ftype.office' => 'office',
    default => $domain,
  };
}

const LEDGER_DISPLAY_DEFAULTS = [
  'panes' => 3, 'density' => 'standard', 'width' => 400, 'motion' => false, 'progress' => false, 'version' => 0,
];

function validLedgerDisplay(array $values): bool
{
  return in_array($values['panes'], [2, 3], true)
    && in_array($values['density'], ['standard', 'compact'], true)
    && is_int($values['width']) && $values['width'] >= 330 && $values['width'] <= 600
    && in_array($values['motion'], [0, 1], true) && in_array($values['progress'], [0, 1], true);
}

function ledgerDisplay(PDO $db, int $user, string $domain, bool $canShowProgress): array
{
  try {
    $query = $db->prepare('SELECT panes,density,width,motion,progress,version FROM ledger_display WHERE user_id=? AND domain=?');
    $query->execute([$user, $domain]);
    $values = $query->fetch(PDO::FETCH_ASSOC);
  } catch (PDOException $error) {
    // 表示設定の移行前でも台帳の閲覧を妨げない。
    if (($error->errorInfo[1] ?? null) !== 1) throw $error;
    securityLog('ledger_display_unavailable', $user);
    return LEDGER_DISPLAY_DEFAULTS;
  }
  if (!$values) return LEDGER_DISPLAY_DEFAULTS;
  if (!validLedgerDisplay($values)) return ['version' => $values['version']] + LEDGER_DISPLAY_DEFAULTS;
  $values['motion'] = (bool) $values['motion'];
  $values['progress'] = $canShowProgress && $values['progress'];
  return $values;
}

function saveLedgerDisplay(PDO $db, array $input): void
{
  $domain = $input['domain'] ?? '';
  $department = positiveId($input['department_id'] ?? '');
  transaction($db, function () use ($db, $domain, $department, $input) {
    $user = currentUser($db)['id'];
    if (!isset(LEDGERS[$domain]) || !isset(domainAccess($db, $user, $domain)[$department])) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    $reset = ($input['reset'] ?? '') === '1';
    $values = [
      'panes' => (int) ($input['panes'] ?? ''), 'density' => $input['density'] ?? '',
      'width' => (int) ($input['width'] ?? ''), 'motion' => (int) isset($input['motion']),
      'progress' => (int) ($input['progress'] ?? 0),
    ];
    if (!$reset && (isset($input['reset']) || !validLedgerDisplay($values)
      || (string) $values['panes'] !== $input['panes'] || (string) $values['width'] !== $input['width']
      || ($input['motion'] ?? '1') !== '1' || !in_array($input['progress'] ?? '0', ['0', '1'], true))) {
      throw new HttpError(422, '台帳の表示設定を確認してください。');
    }
    if (!$reset && isset($input['progress']) && ($domain !== 'park' || !isset(inspectionAccess($db, $user)[$department])
      || !featureEnabled($db, $department, 'park', 'equipment'))) {
      throw new HttpError(403, '点検進捗を表示できません。');
    }
    $before = ledgerDisplay($db, $user, $domain, true);
    if (($input['display_version'] ?? '') !== (string) $before['version']) {
      throw new HttpError(409, '別の画面で表示設定が変更されました。再読み込みしてください。', reason: 'VERSION_CONFLICT');
    }
    if ($reset) $values = LEDGER_DISPLAY_DEFAULTS;
    elseif (!isset($input['progress'])) $values['progress'] = $before['progress'];
    $values['motion'] = (int) $values['motion'];
    $values['progress'] = (int) $values['progress'];
    $values['version'] = $before['version'] + 1;
    $db->prepare('INSERT INTO ledger_display(user_id,domain,panes,density,width,motion,progress,version)
      VALUES (:user,:domain,:panes,:density,:width,:motion,:progress,:version)
      ON CONFLICT(user_id,domain) DO UPDATE SET panes=excluded.panes,density=excluded.density,
        width=excluded.width,motion=excluded.motion,progress=excluded.progress,version=excluded.version')
      ->execute(compact('user', 'domain') + $values);
    audit($db, $user, $reset ? 'ledger.display_reset' : 'ledger.display', $user,
      ['domain' => $domain, 'before' => $before, 'after' => $values]);
  });
}

// 認可済みの選択台帳だけを対象に、専用履歴の有効な明細と同じ順で取得する。
function ledgerRecentRecords(PDO $db, array $view): array
{
  $id = $view['selected']['id'];
  $equipment = isset($view['equipmentRows']);
  $wholeOnly = $equipment ? '' : ' AND equipment_id IS NULL';
  $records = [];
  if ($view['inspectionRole']) {
    $query = $db->prepare("SELECT i.inspected_on, i.result_code, i.finding, i.action_taken, e.id, e.name
      FROM inspections i
      LEFT JOIN equipments e ON e.id=i.equipment_id AND e.facility_id=i.facility_id
      LEFT JOIN master_items m ON m.id=e.type_master_id AND m.domain='park' AND m.category='equipment_type'
      WHERE i.facility_id=? AND i.record_status='active'
        AND (i.equipment_id IS NULL OR (?=1 AND m.id IS NOT NULL))
      ORDER BY i.inspected_on DESC, i.id DESC LIMIT 3");
    $query->bindValue(1, $id, PDO::PARAM_INT);
    $query->bindValue(2, $equipment, PDO::PARAM_BOOL);
    $query->execute();
    $records['inspection'] = [];
    foreach ($query as $row) {
      $records['inspection'][] = [
        'date' => $row['inspected_on'],
        'target' => $row['id'] === null ? '公園全体' : $row['name'] . '（設備ID ' . $row['id'] . '）',
        'summary' => implode(' ／ ', array_filter([
          INSPECTION_RESULTS[$row['result_code']],
          $row['finding'] === '' ? '' : '指摘：' . mb_strimwidth($row['finding'], 0, 36, '…'),
          $row['action_taken'] === '' ? '' : '処置：' . mb_strimwidth($row['action_taken'], 0, 36, '…'),
        ], fn($text) => $text !== '')),
      ];
    }
  }
  if ($view['workRole']) {
    $query = $db->prepare("SELECT work_on, equipment_id, equipment_name, work_type_name, status, content
      FROM work_logs WHERE facility_id=? AND record_status='active' $wholeOnly
        AND (equipment_id IS NULL OR EXISTS (
          SELECT 1 FROM equipments e WHERE e.id=work_logs.equipment_id AND e.facility_id=work_logs.facility_id))
      ORDER BY work_on DESC, id DESC LIMIT 3");
    $query->execute([$id]);
    $records['work'] = [];
    foreach ($query as $row) {
      $records['work'][] = [
        'date' => $row['work_on'],
        'target' => $row['equipment_id'] === null ? '公園全体' : $row['equipment_name'] . '（設備ID ' . $row['equipment_id'] . '）',
        'summary' => mb_strimwidth($row['work_type_name'], 0, 28, '…') . ' ／ '
          . WORK_STATUSES[$row['status']] . ' ／ ' . mb_strimwidth($row['content'], 0, 48, '…'),
      ];
    }
  }
  if ($view['repairRole']) {
    $query = $db->prepare("SELECT repaired_on AS date,
        coalesce(equipment_name || '（設備ID ' || equipment_id || '） ／ ', '') || target_name AS target, content AS summary
      FROM repairs r WHERE facility_id=? AND record_status='active'" . repairEquipmentScope($equipment) . '
      ORDER BY repaired_on DESC, id DESC LIMIT 3');
    $query->execute([$id]);
    $records['repair'] = [];
    foreach ($query as $row) {
      $row['summary'] = mb_strimwidth($row['summary'], 0, 96, '…');
      $records['repair'][] = $row;
    }
  }
  return $records;
}

function ledgerFavorite(PDO $db, int $user, int $department, int $id): bool
{
  $query = $db->prepare('SELECT favorite FROM ledger_preferences WHERE user_id = ? AND department_id = ? AND facility_id = ?');
  $query->execute([$user, $department, $id]);
  return (bool) $query->fetchColumn();
}

function saveLedgerPreference(PDO $db, array $input): void
{
  $domain = $input['domain'] ?? '';
  $department = positiveId($input['department_id'] ?? '');
  $id = positiveId($input['id'] ?? '');
  $action = $input['action'] ?? '';
  $authorize = function () use ($db, $domain, $department, $id) {
    $user = currentUser($db)['id'];
    if (!isset(LEDGERS[$domain]) || !isset(domainAccess($db, $user, $domain)[$department])) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    findPark($db, $department, $id, $domain);
    return $user;
  };
  if ($action === 'recent') {
    // 認可と先頭の照合を同じ読取時点で行う。変更が必要なら書込ロック取得後に再認可する。
    $latest = readSnapshot($db, fn() => latestLedgerPreference($db, $authorize(), $department, $domain));
    if ($latest['id'] === $id) return;
  }
  transaction($db, function () use ($db, $authorize, $domain, $department, $id, $action) {
    $user = $authorize();
    $scope = [$user, $department, $id];
    if ($action === 'recent') {
      $latest = latestLedgerPreference($db, $user, $department, $domain);
      if ($latest['id'] === $id) return;
      // 同一ミリ秒の連続操作でも ID の大小にかかわらず最後に選んだ台帳を先頭にする。
      $db->prepare("INSERT INTO ledger_preferences(user_id, department_id, facility_id, recent_at)
        VALUES (?, ?, ?, max(strftime('%Y-%m-%dT%H:%M:%fZ', 'now'),
          coalesce(strftime('%Y-%m-%dT%H:%M:%fZ', ?, '+0.001 seconds'), '')))
        ON CONFLICT(user_id, department_id, facility_id) DO UPDATE SET recent_at = excluded.recent_at")
        ->execute([...$scope, $latest['recent_at']]);
    } elseif ($action === 'favorite' || $action === 'unfavorite') {
      $db->prepare('INSERT INTO ledger_preferences(user_id, department_id, facility_id, favorite) VALUES (?, ?, ?, ?)
        ON CONFLICT(user_id, department_id, facility_id) DO UPDATE SET favorite = excluded.favorite')
        ->execute([...$scope, (int) ($action === 'favorite')]);
    } else {
      throw new HttpError(422, '台帳の操作を確認してください。');
    }
  });
}

function latestLedgerPreference(PDO $db, int $user, int $department, string $domain): array
{
  $query = $db->prepare('SELECT f.id, p.recent_at FROM ledger_preferences p
    JOIN facilities f ON f.id = p.facility_id AND f.department_id = p.department_id
    WHERE p.user_id = ? AND p.department_id = ? AND f.domain = ? AND p.recent_at IS NOT NULL
    ORDER BY p.recent_at DESC, f.id DESC LIMIT 1');
  $query->execute([$user, $department, $domain]);
  return $query->fetch() ?: ['id' => null, 'recent_at' => null];
}
