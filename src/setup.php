<?php
declare(strict_types=1);

function organization(array $input): array
{
  $values = [
    'municipality' => textField($input, 'municipality', '自治体名'),
    'department' => textField($input, 'department', '所管部署'),
  ];
  foreach (['admin', 'staff'] as $field) {
    if (!preg_match('/\A[a-zA-Z0-9._-]{3,50}\z/', $input[$field] ?? '')) {
      throw new HttpError(422, 'ログイン名は半角英数字、ピリオド、ハイフン、下線で3～50文字にしてください。', $field);
    }
    $values[$field] = $input[$field];
  }
  if (strcasecmp($values['admin'], $values['staff']) === 0) {
    throw new HttpError(422, '管理者と職員のログイン名を分けてください。', 'staff');
  }
  if (($input['grant'] ?? '') !== '1') {
    throw new HttpError(422, '公園台帳の権限を付与する職員を確認してください。', 'grant');
  }
  return $values + ['grant' => '1'];
}

function parkDefaults(): array
{
  $data = json_decode(file_get_contents(__DIR__ . '/../data-templates/park.json'), true, flags: JSON_THROW_ON_ERROR);
  foreach (['common', 'park'] as $domain) {
    if (empty($data[$domain]['items']) || !is_int($data[$domain]['version'])) {
      throw new RuntimeException('標準設定が不完全です。');
    }
  }
  if (empty($data['park']['equipment']['park.etype.playground'])) {
    throw new RuntimeException('公園の設備種別が不完全です。');
  }
  if (empty($data['park']['playground_type']) || empty($data['park']['inspection_type'])) {
    throw new RuntimeException('点検の標準設定が不完全です。');
  }
  return $data;
}

function defaultLabels(array $templates): array
{
  return [
    '公園種別：' . implode('、', $templates['park']['items']),
    '設備種別：' . implode('、', $templates['park']['equipment']),
    '遊具種別：' . implode('、', $templates['park']['playground_type']),
    '点検種別：' . implode('、', $templates['park']['inspection_type']),
    '管理区分：' . implode('、', $templates['common']['items']),
  ];
}

function completeSetup(PDO $db, array $wizard, string $key): array
{
  $templates = parkDefaults();
  if (!isset($wizard['key']) || !hash_equals($wizard['key'], $key)
      || $wizard['templates'] !== $templates) {
    throw new HttpError(409, '設定が変わりました。標準設定から確認し直してください。');
  }
  $values = organization($wizard['input']);
  return transaction($db, function () use ($db, $values, $templates, $key) {
    requireSetup($db);
    $db->prepare('INSERT INTO app_settings VALUES (1, ?, 1, 1, ?)')->execute([$values['municipality'], $key]);
    $db->prepare('INSERT INTO departments(name, effective_from) VALUES (?, ?)')
      ->execute([$values['department'], substr(nowJst(), 0, 10)]);
    $department = (int) $db->lastInsertId();
    $admin = createUser($db, $values['admin'], true);
    $staff = createUser($db, $values['staff'], false);
    $db->prepare('INSERT INTO memberships(user_id, department_id) VALUES (?, ?)')->execute([$staff, $department]);
    $db->prepare("INSERT INTO user_department_roles VALUES (?, ?, 'park', 'staff')")->execute([$staff, $department]);
    $application = $db->prepare("INSERT INTO template_applications VALUES (?, ?, ?, 'setup', ?, ?)");
    $master = $db->prepare('INSERT INTO master_items(domain, template_key, category, name, semantic_role) VALUES (?, ?, ?, ?, ?)');
    foreach ($templates as $domain => $template) {
      $equipment = $template['equipment'] ?? [];
      $inspection = array_intersect_key($template, array_flip(['playground_type', 'inspection_type']));
      $application->execute([$domain, $template['version'], nowJst(), count($template['items']) + count($equipment) + array_sum(array_map('count', $inspection)), $key]);
      foreach ($template['items'] as $item => $name) {
        $role = $domain === 'common' ? substr($item, strlen('common.mgmt.')) : null;
        $master->execute([$domain, $item, $template['category'], $name, $role]);
      }
      foreach ($equipment as $item => $name) {
        $role = $item === 'park.etype.playground' ? 'playground_target' : null;
        $master->execute([$domain, $item, 'equipment_type', $name, $role]);
      }
      foreach ($inspection as $category => $items) {
        foreach ($items as $item => $name) {
          $master->execute([$domain, $item, $category, $name, null]);
        }
      }
    }
    $codes = [
      $values['admin'] => issueActivation($db, $admin),
      $values['staff'] => issueActivation($db, $staff),
    ];
    audit($db, null, 'setup.complete', $department, [
      'actor' => 'setup', 'admin' => $admin, 'staff' => $staff, 'role' => 'staff', 'domain' => 'park',
      'items' => array_keys($templates['common']['items'] + $templates['park']['items'] + $templates['park']['equipment']
        + $templates['park']['playground_type'] + $templates['park']['inspection_type']),
    ]);
    finishSetup($db);
    return $codes;
  });
}
