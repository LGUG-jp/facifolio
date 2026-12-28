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

// 配布データにある分類だけを展開する。公園以外には遊具・点検の分類を追加しない。
function standardGroups(string $domain, array $template): array
{
  $groups = [$template['category'] => $template['items']];
  if (isset($template['equipment'])) {
    $groups['equipment_type'] = $template['equipment'];
  }
  if ($domain === 'park') {
    $groups += array_intersect_key($template, ['playground_type' => true, 'inspection_type' => true]);
  }
  return $groups;
}

function defaultLabels(array $templates): array
{
  $labels = [];
  foreach (['park', 'common'] as $domain) {
    foreach (standardGroups($domain, $templates[$domain]) as $category => $items) {
      $labels[] = MASTER_CATEGORIES[$category] . '：' . implode('、', $items);
    }
  }
  return $labels;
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
    $applied = [];
    foreach ($templates as $domain => $template) {
      $keys = array_keys(array_merge(...array_values(standardGroups($domain, $template))));
      $application->execute([$domain, $template['version'], nowJst(), count($keys), $key]);
      if (addStandardMasters($db, $domain, $template, $keys) !== $keys) {
        throw new HttpError(409, '標準設定が既に存在します。初期設定の状態を確認してください。');
      }
      array_push($applied, ...$keys);
    }
    $codes = [
      $values['admin'] => issueActivation($db, $admin),
      $values['staff'] => issueActivation($db, $staff),
    ];
    audit($db, null, 'setup.complete', $department, [
      'actor' => 'setup', 'admin' => $admin, 'staff' => $staff, 'role' => 'staff', 'domain' => 'park',
      'items' => $applied,
    ]);
    finishSetup($db);
    return $codes;
  });
}
