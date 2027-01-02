<?php
declare(strict_types=1);

require_once __DIR__ . '/ledger-migration.php';

const MASTER_SETTING_KINDS = MASTER_CATEGORIES + [
  'person' => '点検者・作業員', 'vendor' => '委託先', 'field' => '追加項目', 'option' => '選択肢',
];
const MASTER_FIELD_TYPES = [
  'text' => '文字', 'number' => '数値', 'integer' => '整数', 'date' => '日付',
  'time' => '時刻', 'select' => '選択', 'boolean' => '真偽',
];
const SETTING_INPUT_LABELS = [
  'name' => '名称', 'active' => '利用状態', 'sort_order' => '表示順', 'department_id' => '部署',
  'parent_id' => '親地域', 'person_type' => '区分', 'can_work' => '作業員', 'can_inspect' => '点検者',
  'note' => '備考', 'target_entity' => '対象台帳', 'target_type_id' => '対象種別', 'data_type' => '型',
  'unit' => '単位', 'value_state_mode' => '値の区分', 'is_required' => '必須設定', 'options' => '初期選択肢',
  'scope_department' => '表示を変更する部署', 'hidden' => '部署での表示',
];

function settingTable(string $kind): string
{
  return match ($kind) {
    'person' => 'persons', 'vendor' => 'vendors',
    'field' => 'custom_field_definitions', 'option' => 'custom_field_options',
    default => 'master_items',
  };
}

function settingVisibility(string $kind): array
{
  return match ($kind) {
    'person' => ['person_hidden', 'person_id'],
    'vendor' => ['vendor_hidden', 'vendor_id'],
    default => ['master_hidden', 'master_id'],
  };
}

function requireMasterAdmin(PDO $db, array $user): void
{
  if (!canManageDomains($user) || !featureEnabled($db, null, 'park', 'ledger')) {
    securityLog('master_settings_denied', $user['id']);
    throw new HttpError(403, '分類・追加項目の設定を利用できません。');
  }
}

