<?php
declare(strict_types=1);

const SHARE_FORMAT = 'facifolio-config-share';
const SHARE_LIMIT = 524288;

function shareOptionQuery(PDO $db): PDOStatement
{
  return $db->prepare('SELECT label FROM custom_field_options WHERE field_id = ? AND is_active = 1 ORDER BY sort_order, id');
}

// 内部 ID、人物、部署、業務データを含めず、出力対象を列単位でも限定する。
function shareItems(PDO $db): array
{
  $items = [];
  $rows = $db->query('SELECT m.category, m.domain, m.template_key, m.name, m.sort_order, m.transfer_rule,
      p.template_key AS parent_key
    FROM master_items m LEFT JOIN master_items p ON p.id = m.parent_id
    WHERE m.active = 1 AND m.department_id IS NULL ORDER BY m.id');
  foreach ($rows as $row) {
    $kind = $row['category'];
    if (!isset(MASTER_CATEGORIES[$kind]) || $row['domain'] !== masterDomain($kind)) {
      continue;
    }
    $items[] = ['kind' => $kind, 'key' => $row['template_key'], 'name' => $row['name'], 'sort_order' => $row['sort_order']]
      + match ($kind) {
        'area' => ['parent' => $row['parent_key']],
        'equipment_type' => ['transfer_rule' => $row['transfer_rule']],
        default => [],
      };
  }
  $options = shareOptionQuery($db);
  $rows = $db->query("SELECT d.*, m.template_key AS type_key FROM custom_field_definitions d
    LEFT JOIN master_items m ON m.id = d.target_type_id
    WHERE d.domain = 'park' AND d.is_active = 1 AND (d.target_type_id IS NULL OR m.active = 1) ORDER BY d.id");
  foreach ($rows as $row) {
    $options->execute([$row['id']]);
    $items[] = [
      'kind' => 'field', 'key' => $row['template_key'], 'name' => $row['label'], 'sort_order' => $row['sort_order'],
      'target_entity' => $row['target_entity'], 'target' => $row['type_key'], 'data_type' => $row['data_type'],
      'unit' => $row['unit'], 'value_state_mode' => $row['value_state_mode'], 'is_required' => $row['is_required'],
      'options' => $options->fetchAll(PDO::FETCH_COLUMN),
    ];
  }
  return $items;
}

function shareCheck(bool $valid): void
{
  if (!$valid) {
    throw new HttpError(422, '共有用の JSON 形式、分類、項目の型と参照キーを確認してください。許可外の設定は取り込めません。', 'share_file');
  }
}

function shareKeys(array $data, array $keys): void
{
  shareCheck(count($data) === count($keys) && !array_diff($keys, array_keys($data)));
}

function sharePackage(string $json): array
{
  shareCheck(strlen($json) <= SHARE_LIMIT);
  try {
    $package = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
  } catch (JsonException) {
    throw new HttpError(422, '共有する JSON を読み取れません。', 'share_file');
  }
  shareCheck(is_array($package));
  shareKeys($package, ['schema_version', 'package_format', 'exported_at', 'domains', 'items']);
  shareCheck($package['schema_version'] === 1 && $package['package_format'] === SHARE_FORMAT
    && is_string($package['exported_at']) && !str_contains($package['exported_at'], "\0")
    && date_create_immutable_from_format(DATE_ATOM, $package['exported_at']) !== false
    && $package['domains'] === ['common', 'park'] && is_array($package['items']) && array_is_list($package['items'])
    && count($package['items']) >= 1 && count($package['items']) <= 400);
  $seen = [];
  foreach ($package['items'] as $row) {
    shareCheck(is_array($row) && is_string($row['kind'] ?? null));
    $kind = $row['kind'];
    $field = $kind === 'field';
    shareCheck($field || isset(MASTER_CATEGORIES[$kind]));
    shareKeys($row, array_merge(['kind', 'key', 'name', 'sort_order'], match ($kind) {
      'area' => ['parent'],
      'equipment_type' => ['transfer_rule'],
      'field' => ['target_entity', 'target', 'data_type', 'unit', 'value_state_mode', 'is_required', 'options'],
      default => [],
    }));
    foreach (['key', 'parent', 'target'] as $key) {
      if ($key === 'key' || isset($row[$key])) {
        shareCheck(is_string($row[$key]) && preg_match('/\A(?:common|park)\.[a-z0-9._-]{1,100}\z/', $row[$key]) === 1);
      }
    }
    shareCheck(!isset($seen[$row['key']]) && str_starts_with($row['key'], ($field ? 'park' : masterDomain($kind)) . '.'));
    $seen[$row['key']] = true;
    shareCheck(is_int($row['sort_order']) && $row['sort_order'] >= 0
      && textField($row, 'name', '名称', $field ? 60 : 100) === $row['name']);
    if ($kind === 'equipment_type') {
      shareCheck(in_array($row['transfer_rule'], [null, ...array_keys(EQUIPMENT_RULE_LABELS)], true));
    }
    if ($field) {
      shareCheck(in_array($row['target_entity'], ['facility', 'equipment'], true)
        && in_array($row['data_type'], array_keys(MASTER_FIELD_TYPES), true)
        && in_array($row['value_state_mode'], ['standard', 'extended'], true)
        && in_array($row['is_required'], [0, 1], true)
        && textField($row, 'unit', '単位', 20, false) === $row['unit']
        && ($row['unit'] === '' || in_array($row['data_type'], ['integer', 'number'], true))
        && is_array($row['options']) && array_is_list($row['options'])
        && ($row['data_type'] === 'select') === (count($row['options']) > 0));
      foreach ($row['options'] as $option) {
        shareCheck(textField(['label' => $option], 'label', '選択肢', 60) === $option);
      }
      shareCheck(count($row['options']) === count(array_unique($row['options'])));
    }
  }
  return $package['items'];
}

// 名称だけを取り込む場合も、台帳の入力条件は自治体側の設定が残る。
function shareDetails(array $row): string
{
  $parts = [];
  if (isset($row['data_type'])) {
    $parts[] = ($row['target_entity'] === 'facility' ? '公園' : '設備') . ' ／ ' . ($row['target'] ?? '全種別');
    $parts[] = MASTER_FIELD_TYPES[$row['data_type']];
    if (in_array($row['data_type'], ['integer', 'number'], true)) {
      $parts[] = $row['unit'] === '' ? '単位なし' : '単位 ' . $row['unit'];
    }
    $parts[] = $row['value_state_mode'] === 'extended' ? '不明・なしも使用' : '標準入力';
    $parts[] = $row['is_required'] ? '必須' : '任意';
    if ($row['options']) $parts[] = '選択肢 ' . implode('、', $row['options']);
  } elseif (($row['category'] ?? $row['kind']) === 'equipment_type') {
    $parts[] = '移設元の記録は' . (EQUIPMENT_RULE_LABELS[$row['transfer_rule']] ?? '未設定');
  } elseif (isset($row['parent'])) {
    $parts[] = '親地域 ' . $row['parent'];
  }
  $parts[] = '表示順 ' . $row['sort_order'];
  $parts[] = ($row['is_active'] ?? $row['active'] ?? 1) ? '有効' : '無効';
  return implode(' ／ ', $parts);
}

// 同名の別キーは参照先にしない。無効な既存設定も照合対象に含める。
function sharePlan(PDO $db, array $items, int $actor): array
{
  $masters = array_column($db->query('SELECT m.*, p.template_key AS parent FROM master_items m
    LEFT JOIN master_items p ON p.id = m.parent_id')->fetchAll(), null, 'template_key');
  $fields = array_column($db->query('SELECT d.*, m.template_key AS target FROM custom_field_definitions d
    LEFT JOIN master_items m ON m.id = d.target_type_id')->fetchAll(), null, 'template_key');
  $options = shareOptionQuery($db);
  $plan = [];
  foreach ($items as $row) {
    $field = $row['kind'] === 'field';
    $rows = $field ? $fields : $masters;
    $current = $rows[$row['key']] ?? null;
    $name = $field ? 'label' : 'name';
    $collision = false;
    foreach ($rows as $other) {
      if ($other[$name] === $row['name'] && $other['template_key'] !== $row['key']
          && ($field ? ($other['domain'] === 'park' && $other['target'] === $row['target'] && $other['target_entity'] === $row['target_entity'])
            : ($other['category'] === $row['kind'] && $other['domain'] === masterDomain($row['kind'])
              && $other['parent'] === ($row['parent'] ?? null)))) {
        $collision = true;
      }
    }
    $action = 'skip';
    $previous = $current[$name] ?? null;
    $reason = '同名の別の設定または異なる用途のキーがあります';
    $otherKind = $field ? $masters : $fields;
    if (!$collision && !isset($otherKind[$row['key']])) {
      if (!$current) {
        // 配布元のキーを外部ファイルで先取りさせない。
        if (str_starts_with($row['key'], ($field ? 'park' : masterDomain($row['kind'])) . '.local.')) {
          $action = 'add';
          $reason = '新規追加';
        } else {
          $reason = '先に対応する標準設定を適用してください';
        }
      } elseif ($field ? ($current['domain'] === 'park' && $current['target_entity'] === $row['target_entity']
            && $current['target'] === $row['target'] && $current['data_type'] === $row['data_type'])
          : ($current['category'] === $row['kind'] && $current['domain'] === masterDomain($row['kind'])
            && $current['parent'] === ($row['parent'] ?? null) && $current['department_id'] === null)) {
        $reason = '同じキーの既存設定を維持';
        if ($previous !== $row['name']) {
          $reason = '名称だけ更新';
          $action = 'rename';
        }
      }
    }
    if ($field && $current) {
      $options->execute([$current['id']]);
      $current['options'] = $options->fetchAll(PDO::FETCH_COLUMN);
    }
    $reference = $masters[$row['target'] ?? $row['parent'] ?? ''] ?? null;
    $impact = $departments = [];
    if ($field && $action === 'add' && $row['is_required']) {
      // 同じファイルで新設する種別には既存の台帳がない。
      $target = $row['target'] === null ? null : ($reference['id'] ?? -1);
      [$impact, $departments] = settingImpact($db, $actor, ['kind' => 'field', 'id' => null],
        ['values' => ['target_entity' => $row['target_entity'], 'target_type_id' => $target]]);
    }
    $plan[] = compact('row', 'action', 'reason', 'previous', 'impact', 'departments') + [
      'retained' => $current ? shareDetails($current) : null,
      'version' => $current['version'] ?? null, 'id' => $current['id'] ?? null,
      'reference_version' => $reference['version'] ?? null, 'reference_name' => $reference['name'] ?? null,
    ];
  }
  return $plan;
}

function applySharedItem(PDO $db, array $user, array $entry): void
{
  $row = $entry['row'];
  $kind = $row['kind'];
  $field = $kind === 'field';
  $lookup = $db->prepare('SELECT id FROM master_items WHERE template_key = ? AND category = ? AND active = 1 AND department_id IS NULL');
  $reference = $row['parent'] ?? $row['target'] ?? null;
  $input = ['kind' => $kind, 'name' => $row['name'], 'sort_order' => (string) $row['sort_order'], 'active' => '1'];
  if ($reference !== null) {
    $lookup->execute([$reference, $field ? $row['target_entity'] . '_type' : 'area']);
    $id = $lookup->fetchColumn();
    if (!$id) {
      throw new HttpError(422, '参照する種別または親地域を先に追加してください。');
    }
    $input[$field ? 'target_type_id' : 'parent_id'] = (string) $id;
  }
  if ($entry['action'] === 'rename') {
    $table = $field ? 'custom_field_definitions' : 'master_items';
    $column = $field ? 'label' : 'name';
    $state = masterSettingState($db, $user, ['kind' => $kind, 'id' => (string) $entry['id']]);
    validateSettingPeers($state, [$column => $row['name']] + $state['record']);
    $query = $db->prepare("UPDATE $table SET $column = ?, version = version + 1 WHERE template_key = ? AND version = ?");
    $query->execute([$row['name'], $row['key'], $entry['version']]);
    if (!$query->rowCount()) {
      throw new HttpError(409, '名称の更新対象が変わりました。差分を確認し直してください。', reason: 'VERSION_CONFLICT');
    }
    return;
  }
  $state = masterSettingState($db, $user, $input);
  if ($kind === 'equipment_type') {
    $values = equipmentTypeChange($db, ['type' => null], $input);
    $change = ['values' => $values + ['transfer_rule' => $row['transfer_rule']], 'options' => [], 'hidden' => []];
  } else {
    if ($field) {
      $input += [
        'target_entity' => $row['target_entity'], 'data_type' => $row['data_type'], 'unit' => $row['unit'],
        'value_state_mode' => $row['value_state_mode'], 'is_required' => (string) $row['is_required'],
        'options' => implode("\n", $row['options']),
      ];
    }
    $change = masterSettingChange($db, $state, $input);
  }
  $change['values']['template_key'] = $row['key'];
  saveMasterSetting($db, $user['id'], $state, $change);
}

function loadSharing(PDO $db, array $user, array &$view): void
{
  requireMasterAdmin($db, $user);
  $view['shareItems'] = shareItems($db);
  $view['shareSaved'] = $_SESSION['shareSaved'] ?? null;
  unset($_SESSION['shareSaved']);
}

function processSharing(PDO $db, array &$view, string $action): ?string
{
  $user = readSnapshot($db, function () use ($db, &$view, $action) {
    $user = currentUser($db);
    loadSharing($db, $user, $view);
    if ($action === 'preview') {
      $file = $_FILES['package'] ?? [];
      shareCheck(($file['error'] ?? null) === UPLOAD_ERR_OK && $file['size'] <= SHARE_LIMIT && is_uploaded_file($file['tmp_name']));
      try {
        $items = sharePackage((string) file_get_contents($file['tmp_name']));
      } catch (HttpError $invalid) {
        throw new HttpError(422, $invalid->getMessage(), 'share_file');
      }
      $view['preview'] = $_SESSION['sharePreview'] = [
        'actor' => $user['id'], 'nonce' => newKey(), 'plan' => sharePlan($db, $items, $user['id']),
      ];
    }
    return $user;
  });
  if ($action === 'preview') return null;
  if ($action === 'export') {
    $items = [];
    foreach ($view['shareItems'] as $row) {
      $key = 'include_' . hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
      if (isset($_POST[$key])) $items[] = $row;
    }
    if (!$items || count($items) !== count(preg_grep('/^include_/', array_keys($_POST)))) {
      throw new HttpError(422, '現在の設定から書き出す項目を選んでください。');
    }
    $json = json_encode([
      'schema_version' => 1, 'package_format' => SHARE_FORMAT,
      'domains' => ['common', 'park'], 'exported_at' => nowJst(), 'items' => $items,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    sharePackage($json);
    return transaction($db, function () use ($db, $user, &$view, $items, $json) {
      $actor = currentUser($db);
      requireMasterAdmin($db, $actor);
      if ($actor['id'] !== $user['id']) throw new HttpError(403, '利用者を確認してください。');
      $current = shareItems($db);
      if ($current !== $view['shareItems']) {
        $view['shareItems'] = $current;
        throw new HttpError(409, '設定が変わりました。書き出す項目を選び直してください。', reason: 'VERSION_CONFLICT');
      }
      audit($db, $actor['id'], 'settings.export', null, ['keys' => array_column($items, 'key')]);
      return $json;
    });
  }
  $preview = $_SESSION['sharePreview'] ?? null;
  if (!$preview || $preview['actor'] !== $user['id'] || !hash_equals($preview['nonce'], $_POST['nonce'] ?? '')) {
    throw new HttpError(409, 'この確認は無効です。設定を確認してからファイルを選び直してください。', reason: 'VERSION_CONFLICT');
  }
  if ($action === 'revise') {
    unset($_SESSION['sharePreview']);
    return null;
  }
  shareCheck($action === 'apply');
  $count = transaction($db, function () use ($db, $preview, &$view) {
    $actor = currentUser($db);
    requireMasterAdmin($db, $actor);
    $plan = $preview['plan'];
    if (sharePlan($db, array_column($plan, 'row'), $actor['id']) !== $plan) {
      audit($db, $actor['id'], 'settings.import_conflict', null, ['count' => count($plan)]);
      return 0;
    }
    // ここまで再認可・再照合できた場合だけ、入力エラー時に確認内容を戻す。
    $view['preview'] = $preview;
    $view['selection'] = $_POST;
    $changes = [];
    foreach ($plan as $index => $entry) {
      if (!isset($_POST["take_$index"])) {
        continue;
      }
      shareCheck($entry['action'] !== 'skip');
      $row = $entry['row'];
      try {
        applySharedItem($db, $actor, $entry);
      } catch (HttpError $error) {
        throw new HttpError($error->status, $row['name'] . 'の取り込みを取り消しました。' . $error->getMessage(),
          "take-$index", $error->reason);
      }
      $changes[] = ['key' => $row['key'], 'operation' => $entry['action'], 'before' => $entry['previous'], 'after' => $row['name']];
    }
    if (!$changes) {
      throw new HttpError(422, '取り込む設定を選んでください。');
    }
    audit($db, $actor['id'], 'settings.import', null, ['changes' => $changes]);
    return count($changes);
  });
  unset($_SESSION['sharePreview']);
  if (!$count) {
    throw new HttpError(409, '確認後に設定が変更されました。取り込みを取り消しました。', reason: 'VERSION_CONFLICT');
  }
  $_SESSION['shareSaved'] = $count;
  return null;
}
