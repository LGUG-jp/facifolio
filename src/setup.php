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
    throw new HttpError(422, '台帳の権限を付与する職員を確認してください。', 'grant');
  }
  return $values + ['grant' => '1'];
}

function standardTemplates(string $choice): array
{
  if ($choice !== 'both' && !isset(DOMAIN_NAMES[$choice])) {
    throw new HttpError(422, '利用領域を選んでください。', 'domain');
  }
  $data = json_decode(file_get_contents(__DIR__ . '/../data-templates/park.json'), true, flags: JSON_THROW_ON_ERROR);
  if ($choice !== 'park') {
    $data += json_decode(file_get_contents(__DIR__ . '/../data-templates/facility.json'), true, flags: JSON_THROW_ON_ERROR);
  }
  $selected = ['common', ...($choice === 'both' ? array_keys(DOMAIN_NAMES) : [$choice])];
  foreach ($selected as $domain) {
    if (empty($data[$domain]['items']) || !is_int($data[$domain]['version'])
      || ($domain === 'park' && (empty($data['park']['equipment']['park.etype.playground'])
        || empty($data['park']['playground_type']) || empty($data['park']['inspection_type'])))) {
      throw new RuntimeException('標準設定が不完全です。');
    }
  }
  return array_intersect_key($data, array_flip($selected));
}

// 配布データにある分類だけを展開する。公園以外には遊具・点検の分類を追加しない。
function standardGroups(string $domain, array $template): array
{
  $groups = [$template['category'] => $template['items']];
  if ($domain === 'common' && isset($template['work_type'])) {
    $groups['work_type'] = $template['work_type'];
  }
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
  $labels = ['work_type' => '作業種別', 'management_type' => '管理区分', 'equipment_type' => '設備種別',
    'playground_type' => '遊具種別', 'inspection_type' => '点検種別'];
  $groups = [];
  foreach ($templates as $domain => $template) {
    foreach (standardGroups($domain, $template) as $category => $items) {
      $label = $labels[$category] ?? DOMAIN_NAMES[$domain] . '種別';
      $groups[] = $label . '：' . implode('、', $items);
    }
  }
  $groups[] = '初回の登録項目：名称・所管部署（独自項目の設定は不要）';
  foreach (array_intersect_key(DOMAIN_FEATURES, $templates) as $domain => $features) {
    $groups[] = DOMAIN_NAMES[$domain] . '管理で初期有効：' . implode('、', array_diff_key($features, ['budget' => true]));
  }
  return $groups;
}

function templatePreview(PDO $db, array $templates): array
{
  $lookup = $db->prepare('SELECT template_key, name, active, category, domain FROM master_items
    WHERE template_key=? OR (domain=? AND category=? AND name=?)');
  $preview = [];
  foreach ($templates as $domain => $template) {
    foreach (standardGroups($domain, $template) as $category => $items) {
      foreach ($items as $key => $name) {
        $lookup->execute([$key, $domain, $category, $name]);
        $state = '追加';
        foreach ($lookup as $existing) {
          $state = '同名のため保留';
          if ($existing['template_key'] === $key) {
            $state = $existing['name'] === $name && $existing['active'] && $existing['category'] === $category
              && $existing['domain'] === $domain ? '維持' : '自治体の変更を維持';
            break;
          }
        }
        $preview[$domain][$key] = compact('name', 'category', 'state');
      }
    }
  }
  return $preview;
}

// 呼出元の書込トランザクション内で、版と不足分を確認してから記録する。
function applyTemplates(PDO $db, array $templates, string $key, ?int $actor, ?array $selected = null): void
{
  $preview = templatePreview($db, $templates);
  $applications = $db->query('SELECT domain, version FROM template_applications')->fetchAll(PDO::FETCH_KEY_PAIR);
  $application = $db->prepare('INSERT INTO template_applications VALUES (?, ?, ?, ?, ?, ?)
    ON CONFLICT(domain) DO UPDATE SET version=excluded.version, applied_at=excluded.applied_at,
      applied_by=excluded.applied_by, item_count=template_applications.item_count+excluded.item_count');
  foreach ($templates as $domain => $template) {
    $previous = $applications[$domain] ?? null;
    $version = $template['version'];
    if ($previous > $version) {
      throw new HttpError(409, '現在の設定より古い標準設定は適用できません。', reason: 'VERSION_CONFLICT');
    }
    $added = array_filter($preview[$domain], fn($item) => $item['state'] === '追加');
    if ($selected !== null) {
      $added = array_intersect_key($added, array_flip($selected));
    }
    if ($previous === $version && !$added) {
      continue;
    }
    $application->execute([$domain, $version, nowJst(), $actor ?? 'setup', count($added), $key]);
    $keys = array_keys($added);
    if (addStandardMasters($db, $domain, $template, $keys) !== $keys) {
      throw new HttpError(409, '追加対象が変わりました。差分を確認し直してください。', reason: 'VERSION_CONFLICT');
    }
    audit($db, $actor, 'template.apply', null, [
      'domain' => $domain, 'before' => $previous, 'after' => $version, 'items' => array_keys($added),
    ]);
  }
}

function completeSetup(PDO $db, array $wizard, string $key): array
{
  $templates = standardTemplates($wizard['domain'] ?? 'park');
  if (!isset($wizard['key']) || !hash_equals($wizard['key'], $key) || $wizard['templates'] !== $templates) {
    throw new HttpError(409, '設定が変わりました。標準設定から確認し直してください。', reason: 'VERSION_CONFLICT');
  }
  $values = organization($wizard['input']);
  return transaction($db, function () use ($db, $values, $templates, $key) {
    requireSetup($db);
    $db->prepare('INSERT INTO app_settings VALUES (1, ?, ?, 1, ?)')
      ->execute([$values['municipality'], (int) isset($templates['park']), $key]);
    $db->prepare('INSERT INTO departments(name, effective_from) VALUES (?, ?)')
      ->execute([$values['department'], substr(nowJst(), 0, 10)]);
    $department = (int) $db->lastInsertId();
    $admin = createUser($db, $values['admin'], true);
    $staff = createUser($db, $values['staff'], false);
    $db->prepare('INSERT INTO memberships(user_id, department_id) VALUES (?, ?)')->execute([$staff, $department]);
    $domains = array_keys(array_intersect_key(DOMAIN_NAMES, $templates));
    foreach ($domains as $domain) {
      $db->prepare("INSERT INTO user_department_roles VALUES (?, ?, ?, 'staff')")->execute([$staff, $department, $domain]);
    }
    applyTemplates($db, $templates, $key, null);
    $codes = [
      $values['admin'] => issueActivation($db, $admin),
      $values['staff'] => issueActivation($db, $staff),
    ];
    audit($db, null, 'setup.complete', $department, [
      'actor' => 'setup', 'admin' => $admin, 'staff' => $staff, 'role' => 'staff', 'domains' => $domains,
    ]);
    finishSetup($db);
    return $codes;
  });
}
