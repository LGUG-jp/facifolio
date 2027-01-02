<?php
declare(strict_types=1);

function equipmentTypeState(PDO $db, array $user, ?int $id): array
{
  requireEquipmentAdmin($db, $user);
  if ($id === null) {
    return ['type' => null, 'usage' => null];
  }
  $query = $db->prepare("SELECT id, name, active, sort_order, semantic_role, version FROM master_items
    WHERE domain = 'park' AND category = 'equipment_type' AND id = ?");
  $query->execute([$id]);
  $type = $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
  $usage = equipmentUsage($db, $user['id'], $id);
  $usage = $usage === null ? null : ($usage[$id] ?? ['total' => 0, 'missing' => 0, 'retired' => 0]);
  [$impact, $departments] = settingImpact($db, $user['id'], ['kind' => 'equipment_type', 'id' => $id], [], countLedger: false);
  return compact('type', 'usage', 'impact', 'departments');
}

function equipmentTypeChange(PDO $db, array $state, array $input): array
{
  $type = $state['type'];
  $errors = [];
  $reason = null;
  try {
    $name = textField($input, 'name', '設備種別名');
  } catch (HttpError $error) {
    $errors['name'] = $error->getMessage();
  }
  if (isset($name)) {
    $query = $db->prepare("SELECT 1 FROM master_items WHERE domain = 'park' AND category = 'equipment_type' AND name = ? AND id != ?");
    $query->execute([$name, $type['id'] ?? 0]);
    if ($query->fetchColumn()) {
      $errors['name'] = '同じ名前の公園設備種別があります。無効な種別も確認してください。';
      $reason = 'BUSINESS_DUPLICATE';
    }
  }
  $order = $input['sort_order'] ?? '';
  if ((int) $order < 0 || (string) (int) $order !== $order) {
    $errors['sort_order'] = '表示順は 0 以上の整数にしてください。';
  }
  $active = $input['active'] ?? '';
  if ($type !== null) {
    if (!in_array($active, ['0', '1'], true)) {
      $errors['active'] = '利用状態を確認してください。';
    } elseif ($type['active'] === 1 && $active === '0' && !$db->query("SELECT 1 FROM master_items
        WHERE domain = 'park' AND category = 'equipment_type' AND active = 1 LIMIT 1 OFFSET 1")->fetchColumn()) {
      $errors['active'] = '公園の設備種別は少なくとも 1 件を有効にしてください。';
    }
  }
  if ($errors) {
    $first = array_key_first($errors);
    throw new HttpError(422, $errors[$first], $first, $reason, fieldErrors: count($errors) > 1 ? $errors : []);
  }
  // 追加時は利用状態が固定で、修正できる欄がないため要約には含めない。
  if ($type === null && $active !== '1') {
    throw new HttpError(422, '利用状態を確認してください。', 'active');
  }
  if ($type !== null && $type['name'] === $name && $type['active'] === (int) $active && $type['sort_order'] === (int) $order) {
    throw new HttpError(422, '変更する項目を指定してください。', 'name');
  }
  return ['name' => $name, 'sort_order' => (int) $order, 'active' => (int) $active];
}

function equipmentTypeConflict(PDO $db, int $actor, int $expected, array $current): HttpError
{
  audit($db, $actor, 'equipment.type_conflict', $current['id'], [
    'expected_version' => $expected, 'version' => $current['version'],
  ]);
  return new HttpError(409, '設備種別または影響件数が変わりました。現在の値と入力を見比べ、変更内容を確認し直してください。',
    reason: 'VERSION_CONFLICT');
}

function prepareEquipmentType(PDO $db, array $input, array &$view): void
{
  $id = isset($input['type_master_id']) ? positiveId($input['type_master_id']) : null;
  $values = readSnapshot($db, function () use ($db, $input, $id, &$view) {
    $user = currentUser($db);
    $view['typeState'] = equipmentTypeState($db, $user, $id);
    $type = $view['typeState']['type'];
    if ($type !== null && ($input['expected_version'] ?? '') !== (string) $type['version']) {
      return null;
    }
    return equipmentTypeChange($db, $view['typeState'], $input);
  });
  if ($values === null) {
    throw transaction($db, function () use ($db, &$view, $input, $id) {
      $actor = currentUser($db);
      $view['typeState'] = equipmentTypeState($db, $actor, $id);
      return equipmentTypeConflict($db, $actor['id'], (int) ($input['expected_version'] ?? 0), $view['typeState']['type']);
    });
  }
  // 反映する内容と確認した影響範囲をサーバー側に保持する。他のタブでの確認は古い確認を失効させる。
  $view['preview'] = $_SESSION['equipment_type_preview'] = [
    'actor' => $view['user']['id'], 'nonce' => newKey(), 'state' => $view['typeState'], 'values' => $values,
  ];
}

function applyEquipmentType(PDO $db, array $input, array &$view): void
{
  $preview = $_SESSION['equipment_type_preview'] ?? null;
  if ($preview === null || $preview['actor'] !== $view['user']['id'] || !hash_equals($preview['nonce'], $input['nonce'] ?? '')) {
    // 別タブで確認し直した場合、送信された入力を転記用に戻すだけで、更新には使わない。
    $id = isset($input['type_master_id']) ? positiveId($input['type_master_id']) : null;
    $view['typeState'] = equipmentTypeState($db, $view['user'], $id);
    $view['input'] = array_intersect_key($input, array_flip(['name', 'sort_order', 'active']));
    throw new HttpError(409, 'この確認は無効です。設備設定で保存結果を確認してから、変更内容を確認し直してください。', reason: 'VERSION_CONFLICT');
  }
  $before = $preview['state']['type'];
  $id = $before['id'] ?? null;
  $view['input'] = array_map('strval', $preview['values']);
  if ($before !== null) {
    $view['input']['type_master_id'] = (string) $id;
    $view['input']['expected_version'] = (string) $before['version'];
  }
  $revise = $input['action'] === 'revise';
  $error = transaction($db, function () use ($db, $preview, $before, $id, $revise, &$view) {
    $user = currentUser($db);
    $state = equipmentTypeState($db, $user, $id);
    $view['typeState'] = $state;
    if ($state !== $preview['state']) {
      return equipmentTypeConflict($db, $user['id'], $before['version'], $state['type']);
    }
    if ($revise) {
      return null;
    }
    $values = equipmentTypeChange($db, $state, $view['input']);
    if ($id === null) {
      $db->prepare("INSERT INTO master_items(domain, template_key, category, name, sort_order)
        VALUES ('park', ?, 'equipment_type', ?, ?)")->execute(['park.local.' . newKey(), $values['name'], $values['sort_order']]);
      $id = (int) $db->lastInsertId();
    } else {
      $db->prepare('UPDATE master_items SET name = ?, sort_order = ?, active = ?, version = version + 1 WHERE id = ?')
        ->execute([$values['name'], $values['sort_order'], $values['active'], $id]);
    }
    audit($db, $user['id'], 'equipment.type_save', $id, [
      'domain' => 'park', 'before' => $before, 'after' => $values + ['version' => ($before['version'] ?? 0) + 1],
    ]);
    return null;
  });
  unset($_SESSION['equipment_type_preview']);
  if ($error !== null) {
    throw $error;
  }
}
