<?php
declare(strict_types=1);

function planAccess(PDO $db, int $user, array $context): ?string
{
  $site = $context['facility'];
  if ($context['subject']['type'] !== 'ledger') return null;
  return domainAccess($db, $user, $site['domain'], 'equipment')[$site['department_id']]['role'] ?? null;
}

function planDrawing(PDO $db, array $context, array $input): array
{
  $drawing = attachmentRecord($db, $context, positiveId($input['plan'] ?? ''));
  if ($drawing['attachment_kind'] !== 'drawing' || !in_array($drawing['mime_type'], ['image/jpeg','image/png'], true)) {
    throw new HttpError(404, '画像図面が見つかりません。');
  }
  if (($input['revision'] ?? '') !== (string) $drawing['current_revision']) {
    throw new HttpError(409, '図面が差し替えられました。添付一覧から新版を開いてください。', reason: 'VERSION_CONFLICT');
  }
  return $drawing;
}

function planEquipment(PDO $db, array $site, array $drawing, ?int $equipment = null): array
{
  $query = $db->prepare("SELECT e.id,e.name,e.management_no,e.version AS equipment_version,
      p.x,p.y,coalesce(p.version,0) AS marker_version
    FROM equipments e JOIN master_items t ON t.id=e.type_master_id
    LEFT JOIN plan_markers p ON p.attachment_id=? AND p.revision=? AND p.equipment_id=e.id
    WHERE e.facility_id=? AND e.status='active' AND t.category='equipment_type' AND t.domain=?"
    . ($equipment === null ? '' : ' AND e.id=?') . ' ORDER BY e.id');
  $args = [$drawing['id'], $drawing['current_revision'], $site['id'], $site['domain']];
  if ($equipment !== null) $args[] = $equipment;
  $query->execute($args);
  return $query->fetchAll();
}

function planCoordinate(mixed $value): float
{
  if (!is_string($value) || !preg_match('/\A(?:0(?:\.[0-9]{1,6})?|1(?:\.0{1,6})?)\z/', $value)) {
    throw new HttpError(422, '図面内の位置を指定してください。');
  }
  return (float) $value;
}

function savePlanMarker(PDO $db, array $input): string
{
  return transaction($db, function () use ($db, $input) {
    $user = currentUser($db, true)['id'];
    $context = attachmentContext($db, $user, $input, 'marker');
    if (planAccess($db, $user, $context) !== 'staff') throw new HttpError(403, '設備の編集権限が必要です。');
    $site = $context['facility'];
    $drawing = planDrawing($db, $context, $input);
    $id = positiveId($input['equipment_id'] ?? '');
    $equipment = planEquipment($db, $site, $drawing, $id)[0] ?? throw new HttpError(404, '対象の設備が見つかりません。');
    $action = $input['action'] ?? '';
    if (!in_array($action, ['place','move','clear'], true)) throw new HttpError(400, '操作を確認してください。');
    $x = $action === 'clear' ? null : planCoordinate($input['x'] ?? null);
    $y = $action === 'clear' ? null : planCoordinate($input['y'] ?? null);
    $scope = [$user, $site['department_id'], saveKey($input)];
    $key = [$drawing['id'], $drawing['current_revision'], $id];
    $versions = [$input['version'] ?? '', $input['equipment_version'] ?? '', $input['marker_version'] ?? ''];
    $hash = hash('sha256', json_encode(['plan', $site['id'], $key, $versions, $action, $x, $y], JSON_THROW_ON_ERROR));
    $back = parkLedgerReturn($input, $site['department_id'], $site['domain'])['back'];
    $url = 'attachments' . ledgerSuffix($back + ['plan' => $drawing['id'], 'revision' => $drawing['current_revision'],
      'selected' => $id]);
    $expected = $equipment['marker_version'];
    if (attachmentReceipt($db, $scope, $hash) !== null) return $url;
    if ($versions !== [(string)$drawing['version'], (string)$equipment['equipment_version'], (string)$expected]
        || ($action === 'place') !== ($equipment['x'] === null)) {
      // 図面と設備が同一の版に限り、再認可した最新の位置と比較できる。
      if ($versions[0] === (string)$drawing['version'] && $versions[1] === (string)$equipment['equipment_version']) {
        throw new HttpError(409, '位置が変更されました。', reason: 'VERSION_CONFLICT',
          latest: ['x' => $equipment['x'], 'y' => $equipment['y'], 'version' => $expected]);
      }
      throw new HttpError(409, '図面または設備が変更されました。再読込して確認してください。', reason: 'VERSION_CONFLICT');
    }
    if ($expected === 0) {
      $save = $db->prepare('INSERT INTO plan_markers(x,y,attachment_id,revision,equipment_id) VALUES(?,?,?,?,?)');
      $save->execute([$x, $y, ...$key]);
    } else {
      $save = $db->prepare('UPDATE plan_markers SET x=?,y=?,version=version+1
        WHERE attachment_id=? AND revision=? AND equipment_id=? AND version=?');
      $save->execute([$x, $y, ...$key, $expected]);
    }
    if ($save->rowCount() !== 1) throw new HttpError(409, '位置を再確認してください。', reason: 'VERSION_CONFLICT');
    $db->exec('DELETE FROM attachment_receipts WHERE rowid IN (SELECT rowid FROM attachment_receipts WHERE expires_at<=unixepoch() LIMIT 50)');
    $receipt = $db->prepare('INSERT INTO attachment_receipts(user_id,department_id,request_key,request_hash,attachment_id,expires_at)
      VALUES(?,?,?,?,?,?)');
    $receipt->execute([...$scope, $hash, $drawing['id'], time()+86400]);
    if ($receipt->rowCount() !== 1) throw new RuntimeException('受付を保存できませんでした。');
    audit($db, $user, 'plan.' . $action, $drawing['id'], ['facility_id' => $site['id'], 'equipment_id' => $id,
      'revision' => $drawing['current_revision'], 'version' => $expected+1]);
    return $url;
  });
}
