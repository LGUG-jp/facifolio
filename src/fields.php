<?php
declare(strict_types=1);

const PARK_CLASSIFICATIONS = [
  'type_master_id' => ['facility_type', '公園種別'],
  'area_master_id' => ['area', '地域'],
  'management_category_id' => ['management_type', '管理区分'],
];

// 失効時は送信された ID と値だけを転記可能にする。名称・選択肢を読み直さない。
function fieldInputLabels(array $input): array
{
  $labels = [];
  foreach (PARK_CLASSIFICATIONS as $key => [, $label]) {
    if (isset($input[$key])) {
      if ($key === 'type_master_id' && ($input['domain'] ?? '') === 'facility') $label = '施設種別';
      $labels[$key] = $key === 'type_master_id' && isset($input['mode']) ? '設備種別ID' : $label . 'ID';
    }
  }
  foreach ($input as $key => $_) {
    if (preg_match('/\A(field|state|revision|datatype)_([1-9][0-9]*)\z/', (string) $key, $match)) {
      $labels[$key] = '項目ID ' . $match[2] . ['field' => ' の値', 'state' => ' の状態', 'revision' => ' の版', 'datatype' => ' の型'][$match[1]];
    }
  }
  return $labels;
}

function parkClassifications(PDO $db, int $department, array $input, array $park = [], string $domain = 'park'): array
{
  $ids = [];
  foreach (PARK_CLASSIFICATIONS as $key => [$category, $label]) {
    $old = $park[$key] ?? null;
    $value = $input[$key] ?? (string) $old;
    if ($category === 'facility_type') $label = DOMAIN_NAMES[$domain] . '種別';
    if (!is_string($value) || ($value !== '' && $value !== (string) $old
      && !isset(masterCandidates($db, $category, $department, $domain)[$value]))) {
      throw new HttpError(422, "この部署で利用できる{$label}を選んでください。", $key);
    }
    $ids[$key] = $value === '' ? null : (int) $value;
  }
  return $ids;
}

