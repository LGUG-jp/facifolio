<?php
declare(strict_types=1);

const MASTER_CATEGORIES = [
  'facility_type' => '公園種別', 'area' => '地域', 'management_type' => '管理区分',
  'inspection_type' => '点検種別', 'work_type' => '作業種別', 'playground_type' => '遊具種別',
  'budget_item' => '予算科目', 'equipment_type' => '設備種別',
];

function masterDomain(string $category): string
{
  return match ($category) {
    'area', 'management_type', 'work_type', 'budget_item' => 'common',
    'facility_type', 'equipment_type', 'inspection_type', 'playground_type' => 'park',
    default => throw new HttpError(422, '分類を確認してください。'),
  };
}

// 呼出元が認可した所管の新規候補。過去の参照には候補の絞り込みを使わない。
function masterCandidates(PDO $db, string $category, int $department): array
{
  $query = $db->prepare('SELECT m.* FROM master_items m
    WHERE domain = ? AND category = ? AND active = 1 AND (department_id IS NULL OR department_id = ?)
      AND NOT EXISTS (SELECT 1 FROM master_hidden h WHERE h.master_id = m.id AND h.department_id = ?)
    ORDER BY sort_order, id');
  $query->execute([masterDomain($category), $category, $department, $department]);
  $rows = array_column($query->fetchAll(), null, 'id');
  if ($category === 'area') {
    foreach ($rows as $id => $row) {
      $parent = $row['parent_id'];
      for ($depth = 1; $parent !== null; ++$depth) {
        if ($depth >= 3 || !isset($rows[$parent])) {
          unset($rows[$id]);
          break;
        }
        $parent = $rows[$parent]['parent_id'];
      }
    }
  }
  return $rows;
}

function personCandidates(PDO $db, string $role, int $department): array
{
  $flag = match ($role) {
    'inspector' => 'can_inspect', 'worker' => 'can_work',
    default => throw new HttpError(422, '人物の用途を確認してください。'),
  };
  $query = $db->prepare("SELECT id, name, kind, department_id, version FROM persons p
    WHERE active = 1 AND $flag = 1
      AND NOT EXISTS (SELECT 1 FROM person_hidden h WHERE h.person_id = p.id AND h.department_id = ?)
    ORDER BY sort_order, id");
  $query->execute([$department]);
  return array_column($query->fetchAll(), null, 'id');
}

// 選択中の公園とその設備だけをまとめて読む。移設先や移設元へ権限を引き継がない。
function fieldHistory(PDO $db, int $department, int $park): array
{
  $query = $db->prepare("SELECT h.* FROM (
      SELECT recorded_at, facility_id, equipment_id, field_id, label, unit, value_state, value_raw, option_label,
        NULL AS type_name, NULL AS area_name, NULL AS management_name, NULL AS type_id, NULL AS area_id, NULL AS management_id, id
      FROM field_value_history WHERE facility_id = ? OR equipment_id IN (SELECT id FROM equipments WHERE facility_id = ?)
      UNION ALL
      SELECT recorded_at, facility_id, equipment_id, NULL, NULL, NULL, NULL, NULL, NULL,
        type_name, area_name, management_name, type_id, area_id, management_id, id
      FROM classification_history WHERE facility_id = ? OR equipment_id IN (SELECT id FROM equipments WHERE facility_id = ?)
    ) h LEFT JOIN equipments e ON e.id = h.equipment_id
    JOIN facilities f ON f.id = coalesce(h.facility_id, e.facility_id)
    WHERE f.id = ? AND f.department_id = ? AND f.domain = 'park'
    ORDER BY h.recorded_at DESC, h.id DESC");
  $query->execute([$park, $park, $park, $park, $park, $department]);
  $history = [];
  foreach ($query as $row) {
    $entity = $row['facility_id'] === null ? 'equipment' : 'facility';
    $history[$entity][$row[$entity . '_id']][] = $row;
  }
  return $history;
}

// 確認画面と保存処理は同じ分類・キーを扱う。点検用の分類は収録した版から展開する。
function standardMasterGroups(array $template): array
{
  $groups = [$template['category'] => $template['items']];
  if (isset($template['equipment'])) $groups['equipment_type'] = $template['equipment'];
  foreach (['playground_type', 'inspection_type'] as $category) {
    if (isset($template[$category])) $groups[$category] = $template[$category];
  }
  return $groups;
}

// 初回展開と、管理者が選択した標準設定の追加で共用する。呼出側で版・権限・監査と同じ取引に含める。
// 配布済みテンプレートだけを渡す。外部 JSON から固定の業務意味を設定しない。
function addStandardMasters(PDO $db, string $domain, array $template, array $selectedKeys): array
{
  $exists = $db->prepare('SELECT 1 FROM master_items WHERE template_key = ?');
  $duplicate = $db->prepare('SELECT 1 FROM master_items WHERE domain = ? AND category = ? AND name = ?');
  $insert = $db->prepare('INSERT INTO master_items(domain, template_key, category, name, semantic_role) VALUES (?, ?, ?, ?, ?)');
  $added = [];
  foreach (standardMasterGroups($template) as $category => $items) {
    foreach ($items as $key => $name) {
      if (!in_array($key, $selectedKeys, true)) {
        continue;
      }
      $exists->execute([$key]);
      if ($exists->fetchColumn()) {
        continue;
      }
      $duplicate->execute([$domain, $category, $name]);
      if ($duplicate->fetchColumn()) {
        throw new HttpError(409, '同名の別の分類があります。適用対象を確認してください。');
      }
      $role = match (true) {
        $key === 'park.etype.playground' => 'playground_target',
        $category === 'management_type' && str_starts_with($key, 'common.mgmt.') => substr($key, strlen('common.mgmt.')),
        default => null,
      };
      $insert->execute([$domain, $key, $category, $name, $role]);
      $added[] = $key;
    }
  }
  return $added;
}
