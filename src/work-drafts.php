<?php
declare(strict_types=1);

function loadWorkDrafts(PDO $db, array &$view, array $input, int $user): void
{
  $view['drafts'] = [];
  $view['draft'] = null;
  if ($view['log']) return;
  $scope = [$user, $view['departmentId'], $view['park']['id']];
  $list = $db->prepare('SELECT id,version,updated_at FROM work_drafts
    WHERE user_id=? AND department_id=? AND facility_id=? AND expires_at>unixepoch()
    ORDER BY updated_at DESC,id DESC');
  $list->execute($scope);
  $view['drafts'] = $list->fetchAll();
  if (isset($input['draft_id'])) {
    $view['draft'] = readWorkDraft($db, $scope, $input, $view['catalog']);
  }
}

// 途中の空欄は許す。公園・設備が所管外になった場合は自由記述も返さない。
function workDraftData(array $data, array $catalog, bool $resume): array
{
  $rows = $data['rows'];
  $workers = $data['workers'];
  if (count($rows) > 1 && !$catalog['batch']) throw new HttpError(403, '日誌の一括登録資格が必要です。');
  $versions = [];
  $missing = false;
  foreach ($workers as $index => $id) {
    if (!is_string($id)) throw new HttpError(422, '作業員を確認してください。');
    if (!isset($catalog['people'][$id])) {
      if (!$resume) throw new HttpError(404, '作業員を選び直してください。', 'workers');
      unset($workers[$index]);
      $missing = true;
    } else {
      $versions['people'][$id] = $catalog['people'][$id]['version'];
    }
  }
  $limits = ['facility_id'=>19, 'equipment_id'=>19, 'work_type_id'=>19, 'status'=>32, 'duration_minutes'=>16,
    'content'=>1000, 'source'=>32, 'confirmation_reference'=>1000, 'department_name_at_event'=>200, 'type_name_at_event'=>200];
  foreach ($rows as $i => $row) {
    if (!is_object($row)) throw new HttpError(422, '作業行を確認してください。');
    foreach ($row as $name => $value) {
      if (!isset($limits[$name]) || !is_string($value) || mb_strlen($value) > $limits[$name]
          || preg_match('/\p{Cc}/u', str_replace(["\r","\n"], '', $value))) {
        throw new HttpError(422, ($i+1).'行目の項目または文字数を確認してください。');
      }
    }
    $park = $row->facility_id ??= '';
    $equipment = $row->equipment_id ??= '';
    $type = $row->work_type_id ??= '';
    if ($park !== '' && !isset($catalog['parks'][$park])) {
      throw new HttpError(404, '対象の公園が見つかりません。');
    }
    if ($equipment !== '' && (string)($catalog['equipment'][$equipment]['facility_id'] ?? 0) !== $park) {
      throw new HttpError(404, '対象の設備が見つかりません。');
    }
    if ($type !== '' && !isset($catalog['types'][$type])) {
      if (!$resume) throw new HttpError(404, '作業種別を選び直してください。');
      $row->work_type_id = '';
      $missing = true;
    }
    if (($row->source ?? '') === 'confirmed' && !$catalog['confirmation']) {
      throw new HttpError(403, '日誌の原資料確認資格が必要です。');
    }
    $versions['rows'][] = [$catalog['parks'][$park]['version'] ?? null, $catalog['equipment'][$equipment]['version'] ?? null,
      $catalog['types'][$type]['version'] ?? null];
  }
  $versions = hash('sha256', serialize($versions));
  $warning = $missing ? '選択できなくなった作業員または作業種別を外しました。選び直してください。' : '';
  if (!$warning && $resume && $versions !== $data['versions']) {
    $warning = '保存後に参照先が変更されました。現在の表示で対象を確認してください。';
  }
  return ['work_on' => $data['work_on'], 'workers' => array_values($workers), 'rows' => $rows]
    + ($resume ? compact('warning') : compact('versions'));
}

function findWorkDraft(PDO $db, array $scope, array $input, bool $withPayload): array
{
  $columns = $withPayload ? 'id,version,payload' : 'id,version';
  $query = $db->prepare('SELECT '.$columns.' FROM work_drafts
    WHERE user_id=? AND department_id=? AND facility_id=? AND id=? AND expires_at>unixepoch()');
  $query->execute([...$scope, positiveId($input['draft_id'])]);
  $item = $query->fetch();
  if (!$item) throw new HttpError(404, '下書きが見つかりません。期限切れ、確定済みまたは破棄済みの可能性があります。', reason: 'DRAFT_NOT_FOUND');
  return $item;
}

function readWorkDraft(PDO $db, array $scope, array $input, array $catalog): array
{
  $item = findWorkDraft($db, $scope, $input, withPayload: true);
  $values = (array)json_decode($item['payload'], false, 8, JSON_THROW_ON_ERROR);
  // 所管と設備の閲覧範囲が保たれている場合だけ、撤去済み設備を選び直せる。
  $retired = false;
  if ($catalog['equipmentEnabled']) {
    $check = $db->prepare("SELECT 1 FROM equipments WHERE id=? AND facility_id=? AND status='retired'");
    foreach ($values['rows'] as $row) {
      if ($row->equipment_id === '' || isset($catalog['equipment'][$row->equipment_id])
          || !isset($catalog['parks'][$row->facility_id])) continue;
      $check->execute([$row->equipment_id, $row->facility_id]);
      if (!$check->fetchColumn()) continue;
      $row->equipment_id = '';
      unset($row->type_name_at_event);
      $retired = true;
    }
  }
  unset($item['payload']);
  $draft = $item + workDraftData($values, $catalog, true);
  if ($retired) $draft['warning'] = '撤去済みの設備を外しました。対象を確認してください。'.$draft['warning'];
  if (isset($input['draft_version']) && $input['draft_version'] !== (string)$item['version']) {
    throw new HttpError(409, '別の操作で下書きが更新されました。', reason: 'VERSION_CONFLICT',
      latest: ['draft' => $draft, 'key' => newKey()]);
  }
  return $draft;
}

function expireWorkDrafts(PDO $db): void
{
  $expired = $db->query('SELECT id,department_id,version FROM work_drafts WHERE expires_at<=unixepoch() LIMIT 50')->fetchAll();
  $delete = $db->prepare('DELETE FROM work_drafts WHERE id=?');
  foreach ($expired as $row) {
    $delete->execute([$row['id']]);
    audit($db, null, 'work_draft.expire', $row['id'], ['department_id'=>$row['department_id'], 'version'=>$row['version']]);
  }
  $db->exec('DELETE FROM work_draft_receipts WHERE rowid IN
    (SELECT rowid FROM work_draft_receipts WHERE expires_at<=unixepoch() LIMIT 100)');
}

function removeWorkDraft(PDO $db, array $scope, array $draft, string $action): void
{
  $delete = $db->prepare('DELETE FROM work_drafts WHERE user_id=? AND department_id=? AND facility_id=? AND id=? AND version=?');
  $delete->execute([...$scope, $draft['id'], $draft['version']]);
  if ($delete->rowCount() !== 1) throw new HttpError(409, '下書きを再確認してください。', reason: 'VERSION_CONFLICT');
  audit($db, $scope[0], 'work_draft.'.$action, $draft['id'], ['department_id'=>$scope[1], 'version'=>$draft['version']]);
}

function workDraftPayload(array $input, array $catalog): string
{
  $date = $input['work_on'] ?? '';
  $workers = json_decode($input['workers'] ?? '[]', false, 3);
  $rows = json_decode($input['rows'] ?? '', false, 4);
  if (($date !== '' && !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date))
      || !is_array($workers) || count($workers) > max(1000, count($catalog['people']))
      || !is_array($rows) || !$rows || count($rows) > 50) {
    throw new HttpError(422, '作業日、作業員と作業行を確認してください。');
  }
  $data = workDraftData(['work_on'=>$date, 'workers'=>$workers, 'rows'=>$rows], $catalog, false);
  if (count(array_unique($workers)) !== count($workers)) throw new HttpError(422, '作業員が重複しています。');
  return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

// workRequest の書込トランザクション内で実行し、応答消失時も受付を先に照合する。
function writeWorkDraft(PDO $db, array $scope, array $input, string $key, string $hash): array
{
  [$user, $department] = $scope;
  $discard = $input['action'] === 'discard';
  if (!$discard) $catalog = workCatalog($db, $user, $department, null);
  $query = $db->prepare('SELECT request_hash,draft_id,version,expires_at FROM work_draft_receipts WHERE user_id=? AND request_key=?');
  $query->execute([$user, $key]);
  if ($receipt = $query->fetch()) {
    if ($receipt['expires_at'] <= time()) {
      throw new HttpError(409, '受付期限を過ぎました。下書き一覧を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    if ($receipt['request_hash'] !== $hash) {
      throw new HttpError(409, '同じ受付で入力が変わりました。', reason: 'IDEMPOTENCY_CONFLICT');
    }
    if ($discard) return ['discarded'=>true, 'key'=>newKey()];
    $saved = readWorkDraft($db, $scope, ['draft_id'=>(string)$receipt['draft_id'],
      'draft_version'=>(string)$receipt['version']], $catalog);
    return ['draft_id'=>$saved['id'], 'draft_version'=>$saved['version'], 'key'=>newKey()];
  }
  if ($discard) {
    // 再開できなくなった下書きも、本人が一覧で確認した版だけ破棄できる。
    $old = findWorkDraft($db, $scope, $input, withPayload: false);
    if ($input['draft_version'] !== (string)$old['version']) {
      throw new HttpError(409, '下書きが更新されたため破棄できません。一覧を再読み込みしてください。', reason: 'VERSION_CONFLICT');
    }
  } else {
    $old = isset($input['draft_id']) ? readWorkDraft($db, $scope, $input, $catalog) : null;
  }
  expireWorkDrafts($db);
  $id = $old['id'] ?? null;
  $version = $old['version'] ?? 0;
  if ($discard) {
    removeWorkDraft($db, $scope, $old, 'discard');
  } else {
    $values = [workDraftPayload($input, $catalog), nowJst(), time()+30*86400, ...$scope];
    if ($old) {
      $save = $db->prepare('UPDATE work_drafts SET payload=?,updated_at=?,expires_at=?,version=version+1
        WHERE user_id=? AND department_id=? AND facility_id=? AND id=? AND version=?');
      $save->execute([...$values, $id, $version]);
    } else {
      $save = $db->prepare('INSERT INTO work_drafts(payload,updated_at,expires_at,user_id,department_id,facility_id) VALUES(?,?,?,?,?,?)');
      $save->execute($values);
      $id = (int)$db->lastInsertId();
    }
    if ($save->rowCount() !== 1) throw new HttpError(409, '下書きを再確認してください。', reason: 'VERSION_CONFLICT');
    ++$version;
    audit($db, $user, $old ? 'work_draft.update' : 'work_draft.create', $id,
      ['department_id'=>$department, 'version'=>$version]);
  }
  $insert = $db->prepare('INSERT INTO work_draft_receipts VALUES(?,?,?,?,?,?)');
  $insert->execute([$user, $key, $hash, $id, $version, time()+30*86400]);
  if ($insert->rowCount() !== 1) throw new RuntimeException('下書きの受付を保存できませんでした。');
  return ['key'=>newKey()] + ($discard ? ['discarded'=>true] : ['draft_id'=>$id, 'draft_version'=>$version]);
}