function ledgerDefinitions(PDO $db, string $entity, string $domain = 'park'): array
{
  $query = $db->prepare("SELECT d.*, o.id AS option_id, o.label AS option_label, o.is_active AS enabled
    FROM custom_field_definitions d LEFT JOIN custom_field_options o ON o.field_id = d.id
    WHERE d.domain = ? AND d.target_entity = ? AND d.is_active = 1
    ORDER BY d.sort_order, d.id, o.sort_order, o.id");
  $query->execute([$domain, $entity]);
  $definitions = [];
  foreach ($query as $row) {
    $id = $row['id'];
    $definitions[$id] ??= $row + ['options' => []];
    if ($row['option_id'] !== null) {
      $definitions[$id]['options'][$row['option_id']] = ['label' => $row['option_label'], 'active' => $row['enabled']];
    }
  }
  return $definitions;
}

function fieldForm(PDO $db, string $entity, array $types, array $values = [], string $domain = 'park'): array
{
  $definitions = array_filter(ledgerDefinitions($db, $entity, $domain),
    fn($d) => $d['target_type_id'] === null || isset($types[$d['target_type_id']]));
  return compact('entity', 'types', 'definitions', 'values');
}

function ledgerChoices(PDO $db, string $domain, array $departments, int|string $department, array $park = []): array
{
  $choices = [];
  foreach (PARK_CLASSIFICATIONS as $key => [$category]) {
    $rows = isset($departments[$department]) ? masterCandidates($db, $category, (int) $department, $domain) : [];
    $choices[$key] = array_column($rows, 'name', 'id');
    if ($category === 'area') {
      foreach ($rows as $id => $row) {
        for ($parent = $row['parent_id']; $parent !== null; $parent = $rows[$parent]['parent_id']) {
          $choices[$key][$id] = $rows[$parent]['name'] . ' ／ ' . $choices[$key][$id];
        }
      }
    }
    // 既存の無効・非表示の分類は、そのまま保持できる。
    if (isset($park[$key]) && !isset($choices[$key][$park[$key]])) {
      $choices[$key][$park[$key]] = $park[$key . '_name'] . '（現在の分類・新規利用不可）';
    }
  }
  return $choices;
}

function parkFieldForm(PDO $db, array $departments, array $input, array $park = [], array $values = [], string $domain = 'park'): array
{
  $department = $park['department_id'] ?? ($input['department_id'] ?? array_key_first($departments) ?? '');
  $choices = ledgerChoices($db, $domain, $departments, $department, $park);
  return fieldForm($db, 'facility', $choices['type_master_id'], $values, $domain) + compact('choices', 'park', 'department');
}

function ledgerFields(PDO $db, array $user, array $input): array
{
  $department = positiveId($input['department_id'] ?? '');
  $access = domainAccess($db, $user['id'], 'park', isset($input['equipment_id']) ? 'equipment' : 'ledger');
  $park = editablePark($db, $access, $department, positiveId($input['id'] ?? ''));
  if (isset($input['equipment_id'])) {
    $query = $db->prepare("SELECT e.*, m.name AS type_name FROM equipments e JOIN master_items m ON m.id = e.type_master_id
      WHERE e.facility_id = ? AND e.id = ? AND m.domain = 'park' AND m.category = 'equipment_type'");
    $query->execute([$park['id'], positiveId($input['equipment_id'])]);
    $row = $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
    $entity = 'equipment';
  } else {
    $row = $park;
    $entity = 'facility';
  }
  $query = $db->prepare("SELECT field_id, value_state, value_raw, option_id FROM custom_field_values WHERE {$entity}_id = ?");
  $query->execute([$row['id']]);
  $values = array_column($query->fetchAll(), null, 'field_id');
  $form = $entity === 'equipment' ? fieldForm($db, $entity, [$row['type_master_id'] => $row['type_name']], $values)
    : parkFieldForm($db, $access, $input, $park, $values);
  return $form + compact('row', 'park');
}

function validateField(array $input, array $definition, ?array $old, bool $allowMissing): ?array
{
  $id = $definition['id'];
  $key = "field_$id";
  $label = $definition['label'];
  $state = $input["state_$id"] ?? 'entered';
  $raw = textField($input, $key, $label, 500, false);
  if ($state !== 'entered' && $raw !== '') {
    throw new HttpError(422, "{$label}の値と状態を同時に指定できません。値を空にしてください。", $key);
  }
  if ($state === 'clear' || ($state === 'entered' && $raw === '')) {
    if ($definition['is_required'] && (!$allowMissing || $old || $state === 'clear')) {
      throw new HttpError(422, "{$label}は必須です。", $key);
    }
    if ($old && $state !== 'clear') {
      throw new HttpError(422, "{$label}を空にするには「消去」を選択してください。", $key);
    }
    return null;
  }
  $option = null;
  if ($state !== 'entered') {
    if ($definition['value_state_mode'] !== 'extended' || !in_array($state, ['unknown', 'none'], true)) {
      throw new HttpError(422, "{$label}で利用できない状態です。", $key);
    }
    $raw = null;
  } else {
    $valid = match ($definition['data_type']) {
      'text' => true,
      'integer' => preg_match('/\A[+-]?[0-9]+\z/', $raw),
      'number' => preg_match('/\A[+-]?[0-9]+(?:\.[0-9]+)?\z/', $raw),
      'date' => equipmentDate([$key => $raw], $key, $label) !== null,
      'time' => preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $raw),
      'boolean' => in_array($raw, ['true', 'false'], true),
      'select' => !empty($definition['options'][$raw]['active']) || $raw === (string) ($old['option_id'] ?? ''),
    };
    if (!$valid) {
      throw new HttpError(422, "{$label}の形式または選択肢を確認してください。", $key);
    }
    if ($definition['data_type'] === 'select') {
      $option = (int) $raw;
      $raw = null;
    }
  }
  return ['field_id' => $id, 'value_state' => $state, 'value_raw' => $raw, 'option_id' => $option];
}

// 登録と変更で同じ検証を使う。未送信の既存値、旧種別の項目、無効な項目は書き換えない。
// 台帳への書込み前に呼び、設定競合だけは監査を確定してから呼出元で例外にする。
function ledgerChanges(PDO $db, int $userId, array $definitions, ?int $type, array $input, ?array $existing = null): array|HttpError
{
  // PHP の入力変数数上限で末尾が切れたフォームは、一部だけ保存しない。
  if (isset($input['fields_start']) && !isset($input['fields_end'])) {
    throw new HttpError(422, '入力項目をすべて受信できませんでした。保存していません。管理者にご連絡ください。');
  }
  $changes = [];
  $eligible = [];
  foreach ($definitions as $id => $d) {
    if ($d['target_type_id'] !== null && $d['target_type_id'] !== $type) continue;
    $eligible[$id] = true;
    $old = $existing['values'][$id] ?? null;
    $allowMissing = $existing && ($d['target_type_id'] === null || $type === $existing['row']['type_master_id']);
    if (!isset($input["field_$id"]) && !isset($input["state_$id"]) && !isset($input["revision_$id"])) {
      if ($d['is_required'] && !$allowMissing && !$old) {
        throw new HttpError(422, $d['label'] . 'は必須です。', "field_$id");
      }
      continue;
    }
    $revision = $input["revision_$id"] ?? '';
    if ($revision !== (string) $d['version'] || ($input["datatype_$id"] ?? $d['data_type']) !== $d['data_type']) {
      audit($db, $userId, 'fields.definition_conflict', $id, [
        'field_id' => $id, 'entity' => $d['target_entity'],
        'expected_version' => preg_match('/\A[0-9]+\z/', $revision) ? (int) $revision : null,
        'version' => $d['version'],
      ]);
      return new HttpError(409, '項目の設定が変わりました。入力内容と新しい設定を確認してください。', "field_$id", reason: 'VERSION_CONFLICT');
    }
    $new = validateField($input, $d, $old, $allowMissing);
    if ($new !== $old) $changes[$id] = $new;
  }
  foreach ($input as $key => $value) {
    if (!preg_match('/\A(field|state|revision|datatype)_/', (string) $key)) continue;
    if (!preg_match('/\A(field|state|revision|datatype)_([1-9][0-9]*)\z/', $key, $match)) {
      throw new HttpError(422, '項目IDを確認してください。');
    }
    if (isset($eligible[$match[2]])) continue;
    // JavaScript なしのフォームは旧種別の欄も送る。保存済みと同じものだけ読み飛ばす。
    if (isset($definitions[$match[2]])) {
      $saved = $existing['values'][$match[2]] ?? [];
      $unchanged = match ($match[1]) {
        'revision', 'datatype' => true,
        'field' => $value === ($saved['value_raw'] ?? (string) ($saved['option_id'] ?? '')),
        'state' => $value === ($saved['value_state'] ?? 'entered'),
      };
      if ($unchanged) continue;
    }
    throw new HttpError(422, '無効または種別に該当しない項目が含まれています。入力内容を確認してください。');
  }
  return $changes;
}

function writeLedgerValues(PDO $db, string $entity, int $id, array $changes): void
{
  foreach ($changes as $field => $value) {
    if ($value === null) {
      $db->prepare("DELETE FROM custom_field_values WHERE {$entity}_id = ? AND field_id = ?")->execute([$id, $field]);
    } else {
      $db->prepare("INSERT INTO custom_field_values({$entity}_id, field_id, value_state, value_raw, option_id)
        VALUES (?, ?, ?, ?, ?) ON CONFLICT(field_id, {$entity}_id) DO UPDATE SET
        value_state = excluded.value_state, value_raw = excluded.value_raw, option_id = excluded.option_id")
        ->execute([$id, $field, $value['value_state'], $value['value_raw'], $value['option_id']]);
    }
  }
}

function saveLedgerFields(PDO $db, array $input): void
{
  $error = transaction($db, function () use ($db, $input) {
    $user = currentUser($db);
    try {
      $form = ledgerFields($db, $user, $input);
    } catch (HttpError $denied) {
      if (!in_array($denied->status, [403, 404], true)) {
        throw $denied;
      }
      audit($db, $user['id'], 'fields.denied', (int) ($input['equipment_id'] ?? $input['id'] ?? 0), [
        'entity' => isset($input['equipment_id']) ? 'equipment' : 'facility',
        'department_id' => (int) ($input['department_id'] ?? 0),
      ]);
      return $denied;
    }
    $row = $form['row'];
    $entity = $form['entity'];
    $park = $form['park'];
    $scope = [$user['id'], 'fields', $park['department_id'], saveKey($input)];
    $payload = array_diff_key($input, array_flip(['csrf', 'key', 'q', 'layout', 'fields_start', 'fields_end']));
    ksort($payload);
    $hash = hash('sha256', serialize($payload));
    if (priorSave($db, $scope, $hash) !== null) return null;
    if (($row['status'] ?? '') === 'retired') {
      audit($db, $user['id'], 'fields.conflict', $row['id'], [
        'entity' => $entity, 'reason' => 'DELETED_CONFLICT',
        'expected_version' => (int) ($input['expected_version'] ?? 0), 'version' => $row['version'],
      ]);
      $message = $entity === 'equipment' ? '撤去済みの設備は変更できません。' : '廃止済みの公園は変更できません。';
      return new HttpError(409, $message, reason: 'DELETED_CONFLICT');
    }
    $version = positiveId($input['expected_version'] ?? '');
    if ($version !== $row['version']) {
      audit($db, $user['id'], 'fields.conflict', $row['id'], [
        'entity' => $entity, 'expected_version' => $version, 'version' => $row['version'],
      ]);
      return new HttpError(409, '別の職員が先に保存しました。現在の内容と入力を見比べてください。', reason: 'VERSION_CONFLICT');
    }
    if ($entity === 'equipment' && array_intersect_key($input, PARK_CLASSIFICATIONS)) {
      throw new HttpError(422, '設備の追加項目だけを指定してください。');
    }
    $classes = $entity === 'facility' ? parkClassifications($db, $park['department_id'], $input, $park) : [];
    $type = $entity === 'equipment' ? $row['type_master_id'] : $classes['type_master_id'];
    $changes = ledgerChanges($db, $user['id'], $form['definitions'], $type, $input, $form);
    if ($changes instanceof HttpError) return $changes;
    $before = array_intersect_key($row, $classes);
    if (!$changes && $classes === $before) {
      throw new HttpError(422, '変更する内容を入力してください。', unchanged: true);
    }
    if ($entity === 'facility') {
      $update = $db->prepare("UPDATE facilities SET type_master_id = ?, area_master_id = ?, management_category_id = ?, version = version + 1
        WHERE id = ? AND domain = 'park' AND department_id = ? AND version = ?");
      $update->execute([...array_values($classes), $park['id'], $park['department_id'], $version]);
    } else {
      $update = $db->prepare("UPDATE equipments SET version = version + 1 WHERE id = ? AND facility_id = ? AND version = ? AND status = 'active'");
      $update->execute([$row['id'], $park['id'], $version]);
    }
    if (!$update->rowCount()) throw new HttpError(409, '台帳の版を確認してください。', reason: 'VERSION_CONFLICT');
    writeLedgerValues($db, $entity, $row['id'], $changes);
    audit($db, $user['id'], 'fields.update', $row['id'], [
      'entity' => $entity, 'department_id' => $park['department_id'], 'facility_id' => $park['id'],
      'before' => $before + ['version' => $version], 'after' => $classes + ['version' => $version + 1],
      'field_ids' => array_keys($changes),
    ]);
    recordSave($db, $scope, $hash, $park['id']);
    return null;
  });
  if ($error !== null) throw $error;
}

// 認可済みの台帳に属する現行値は、無効・旧種別の項目も合わせて一度で取得する。
function loadLedgerDetails(PDO $db, array &$view): void
{
  $park = $view['selected'];
  $domain = $view['domain'];
  $equipment = featureEnabled($db, $park['department_id'], $domain, 'equipment');
  $query = $db->prepare("SELECT d.id, d.label, d.unit, d.data_type, d.target_type_id, d.is_active,
      v.value_state, v.value_raw, v.equipment_id, o.label AS option_label, o.is_active AS option_active
    FROM custom_field_values v JOIN custom_field_definitions d ON d.id = v.field_id
    LEFT JOIN custom_field_options o ON o.id = v.option_id AND o.field_id = d.id
    WHERE d.domain = ? AND ((d.target_entity = 'facility' AND v.facility_id = ?)
      OR (d.target_entity = 'equipment' AND v.equipment_id IN (SELECT id FROM equipments WHERE facility_id = ?)))
    ORDER BY d.sort_order, d.id");
  $query->execute([$domain, $park['id'], $equipment ? $park['id'] : null]);
  foreach ($query as $value) {
    $view['fieldValues'][$value['equipment_id'] ?? 0][] = $value;
  }
  $view['equipmentFields'] = $equipment ? array_column(ledgerDefinitions($db, 'equipment'), 'target_type_id') : [];
}

function missingLedgerFields(PDO $db, int $department, string $domain): array
{
  $query = $db->prepare("WITH targets AS (
    SELECT 'facility' AS entity, id AS park_id, NULL AS equipment_id, name, type_master_id
      FROM facilities WHERE domain = ? AND department_id = ? AND status <> 'retired'
    UNION ALL
    SELECT 'equipment', f.id, e.id, e.name, e.type_master_id
      FROM facilities f JOIN equipments e ON e.facility_id = f.id
      WHERE f.domain = 'park' AND f.department_id = ? AND e.status = 'active'
  )
  SELECT t.park_id, t.equipment_id, t.name, d.label, d.id FROM targets t JOIN custom_field_definitions d
    ON d.domain = ? AND d.target_entity = t.entity AND d.is_active = 1 AND d.is_required = 1
      AND (d.target_type_id IS NULL OR d.target_type_id = t.type_master_id)
    WHERE NOT EXISTS (SELECT 1 FROM custom_field_values v WHERE v.field_id = d.id
      AND ((t.entity = 'facility' AND v.facility_id = t.park_id) OR v.equipment_id = t.equipment_id))
    ORDER BY t.park_id, t.equipment_id, d.sort_order, d.id");
  $equipment = $domain === 'park' && featureEnabled($db, $department, $domain, 'equipment');
  $query->execute([$domain, $department, $equipment ? $department : null, $domain]);
  return $query->fetchAll();
}
