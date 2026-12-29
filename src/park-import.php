<?php
declare(strict_types=1);

const PARK_IMPORT_KEYS = ['name' => '公園名'] + LEDGER_ATTRIBUTES + [
  'type_master_id' => '公園種別ID', 'area_master_id' => '地域ID', 'management_category_id' => '管理区分ID',
];

// 空セルは個別登録で未指定のときと同じ扱い。予約語は安全化を戻す前に判定する。
function parkImportInput(array $row, array $definitions): array
{
  $input = [];
  foreach ($row as $key => $cell) {
    if ($cell === '__CLEAR__') {
      throw new HttpError(422, '新規登録では明示消去を指定できません。', $key);
    }
    if ($cell === '') continue;
    if (isset(PARK_IMPORT_KEYS[$key])) {
      $input[$key] = parkCsvLiteral($cell);
      continue;
    }
    $id = substr($key, 6);
    $d = $definitions[$id];
    $extended = $d['value_state_mode'] === 'extended';
    $input["revision_$id"] = (string) $d['version'];
    if ($extended && ($cell === '不明' || $cell === 'なし')) {
      $input["state_$id"] = $cell === '不明' ? 'unknown' : 'none';
    } else {
      $input[$key] = parkCsvLiteral($cell, $extended);
    }
  }
  return $input;
}

function parkImportPlan(PDO $db, int $user, int $unit, array $mapping, array $rows, array $definitions): array
{
  $columns = array_flip($mapping);
  $fields = array_diff_key($columns, PARK_IMPORT_KEYS);
  $keys = array_values($mapping);
  $plan = $seen = $errors = $candidates = [];
  foreach ($rows as $line => $cells) {
    try {
      $input = parkImportInput(array_combine($keys, $cells), $definitions);
      $name = textField($input, 'name', PARK_IMPORT_KEYS['name']);
      $attributes = ledgerAttributes($db, 'park', $input);
      $number = $attributes['management_no'];
      if ($number !== '') {
        if (isset($seen[$number])) {
          throw new HttpError(422, $seen[$number] . '行目と管理番号が重複しています。', 'management_no', 'BUSINESS_DUPLICATE');
        }
        $seen[$number] = $line;
      }
      $classes = parkClassifications($db, $unit, $input);
      $type = $classes['type_master_id'];
      if ($plan && $type !== $firstType) {
        throw new HttpError(422, '公園種別が異なります。種別ごとにCSVを分けてください。', 'type_master_id');
      }
      // 空セルでも、別種別専用の列を取り込むことはできない。
      foreach ($fields as $key => $header) {
        $target = $definitions[substr($key, 6)]['target_type_id'];
        if ($target !== null && $target !== $type) {
          throw new HttpError(422, 'この公園種別で利用できない項目です。', $key);
        }
      }
      $changes = ledgerChanges($db, $user, $definitions, $type, $input);
      if ($changes instanceof HttpError) throw $changes;

      // 選択した分類と地域の上位階層だけをプレビューと確定時の照合に含める。
      $classLabels = $classVersions = [];
      foreach ($classes as $key => $id) {
        if ($id === null) continue;
        $candidates[$key] ??= masterCandidates($db, PARK_CLASSIFICATIONS[$key][0], $unit);
        $path = [];
        while ($id !== null) {
          $master = $candidates[$key][$id] ?? throw new HttpError(409,
            '分類が変わりました。取込内容を確認し直してください。', $key, 'VERSION_CONFLICT');
          $classVersions[$id] = $master['version'];
          $path[] = $master['name'];
          $id = $key === 'area_master_id' ? $master['parent_id'] : null;
        }
        $classLabels[$key] = implode(' ／ ', array_reverse($path));
      }
      $firstType = $type;
      $plan[$line] = compact('name', 'attributes', 'classes', 'changes', 'classLabels', 'classVersions');
    } catch (HttpError $e) {
      $label = $columns[$e->field] ?? PARK_IMPORT_KEYS[$e->field] ?? $definitions[substr($e->field, 6)]['label'];
      $errors[] = "{$line}行目「{$label}」：" . $e->getMessage();
      if (!isset($failure) || $e->status < $failure->status) $failure = $e;
    }
  }
  if ($errors) throw new HttpError($failure->status, implode(' ', $errors), 'csv', $failure->reason);
  return $plan;
}
