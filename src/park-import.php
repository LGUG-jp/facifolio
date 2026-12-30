<?php
declare(strict_types=1);

function ledgerImportKeys(string $domain): array
{
  $label = DOMAIN_NAMES[$domain];
  return ['name' => $label . '名'] + LEDGER_ATTRIBUTES + [
    'type_master_id' => $label . '種別ID', 'area_master_id' => '地域ID', 'management_category_id' => '管理区分ID',
  ];
}

// 空セルは個別登録で未指定のときと同じ扱い。予約語は安全化を戻す前に判定する。
function ledgerImportInput(array $row, array $definitions, array $fixed): array
{
  $input = [];
  foreach ($row as $key => $cell) {
    if ($cell === '__CLEAR__') {
      throw new HttpError(422, '新規登録では明示消去を指定できません。', $key);
    }
    if ($cell === '') continue;
    if (isset($fixed[$key])) {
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

function ledgerImportPlan(PDO $db, array $request, array $definitions, array $fixed): array
{
  ['user' => $user, 'unit' => $unit, 'mapping' => $mapping, 'rows' => $rows] = $request;
  $domain = $request['domain'] ?? 'park';
  $entity = DOMAIN_NAMES[$domain];
  $columns = array_flip($mapping);
  $fields = array_diff_key($columns, $fixed);
  $keys = array_values($mapping);
  $plan = $seen = $errors = $candidates = [];
  $unmapped = false;
  foreach ($rows as $line => $cells) {
    try {
      $input = ledgerImportInput(array_combine($keys, $cells), $definitions, $fixed);
      if ($domain === 'facility' && !isset($columns['type_master_id'])) {
        $input['type_master_id'] = (string) $request['type'];
      }
      $name = textField($input, 'name', $fixed['name']);
      $attributes = ledgerAttributes($db, $domain, $input);
      $number = $attributes['management_no'];
      if ($number !== '') {
        if (isset($seen[$number])) {
          throw new HttpError(422, $seen[$number] . '行目と管理番号が重複しています。', 'management_no', 'BUSINESS_DUPLICATE');
        }
        $seen[$number] = $line;
      }
      $classes = parkClassifications($db, $unit, $input, domain: $domain);
      $type = $classes['type_master_id'];
      if ($domain === 'facility' ? $type !== $request['type'] : ($plan && $type !== $firstType)) {
        throw new HttpError(422, "{$entity}種別が異なります。種別ごとにCSVを分けてください。", 'type_master_id');
      }
      // 空セルでも、別種別専用の列を取り込むことはできない。
      foreach ($fields as $key => $header) {
        $target = $definitions[substr($key, 6)]['target_type_id'];
        if ($target !== null && $target !== $type) {
          throw new HttpError(422, "この{$entity}種別で利用できない項目です。", $key);
        }
      }
      $changes = ledgerChanges($db, $user, $definitions, $type, $input);
      if ($changes instanceof HttpError) throw $changes;

      // 選択した分類と地域の上位階層だけをプレビューと確定時の照合に含める。
      $classLabels = $classVersions = [];
      foreach ($classes as $key => $id) {
        if ($id === null) continue;
        $candidates[$key] ??= masterCandidates($db, PARK_CLASSIFICATIONS[$key][0], $unit, $domain);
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
      $label = $columns[$e->field] ?? $fixed[$e->field] ?? $definitions[substr($e->field, 6)]['label'];
      $index = array_search($e->field, $keys, true);
      if ($index === false) {
        $unmapped = true;
        $errors[] = "{$line}行目「{$label}」（列の対応なし）：" . $e->getMessage();
      } else {
        $errors[] = "{$line}行目の" . ($index + 1) . "列目「{$label}」：" . $e->getMessage();
      }
      if (!isset($failure) || $e->status < $failure->status) $failure = $e;
    }
  }
  if ($errors) throw new HttpError($failure->status, implode("\n", $errors), $unmapped ? 'columns' : 'csv', $failure->reason);
  return $plan;
}