function masterSettingState(PDO $db, array $user, array $input): array
{
  requireMasterAdmin($db, $user);
  $kind = $input['kind'] ?? 'facility_type';
  $id = isset($input['id']) ? positiveId($input['id']) : null;
  $missing = new HttpError(404, '対象が見つかりません。');
  if (!isset(MASTER_SETTING_KINDS[$kind])) {
    throw $missing;
  }
  $parent = null;
  $params = [];
  $where = '';
  if (isset(MASTER_CATEGORIES[$kind])) {
    $where = 'WHERE domain = ? AND category = ?';
    $params = [masterDomain($kind), $kind];
  } elseif ($kind === 'field') {
    $where = "WHERE domain = 'park'";
  } elseif ($kind === 'option') {
    $field = positiveId($input['field_id'] ?? '');
    $query = $db->prepare("SELECT * FROM custom_field_definitions WHERE id = ? AND domain = 'park' AND data_type = 'select'");
    $query->execute([$field]);
    $parent = $query->fetch() ?: throw $missing;
    $where = 'WHERE field_id = ?';
    $params = [$field];
  }
  $table = settingTable($kind);
  $query = $db->prepare("SELECT * FROM $table $where ORDER BY sort_order, id");
  $query->execute($params);
  $rows = array_column($query->fetchAll(), null, 'id');
  $record = $id === null ? null : ($rows[$id] ?? throw $missing);
  $version = $parent['version'] ?? $record['version'] ?? null;
  $departments = $db->query('SELECT id, name FROM departments ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
  $types = [];
  if ($kind === 'field') {
    $types = array_column($db->query("SELECT id, name, category, active FROM master_items
      WHERE domain = 'park' AND category IN ('facility_type', 'equipment_type') ORDER BY sort_order, id")->fetchAll(), null, 'id');
  }
  $hidden = [];
  $scope = $record !== null && !in_array($kind, ['field', 'option'], true)
    && !($kind === 'work_type' && $record['department_id'] !== null);
  if ($scope) {
    [$visibility, $column] = settingVisibility($kind);
    $query = $db->prepare("SELECT department_id FROM $visibility WHERE $column = ? ORDER BY department_id");
    $query->execute([$id]);
    $hidden = $query->fetchAll(PDO::FETCH_COLUMN);
  }
  return compact('kind', 'id', 'parent', 'rows', 'record', 'version', 'departments', 'types', 'scope', 'hidden');
}

function settingConflict(PDO $db, int $actor, array $state, array $input): HttpError
{
  audit($db, $actor, 'master.conflict', $state['id'], [
    'kind' => $state['kind'], 'field_id' => $state['parent']['id'] ?? null,
    'expected_version' => (int) ($input['expected_version'] ?? 0), 'version' => $state['version'],
  ]);
  return new HttpError(409, '設定または影響件数が変わりました。現在の内容と入力を見比べ、変更内容を確認し直してください。',
    reason: 'VERSION_CONFLICT');
}

function settingFlag(array $input, string $key): int
{
  if (!in_array($input[$key] ?? '', ['0', '1'], true)) {
    throw new HttpError(422, SETTING_INPUT_LABELS[$key] . 'を選んでください。', $key);
  }
  return (int) $input[$key];
}

function settingReference(array $input, string $key, array $items): ?int
{
  $value = $input[$key] ?? '';
  if ($value === '') {
    return null;
  }
  if ((string) (int) $value !== $value || !isset($items[$value])) {
    throw new HttpError(422, SETTING_INPUT_LABELS[$key] . 'を確認してください。', $key);
  }
  return (int) $value;
}

function fieldDefinitionChange(PDO $db, array $state, array $input, array $values): array
{
  $old = $state['record'];
  $entity = $input['target_entity'] ?? '';
  $typeId = settingReference($input, 'target_type_id', $state['types']);
  $type = $input['data_type'] ?? '';
  $unit = textField($input, 'unit', '単位', 20, false);
  $mode = $input['value_state_mode'] ?? '';
  if (!in_array($entity, ['facility', 'equipment'], true)) {
    throw new HttpError(422, '対象台帳を選んでください。', 'target_entity');
  }
  if ($old && ($entity !== $old['target_entity'] || $typeId !== $old['target_type_id'])) {
    throw new HttpError(422, '対象を変更する場合は、新しい項目を追加してください。',
      $entity !== $old['target_entity'] ? 'target_entity' : 'target_type_id');
  }
  if ($typeId && ($state['types'][$typeId]['category'] !== $entity . '_type'
      || (!$old && !$state['types'][$typeId]['active']))) {
    throw new HttpError(422, '対象台帳に合う有効な種別を指定してください。', 'target_type_id');
  }
  if (!isset(MASTER_FIELD_TYPES[$type])) {
    throw new HttpError(422, '型を選んでください。', 'data_type');
  }
  if ($unit !== '' && !in_array($type, ['number', 'integer'], true)) {
    throw new HttpError(422, '単位を指定できるのは数値と整数です。', 'unit');
  }
  if (!in_array($mode, ['standard', 'extended'], true)) {
    throw new HttpError(422, '値の区分を選んでください。', 'value_state_mode');
  }
  if ($old) {
    $changedType = $type !== $old['data_type'];
    $changedUnit = $unit !== $old['unit'] && strtr($unit, ['㎡' => 'm²']) !== strtr($old['unit'], ['㎡' => 'm²']);
    if ($changedType || $changedUnit) {
      $used = $db->prepare('SELECT EXISTS(SELECT 1 FROM custom_field_values WHERE field_id = ?)
        OR EXISTS(SELECT 1 FROM field_value_history WHERE field_id = ?)');
      $used->execute([$old['id'], $old['id']]);
      if ($used->fetchColumn() || $old['data_type'] === 'select') {
        throw new HttpError(422, '値・履歴や選択肢がある項目は型や単位を変えられません。新しい項目を追加してください。',
          $changedType ? 'data_type' : 'unit');
      }
    }
    if ($mode === 'standard' && $old['value_state_mode'] === 'extended') {
      $query = $db->prepare("SELECT 1 FROM custom_field_values WHERE field_id = ? AND value_state IN ('unknown', 'none')");
      $query->execute([$old['id']]);
      if ($query->fetchColumn()) {
        throw new HttpError(422, '「不明」「なし」を使っているため、値の区分を縮小できません。', 'value_state_mode');
      }
    }
  }
  $options = [];
  if ($type === 'select' && ($old['data_type'] ?? '') !== 'select') {
    foreach (explode("\n", str_replace("\r\n", "\n", $input['options'] ?? '')) as $line) {
      $label = textField(['options' => $line], 'options', '選択肢', 60, false);
      if ($label !== '') {
        $options[] = $label;
      }
    }
    if (!$options || count($options) !== count(array_unique($options))) {
      throw new HttpError(422, '選択型は異なる選択肢を1件以上、1行ずつ入力してください。', 'options');
    }
  } elseif (($input['options'] ?? '') !== '') {
    throw new HttpError(422, '初期選択肢は選択型を作るときだけ指定できます。', 'options');
  }
  return [$values + [
    'target_entity' => $entity, 'target_type_id' => $typeId, 'data_type' => $type, 'unit' => $unit,
    'value_state_mode' => $mode, 'is_required' => settingFlag($input, 'is_required'),
  ], $options];
}

function validateSettingPeers(array $state, array $values): void
{
  $kind = $state['kind'];
  $old = $state['record'];
  $active = $values['is_active'] ?? $values['active'];
  $name = $values['label'] ?? $values['name'];
  $otherActive = false;
  foreach ($state['rows'] as $row) {
    if ($row['id'] === $state['id']) {
      continue;
    }
    $otherActive = $otherActive || ($row['is_active'] ?? $row['active']);
    if ($kind === 'area' && $old && !$active && $row['active'] && $row['parent_id'] === $old['id']) {
      throw new HttpError(422, '先に下位の地域を無効にしてください。', 'active');
    }
    if ($kind === 'person' || ($row['label'] ?? $row['name']) !== $name) {
      continue;
    }
    $differentScope = match ($kind) {
      'area' => $row['parent_id'] !== $values['parent_id'],
      'work_type' => $row['department_id'] && $values['department_id'] && $row['department_id'] !== $values['department_id'],
      'field' => $row['target_entity'] !== $values['target_entity'] || $row['target_type_id'] !== $values['target_type_id'],
      default => false,
    };
    if ($differentScope) {
      continue;
    }
    throw new HttpError(422, '同名の登録があります。無効なものも確認してください。', 'name', 'BUSINESS_DUPLICATE');
  }
  if (!$active && !$otherActive && in_array($kind, ['option', 'facility_type', 'management_type', 'inspection_type', 'playground_type'], true)) {
    throw new HttpError(422, '少なくとも1件を有効にしてください。', 'active');
  }
}

function masterSettingChange(PDO $db, array $state, array $input): array
{
  $kind = $state['kind'];
  $old = $state['record'];
  $field = in_array($kind, ['field', 'option'], true);
  $scope = settingReference($input, 'scope_department', $state['departments']);
  $hidden = $state['hidden'];
  if ($scope !== null) {
    if (!$state['scope']) {
      throw new HttpError(422, 'この設定では部署別の表示を変更できません。');
    }
    $hidden = array_values(array_diff($hidden, [$scope]));
    if (settingFlag($input, 'hidden')) {
      $hidden[] = $scope;
      sort($hidden);
    }
  }
  $options = [];
  if ($kind === 'equipment_type') {
    if (!$old) {
      throw new HttpError(422, '設備種別は設備設定から追加してください。');
    }
    $values = [];
  } else {
    $name = textField($input, 'name', '名称', $field ? 60 : 100);
    $order = $input['sort_order'] ?? '';
    if ((int) $order < 0 || (string) (int) $order !== $order) {
      throw new HttpError(422, '表示順は0以上の整数で指定してください。', 'sort_order');
    }
    $active = settingFlag($input, 'active');
    if (!$old && !$active) {
      throw new HttpError(422, '新規登録は有効にしてください。');
    }
    $values = [
      ($field ? 'label' : 'name') => $name, 'sort_order' => (int) $order, ($field ? 'is_active' : 'active') => $active,
    ];
    if ($kind === 'field') {
      [$values, $options] = fieldDefinitionChange($db, $state, $input, $values);
    }
    if (in_array($kind, ['work_type', 'person'], true)) {
      $department = settingReference($input, 'department_id', $state['departments']);
      if ($kind === 'work_type' && $old && $old['department_id'] !== $department) {
        throw new HttpError(422, '利用範囲を変える場合は新しい作業種別を追加してください。', 'department_id');
      }
      $values['department_id'] = $department;
    } elseif (($input['department_id'] ?? '') !== '') {
      throw new HttpError(422, '部署独自の分類を追加できるのは作業種別だけです。');
    }
    if ($kind === 'person') {
      $values['kind'] = $input['person_type'] ?? '';
      if (!in_array($values['kind'], ['internal', 'external'], true)) {
        throw new HttpError(422, '内部職員か外部作業者を選んでください。', 'person_type');
      }
      $values['can_work'] = settingFlag($input, 'can_work');
      $values['can_inspect'] = settingFlag($input, 'can_inspect');
      if (!$values['can_work'] && !$values['can_inspect']) {
        throw new HttpError(422, '点検者・作業員のいずれかを「はい」にしてください。', 'can_inspect');
      }
      $values['note'] = textField($input, 'note', '備考', 100, false);
    }
    if ($kind === 'area') {
      $parent = settingReference($input, 'parent_id', $state['rows']);
      if ($old && $parent !== $old['parent_id']) {
        throw new HttpError(422, '親地域を変える場合は新しい地域を追加してください。', 'parent_id');
      }
      $values['parent_id'] = $parent;
      for ($depth = 1; $parent !== null; ++$depth) {
        $item = $state['rows'][$parent] ?? null;
        if ($depth >= 3 || !$item || ($active && !$item['active'])) {
          throw new HttpError(422, '地域は有効な親の下に3階層まで登録できます。', 'parent_id');
        }
        $parent = $item['parent_id'];
      }
    }
    validateSettingPeers($state, $values);
    if ($kind === 'work_type' && $old && $old['active']) {
      // 他部署だけで使える種別は代替候補にならない。無効化と部署別非表示を同時に判定する。
      foreach ($state['departments'] as $unit => $label) {
        if (($active && !in_array($unit, $hidden, true)) || !featureEnabled($db, $unit, 'park', 'work_log')) continue;
        $available = masterCandidates($db, 'work_type', $unit);
        if (count($available) === 1 && isset($available[$old['id']])) {
          throw new HttpError(422, "{$label}で使える作業種別を1件以上残してください。", $active ? 'hidden' : 'active');
        }
      }
    }
  }
  if ($old && $hidden === $state['hidden'] && !array_diff_assoc($values, $old)) {
    throw new HttpError(422, '変更する項目を指定してください。');
  }
  return compact('values', 'options', 'hidden');
}

// 管理資格で業務の件数を開示しない。所管集合も照合し、同数の別部署への切替を検出する。
function settingImpact(PDO $db, int $actor, array $state, array $change, bool $countLedger = true): array
{
  $kind = $state['kind'];
  $id = $state['id'];
  $impact = [];
  if ($id && in_array($kind, ['facility_type', 'equipment_type'], true)) {
    $query = $db->prepare("SELECT count(*) FROM custom_field_definitions WHERE domain='park' AND target_type_id = ?");
    $query->execute([$id]);
    $impact['関連する追加項目'] = $query->fetchColumn();
  }
  $inspection = in_array($kind, ['inspection_type', 'person'], true);
  $field = $state['parent'] ?? $change['values'] ?? [];
  $equipment = in_array($kind, ['equipment_type', 'playground_type'], true)
    || ($field['target_entity'] ?? null) === 'equipment';
  $feature = match ($kind) {
    'work_type' => 'work_log',
    default => $inspection ? 'inspection' : ($equipment ? 'equipment' : 'ledger'),
  };
  $departments = array_keys(domainAccess($db, $actor, 'park', $feature));
  $scopes = [];
  if ($departments) $scopes['park'] = $departments;
  if (in_array($kind, ['area', 'management_type'], true)) {
    $facilities = array_keys(domainAccess($db, $actor, 'facility'));
    if ($facilities) $scopes['facility'] = $facilities;
  }
  $workUnits = [];
  if ($id && in_array($kind, ['work_type', 'person'], true)) {
    $workUnits = array_keys(domainAccess($db, $actor, 'park', 'work_log'));
    if ($workUnits) $impact['作業実績'] = workMasterImpact($db, $workUnits, $kind, $id);
  }
  if (!$scopes) return [$impact, $workUnits];
  $clauses = [];
  foreach ($scopes as $domain => $allowed) {
    $slots = implode(',', array_fill(0, count($allowed), '?'));
    $clauses[] = "(f.domain='$domain' AND f.department_id IN ($slots))";
  }
  $scope = '(' . implode(' OR ', $clauses) . ')';
  $departments = array_merge(...array_values($scopes));
  $count = static function (string $sql, array $params) use ($db): int {
    $query = $db->prepare("SELECT count(*) FROM $sql");
    $query->execute($params);
    return $query->fetchColumn();
  };
  if ($kind === 'field' || $kind === 'option') {
    $from = $equipment ? 'equipments e JOIN facilities f ON f.id=e.facility_id' : 'facilities f';
    $link = $equipment ? 'equipment_id=e.id' : 'facility_id=f.id';
    $alias = $equipment ? 'e' : 'f';
    $target = $field['target_type_id'];
    $type = $target ? " AND $alias.type_master_id = ?" : '';
    $params = $target ? [...$departments, $target] : $departments;
    if ($kind === 'field') {
      // 必須化して是正できるのは現役の台帳だけ。保存済みの値と履歴は撤去済みも含める。
      $editable = $equipment ? " AND e.status='active'" : " AND f.status<>'retired'";
      $impact['対象台帳'] = $count("$from WHERE $scope$type$editable", $params);
      $impact['うち未入力'] = $count("$from WHERE $scope$type$editable
        AND NOT EXISTS (SELECT 1 FROM custom_field_values WHERE $link AND field_id=?)", [...$params, $id]);
    }
    if ($id) {
      $key = $kind === 'option' ? 'option_id' : 'field_id';
      $impact['保存済みの値'] = $count("$from JOIN custom_field_values v ON v.$link WHERE $scope AND v.$key=?", [...$departments, $id]);
      $impact['値の履歴'] = $count("$from JOIN field_value_history h ON h.$link WHERE $scope AND h.$key=?", [...$departments, $id]);
    }
  } elseif ($id && $inspection) {
    $key = $kind === 'person' ? 'inspector_person_id' : 'inspection_type_id';
    $units = array_intersect($departments, array_keys(domainAccess($db, $actor, 'park', 'equipment')));
    $targets = 'i.equipment_id IS NULL';
    if ($units) {
      $places = implode(',', array_fill(0, count($units), '?'));
      $targets .= " OR f.department_id IN ($places)";
    }
    $impact['点検実績'] = $count("inspections i JOIN facilities f ON f.id=i.facility_id
      WHERE $scope AND i.record_status='active' AND i.$key=? AND ($targets)", [...$departments, $id, ...$units]);
  } elseif ($id && $kind === 'playground_type') {
    $impact['登録済み設備'] = $count("equipments e JOIN facilities f ON f.id=e.facility_id
      WHERE $scope AND e.playground_type_id=?", [...$departments, $id]);
  } elseif ($id && in_array($kind, ['facility_type', 'equipment_type', 'area', 'management_type'], true)) {
    [$key, $historyKey] = match ($kind) {
      'area' => ['area_master_id', 'area_id'],
      'management_type' => ['management_category_id', 'management_id'],
      default => ['type_master_id', 'type_id'],
    };
    $from = $equipment ? 'equipments e JOIN facilities f ON f.id=e.facility_id' : 'facilities f';
    $link = $equipment ? 'equipment_id=e.id' : 'facility_id=f.id';
    $alias = $equipment ? 'e' : 'f';
    if ($countLedger) {
      $impact['登録済み台帳'] = $count("$from WHERE $scope AND $alias.$key=?", [...$departments, $id]);
    }
    $impact['分類履歴'] = $count("$from JOIN classification_history h ON h.$link WHERE $scope AND h.$historyKey=?", [...$departments, $id]);
    if ($equipment) {
      $units = array_intersect($departments, array_keys(inspectionAccess($db, $actor)));
      if ($units) {
        $places = implode(',', array_fill(0, count($units), '?'));
        $impact['点検実績'] = $count("inspections i JOIN facilities f ON f.id=i.facility_id
          WHERE f.domain='park' AND f.department_id IN ($places) AND i.type_id_at_event=? AND i.record_status='active'",
          [...$units, $id]);
      }
    }
  }
  return [$impact, isset($scopes['facility']) ? $scopes : $departments];
}

function saveMasterSetting(PDO $db, int $actor, array $state, array $change): void
{
  $kind = $state['kind'];
  $id = $state['id'];
  $table = settingTable($kind);
  $values = $change['values'];
  // テーブル名と列名にはサーバーで組み立てた固定の識別子だけを使う。
  if ($id === null) {
    if (isset(MASTER_CATEGORIES[$kind])) {
      $domain = masterDomain($kind);
      $values += ['category' => $kind, 'domain' => $domain, 'template_key' => $domain . '.local.' . newKey()];
    } elseif ($kind === 'field') {
      $values += ['template_key' => 'park.local.' . newKey()];
    } elseif ($kind === 'option') {
      $values['field_id'] = $state['parent']['id'];
    }
    $columns = implode(',', array_keys($values));
    $slots = implode(',', array_fill(0, count($values), '?'));
    $db->prepare("INSERT INTO $table ($columns) VALUES ($slots)")->execute(array_values($values));
    $id = (int) $db->lastInsertId();
  } else {
    $sets = array_map(static fn(string $key): string => "$key = ?", array_keys($values));
    if ($kind !== 'option') {
      $sets[] = 'version = version + 1';
    }
    $db->prepare("UPDATE $table SET " . implode(', ', $sets) . ' WHERE id = ?')->execute([...array_values($values), $id]);
  }
  if ($kind === 'option') {
    $db->prepare('UPDATE custom_field_definitions SET version = version + 1 WHERE id = ?')->execute([$state['parent']['id']]);
  }
  foreach ($change['options'] as $order => $label) {
    $db->prepare('INSERT INTO custom_field_options(field_id, label, sort_order) VALUES (?, ?, ?)')->execute([$id, $label, $order]);
  }
  if ($state['hidden'] !== $change['hidden']) {
    [$visibility, $column] = settingVisibility($kind);
    foreach (array_diff($state['hidden'], $change['hidden']) as $department) {
      $db->prepare("DELETE FROM $visibility WHERE $column = ? AND department_id = ?")->execute([$id, $department]);
    }
    foreach (array_diff($change['hidden'], $state['hidden']) as $department) {
      $db->prepare("INSERT INTO $visibility ($column, department_id) VALUES (?, ?)")->execute([$id, $department]);
    }
  }
  // 人物・委託先の名称や備考を監査に複製しない。
  $exclude = in_array($kind, ['person', 'vendor'], true) ? ['name' => true, 'note' => true] : [];
  audit($db, $actor, 'master.save', $id, [
    'kind' => $kind, 'field_id' => $state['parent']['id'] ?? null, 'version' => ($state['version'] ?? 0) + 1,
    'before' => array_diff_key($state['record'] ?? [], $exclude), 'after' => array_diff_key($values, $exclude),
    'previous_hidden' => $state['hidden'], 'hidden' => $change['hidden'], 'options' => $change['options'],
  ]);
}

function processMasterSettings(PDO $db, bool $post, array $user, array &$view): void
{
  if (!$post) {
    $view['migrationAvailable'] = (bool) migrationScopes($db, $user);
    $view['masterState'] = masterSettingState($db, $user, $_GET);
    $view['masterSaved'] = !empty($_SESSION['masterSaved']);
    unset($_SESSION['masterSaved']);
    return;
  }
  $action = $_POST['action'] ?? '';
  if (!in_array($action, ['preview', 'revise', 'apply'], true) || ($action === 'preview' && !isset($_POST['kind']))) {
    throw new HttpError(400, '操作を確認してください。');
  }
  $preview = $action === 'preview' ? null : ($_SESSION['master_preview'] ?? null);
  $valid = $preview && $preview['actor'] === $user['id'] && hash_equals($preview['nonce'], $_POST['nonce'] ?? '');
  $input = $view['input'] = $valid ? $preview['input'] : array_intersect_key($_POST, SETTING_INPUT_LABELS
    + array_flip(['id', 'field_id', 'kind', 'expected_version']));
  $process = function () use ($db, &$view, $input, $action, $valid, $preview) {
    $user = currentUser($db);
    $state = $view['masterState'] = masterSettingState($db, $user, $input);
    if ($action !== 'preview' && !$valid) {
      throw new HttpError(409, 'この確認は無効です。保存状況を確認してから、変更内容を確認し直してください。', reason: 'VERSION_CONFLICT');
    }
    if ($state['version'] !== null && ($input['expected_version'] ?? '') !== (string) $state['version']) {
      if ($action === 'preview') return null;
      return settingConflict($db, $user['id'], $state, $input);
    }
    $change = masterSettingChange($db, $state, $input);
    [$impact, $departments] = settingImpact($db, $user['id'], $state, $change);
    $snapshot = compact('input', 'change', 'impact', 'departments') + [
      'actor' => $user['id'], 'reference' => hash('sha256', serialize([
        $state['record'], $state['parent'], $state['departments'], $state['types'], $state['hidden'],
        $state['kind'] === 'area' ? $state['rows'] : [],
      ])),
    ];
    if ($action === 'preview') {
      return $snapshot + ['nonce' => newKey()];
    }
    if (array_diff_key($preview, ['nonce' => true]) !== $snapshot) {
      return settingConflict($db, $user['id'], $state, $input);
    }
    if ($action === 'apply') {
      saveMasterSetting($db, $user['id'], $state, $change);
    }
    return null;
  };
  if ($action === 'preview') {
    $result = readSnapshot($db, $process);
    if ($result === null) {
      throw transaction($db, function () use ($db, &$view, $input) {
        $actor = currentUser($db);
        $view['masterState'] = masterSettingState($db, $actor, $input);
        return settingConflict($db, $actor['id'], $view['masterState'], $input);
      });
    }
  } else {
    $result = transaction($db, $process);
  }
  if ($valid) {
    unset($_SESSION['master_preview']);
  }
  if ($result instanceof HttpError) {
    throw $result;
  }
  if ($action === 'preview') {
    $view['preview'] = $_SESSION['master_preview'] = $result;
  } elseif ($action === 'apply') {
    $_SESSION['masterSaved'] = true;
  }
}

function masterSettingsReturn(array $state): string
{
  return 'master-settings&kind=' . $state['kind'] . ($state['parent'] ? '&field_id=' . $state['parent']['id'] : '');
}

function masterSettingsRecovery(array &$view): void
{
  // CSRF 照合済みの送信内容だけを控え、失効後に設定や台帳を再照会しない。
  if (isset($_GET['migration'])) {
    $input = array_filter(array_intersect_key($_POST, array_flip(['scope', 'action', 'key', 'csv'])), 'is_string');
    if (isset($input['csv']) && mb_check_encoding($input['csv'], 'UTF-8') && !str_contains($input['csv'], "\0")) {
      $view['submittedCsv'] = normalizeParkCsv($input['csv']);
    }
    $view['input'] = array_intersect_key($input, ['scope' => true]);
    $view['submitted'] = array_intersect_key(['scope' => '送信した領域・所管ID'], $view['input']);
    if ($view['error']->status === 503 && isset($view['submittedCsv']) && strlen($input['csv']) <= 262144) {
      $view['retryPage'] = 'master-settings&migration=1';
      $view['retry'] = $input;
    } else {
      unset($view['retry'], $view['retryPage']);
    }
    return;
  }
  $preview = $_SESSION['master_preview'] ?? null;
  $valid = $preview && hash_equals($preview['nonce'], $_POST['nonce'] ?? '');
  $submitted = $valid ? $preview['input'] : $_POST;
  $view['input'] = array_intersect_key($submitted, SETTING_INPUT_LABELS);
  $view['submitted'] = array_intersect_key(SETTING_INPUT_LABELS, $submitted);
  if ($view['error']->status === 503) {
    $view['retryPage'] = 'master-settings';
    $view['retry'] = array_intersect_key($_POST, SETTING_INPUT_LABELS
      + array_flip(['kind', 'id', 'field_id', 'expected_version', 'action', 'nonce']));
  } elseif ($valid) {
    unset($_SESSION['master_preview']);
  }
}
