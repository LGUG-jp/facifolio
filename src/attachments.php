<?php
declare(strict_types=1);

const ATTACHMENT_KINDS = ['photo' => '写真', 'drawing' => '図面'];

function attachmentContext(PDO $db, int $user, array $input, string $action = 'view'): array
{
  $unit = positiveId($input['department_id'] ?? '');
  $domain = $input['domain'] ?? 'park';
  if (!is_string($domain) || !isset(LEDGERS[$domain])) throw new HttpError(404, '対象が見つかりません。');
  $role = domainAccess($db, $user, $domain, 'attachment')[$unit]['role'] ?? null;
  if (!$role) throw new HttpError(404, '対象が見つかりません。');
  $facility = findPark($db, $unit, positiveId($input['id'] ?? ''), $domain) + ['domain' => $domain];
  $subject = attachmentSubject($db, $user, $facility, $input);
  $write = $role === 'staff' && $facility['status'] !== 'retired' && $subject['editable'];
  $grant = $db->prepare('SELECT 1 FROM attachment_delete_grants WHERE user_id=? AND department_id=? AND domain=?');
  $grant->execute([$user, $unit, $domain]);
  $remove = $write && $grant->fetchColumn();
  if ($action !== 'view' && (!$write || (!$remove && in_array($action, ['delete', 'restore'], true)))) {
    throw new HttpError(403, 'この添付操作は許可されていません。');
  }
  $params = $domain === 'park' ? [] : ['domain' => $domain];
  if ($subject['type'] !== 'ledger') $params += ['target_type' => $subject['type'], 'target_id' => $subject['target']];
  return compact('facility', 'subject', 'params', 'write', 'remove');
}

// 移設で設置先と設備 ID が変わっても、登録時の組は書き換えない。
function attachmentScope(int $facility, ?array $subject): array
{
  if (!$subject || $subject['type'] === 'ledger') return ["a.facility_id=? AND a.target_type='ledger'", [$facility]];
  if ($subject['type'] !== 'equipment') {
    return ['a.facility_id=? AND a.target_type=? AND a.target_id=?', [$facility, $subject['type'], $subject['target']]];
  }
  $marks = implode(',', array_fill(0, count($subject['ids']), '?'));
  return ["a.target_type='equipment' AND a.target_id IN ($marks) AND EXISTS (SELECT 1 FROM equipments e WHERE e.id=a.target_id AND e.facility_id=a.facility_id)", $subject['ids']];
}

function attachmentRecord(PDO $db, array $context, int $id, bool $allowDeleted = false): array
{
  [$where, $values] = attachmentScope($context['facility']['id'], $context['subject']);
  $query = $db->prepare('SELECT a.*,v.original_filename,v.storage_key,v.mime_type,v.size_bytes,v.sha256,v.thumbnail_sha256
    FROM attachments a JOIN attachment_versions v ON v.attachment_id=a.id AND v.revision=a.current_revision
    WHERE a.id=? AND ' . $where . ' AND (a.deleted_at IS NULL OR CAST(? AS INTEGER)=1)');
  $query->execute([$id, ...$values, (int) $allowDeleted]);
  return $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
}

function attachmentRows(PDO $db, int $facility, bool $deleted, ?array $subject = null): array
{
  [$where, $values] = attachmentScope($facility, $subject);
  $query = $db->prepare('SELECT a.id,a.facility_id,a.target_id,a.attachment_kind,a.version,a.current_revision,a.deleted_at,a.delete_reason,
      v.original_filename,v.mime_type,v.size_bytes,v.created_at
    FROM attachments a JOIN attachment_versions v ON v.attachment_id=a.id AND v.revision=a.current_revision
    WHERE ' . $where . ' AND a.deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . ' ORDER BY a.id DESC');
  $query->execute($values);
  return $query->fetchAll();
}

function attachmentPage(PDO $db, array &$view, array $input): void
{
  $context = attachmentContext($db, $view['user']['id'], $input);
  $facility = $context['facility'];
  $deleted = ($input['deleted'] ?? '') === '1';
  if ($deleted && !$context['remove']) throw new HttpError(403, '削除済みの添付を確認する権限がありません。');
  $back = parkLedgerReturn($input, $facility['department_id'], $facility['domain']);
  $back['back'] += $context['params'];
  $view['attachments'] = $context + $back + [
    'rows' => attachmentRows($db, $facility['id'], $deleted, $context['subject']), 'deleted' => $deleted,
    'limits' => attachmentLimits($db), 'saved' => $_SESSION['attachment_saved'] ?? null,
  ];
  $role = planAccess($db, $view['user']['id'], $context);
  $view['attachments']['plans'] = $role !== null && !$deleted;
  if (isset($input['plan'])) {
    if (!$role || $deleted) throw new HttpError(404, '図面が見つかりません。');
    $drawing = planDrawing($db, $context, $input);
    $saved = $_SESSION['plan_saved'] ?? null;
    unset($_SESSION['plan_saved']);
    $view['plan'] = [
      'saved' => $saved && $saved[0] === 'attachments' . ledgerSuffix($back['back'] + [
        'plan' => $drawing['id'], 'revision' => $drawing['current_revision'], 'selected' => $input['selected'] ?? '',
      ]) ? $saved[1] : null,
      'drawing' => $drawing, 'equipment' => planEquipment($db, $facility, $drawing),
      'edit' => $context['write'] && $role === 'staff',
      'selected' => isset($input['selected']) ? positiveId($input['selected']) : null,
    ];
  }
  unset($_SESSION['attachment_saved']);
}

function openAttachment(PDO $db, string $root, array $input): array
{
  $open = function () use ($db, $root, $input) {
    $user = currentUser($db)['id'];
    $context = attachmentContext($db, $user, $input);
    $facility = $context['facility'];
    $row = attachmentRecord($db, $context, positiveId($input['attachment_id'] ?? ''));
    $thumbnail = $input['file'] === 'thumbnail';
    $export = $input['file'] === 'export';
    if ($export && !$context['write']) throw new HttpError(403, '持出しには対象の編集権限が必要です。');
    if (($thumbnail && $row['mime_type'] === 'application/pdf') || !in_array($input['file'], ['thumbnail','original','export','previous'], true)) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    $revision = $row['current_revision'];
    if ($input['file'] === 'previous') {
      $revision = positiveId($input['revision'] ?? '');
      $query = $db->prepare('SELECT original_filename,storage_key,mime_type,sha256 FROM attachment_versions WHERE attachment_id=? AND revision=?');
      $query->execute([$row['id'], $revision]);
      if ($revision >= $row['current_revision'] || !($previous = $query->fetch())) throw new HttpError(404, '旧版が見つかりません。');
      $row = $previous + $row;
    } elseif (($export || isset($input['revision'])) && ($input['revision'] ?? '') !== (string) $revision) {
      throw new HttpError(409, '原本が差し替えられました。添付一覧を再読込してください。', reason: 'VERSION_CONFLICT');
    }
    $path = attachmentPath($root, $row['storage_key'], $thumbnail);
    if (is_link($path) || !is_file($path) || !($stream = fopen($path, 'rb'))) {
      throw new RuntimeException('添付の実体を確認してください。');
    }
    $name = $row['original_filename'];
    if (!$thumbnail) {
      $subject = $context['subject'];
      $target = $subject['target'] ?? $facility['id'];
      if ($export) {
        $extension = match ($row['mime_type']) {'image/png' => 'png', 'image/jpeg' => 'jpg', 'application/pdf' => 'pdf'};
        $name = "{$facility['domain']}-{$facility['id']}_{$subject['type']}-$target" .
          "_attachment-{$row['id']}_v$revision.$extension";
      }
      audit($db, $user, $export ? 'attachment.export' : 'attachment.download', $row['id'], [
        'facility_id' => $facility['id'], 'department_id' => $facility['department_id'], 'revision' => $revision,
        'target_type' => $subject['type'], 'target_id' => $target, 'source_id' => $row['target_id'] ?? $row['facility_id'],
        'purpose' => $export ? '対象ID付き現行版の持出し' : '添付の原本確認', 'count' => 1,
      ]);
    }
    return [$stream, $thumbnail ? 'image/png' : $row['mime_type'], $thumbnail ? null : $name,
      $thumbnail ? $row['thumbnail_sha256'] : $row['sha256']];
  };
  return $input['file'] === 'thumbnail' ? readSnapshot($db, $open) : transaction($db, $open);
}

function verifyAttachmentStream($stream, string $hash): void
{
  // 開いた実体を照合し、復元時のファイル取り違えを配信しない。大きい原本の読取りは書込ロック外。
  $digest = hash_init('sha256');
  hash_update_stream($digest, $stream);
  if (hash_final($digest) !== $hash || !rewind($stream)) throw new RuntimeException('添付の内容が一致しません。');
}

function attachmentReceipt(PDO $db, array $scope, string $hash): ?int
{
  $query = $db->prepare('SELECT request_hash,attachment_id,expires_at FROM attachment_receipts
    WHERE user_id=? AND department_id=? AND request_key=?');
  $query->execute($scope);
  $row = $query->fetch();
  if (!$row) return null;
  if ($row['request_hash'] !== $hash || $row['expires_at'] <= time()) {
    throw new HttpError(409, 'この受付番号は再利用できません。一覧で結果を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
  }
  return $row['attachment_id'];
}

function checkAttachmentLimit(PDO $db, string $kind, int $bytes): void
{
  $limit = attachmentLimits($db)[$kind . '_bytes'];
  if ($bytes > $limit) throw new HttpError(422, ATTACHMENT_KINDS[$kind] . 'は' . groupDigits($limit) . 'バイト以下にしてください。', 'file');
}

function saveAttachment(PDO $db, string $root, array $input, array $file): array
{
  $action = $input['action'] ?? '';
  if (!in_array($action, ['create', 'replace', 'delete', 'restore'], true)) throw new HttpError(400, '操作を確認してください。');
  $user = currentUser($db, true)['id'];
  $context = attachmentContext($db, $user, $input, $action);
  $ledger = $context['facility'];
  $subject = $context['subject'];
  $targetVersion = $subject['target'] === null ? null : positiveId($input['target_version'] ?? '');
  $facility = $ledger['id'];
  $unit = $ledger['department_id'];
  $back = parkLedgerReturn($input, $unit, $ledger['domain'])['back'] + $context['params'];
  $id = $action === 'create' ? null : positiveId($input['attachment_id'] ?? '');
  $version = $id ? positiveId($input['version'] ?? '') : 0;
  $kind = $id ? attachmentRecord($db, $context, $id, $context['remove'])['attachment_kind'] : ($input['attachment_kind'] ?? '');
  if (!isset(ATTACHMENT_KINDS[$kind])) throw new HttpError(422, '写真または図面を選んでください。', 'attachment_kind');
  $reason = $action === 'delete' ? textField($input, 'reason', '削除理由', 200) : null;
  $scope = [$user, $unit, saveKey($input)];
  $upload = $action === 'create' || $action === 'replace';
  $path = $root . '/.attachments.lock';
  $lock = is_link($path) ? false : fopen($path, 'c');
  if (!$lock || !flock($lock, LOCK_SH | LOCK_NB)) throw new HttpError(503, '添付の保守中です。時間をおいて再試行してください。');
  $key = null;
  try {
    $meta = $upload ? inspectAttachment($file, $kind) : null;
    $payload = [$facility, $action, $id, $version, $kind, $reason, $meta];
    // 台帳だけの既存受付キーは移行前と同じ内容で照合する。
    if ($targetVersion !== null) $payload[] = [$subject['type'], $subject['target'], $targetVersion];
    $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    $thumbnailHash = null;
    // 再送は容量引下げ後も既存の受付に照合し、実体を再配置しない。
    if ($upload && attachmentReceipt($db, $scope, $hash) === null) {
      checkAttachmentLimit($db, $kind, $meta['size_bytes']);
      $key = placeAttachment($root, $file, $meta);
      if ($meta['mime_type'] !== 'application/pdf') {
        $thumbnailHash = hash_file('sha256', attachmentPath($root, $key, true));
        if (!$thumbnailHash) throw new RuntimeException('縮小画像を読み取れません。');
      }
    }
    [$saved, $used] = transaction($db, function () use ($db, $input, $user, $facility, $unit, $action, $scope, $hash,
      $id, $version, $kind, $key, $meta, $reason, $thumbnailHash, $targetVersion) {
      if (currentUser($db)['id'] !== $user) throw new HttpError(401, '再ログインしてください。');
      $context = attachmentContext($db, $user, $input, $action);
      $prior = attachmentReceipt($db, $scope, $hash);
      if ($prior !== null) {
        attachmentRecord($db, $context, $prior, $context['remove']);
        return [$prior, false];
      }
      $subject = $context['subject'];
      if ($targetVersion !== null && $targetVersion !== $subject['version']) {
        throw new HttpError(409, '添付先が変更されました。最新の記録を確認してください。', reason: 'VERSION_CONFLICT',
          latest: ['target_version' => $subject['version'], 'label' => $subject['label']]);
      }
      $old = $id ? attachmentRecord($db, $context, $id, $context['remove']) : null;
      $now = nowJst();
      if ($old && ($old['version'] !== $version || ($old['deleted_at'] !== null) !== ($action === 'restore'))) {
        throw new HttpError(409, '添付の状態が変わりました。最新の一覧を確認してください。', reason: 'VERSION_CONFLICT',
          latest: ['version' => $old['version'], 'deleted' => $old['deleted_at'] !== null, 'filename' => $old['original_filename']]);
      }
      $revision = $old['current_revision'] ?? 0;
      if ($action === 'create') {
        $insert = $db->prepare('INSERT INTO attachments(facility_id,target_type,target_id,attachment_kind,version,current_revision,created_by,created_at) VALUES(?,?,?,?,1,1,?,?)');
        $insert->execute([$facility, $subject['type'], $subject['target'], $kind, $user, $now]);
        if (!$insert->rowCount()) throw new RuntimeException('添付を保存できませんでした。');
        $id = (int) $db->lastInsertId();
      }
      if ($meta) {
        if (!$key) throw new HttpError(409, '受付期限を確認してください。', reason: 'IDEMPOTENCY_CONFLICT');
        checkAttachmentLimit($db, $kind, $meta['size_bytes']);
        $insert = $db->prepare('INSERT INTO attachment_versions(attachment_id,revision,storage_key,original_filename,mime_type,size_bytes,sha256,thumbnail_sha256,created_by,created_at)
          VALUES (?,?,?,?,?,?,?,?,?,?)');
        $insert->execute([$id, ++$revision, $key, $meta['original_filename'], $meta['mime_type'], $meta['size_bytes'], $meta['sha256'], $thumbnailHash, $user, $now]);
        if (!$insert->rowCount()) throw new RuntimeException('添付の版を保存できませんでした。');
      }
      if ($old) {
        $delete = $action === 'delete';
        $update = $db->prepare('UPDATE attachments SET version=version+1,current_revision=?,deleted_at=?,deleted_by=?,delete_reason=? WHERE id=? AND version=?');
        $update->execute([$revision, $delete ? $now : null, $delete ? $user : null, $reason, $id, $version]);
        if (!$update->rowCount()) throw new HttpError(409, '添付が変更されました。', reason: 'VERSION_CONFLICT');
      }
      $db->exec('DELETE FROM attachment_receipts WHERE rowid IN (SELECT rowid FROM attachment_receipts WHERE expires_at<=unixepoch() LIMIT 50)');
      $receipt = $db->prepare('INSERT INTO attachment_receipts(user_id,department_id,request_key,request_hash,attachment_id,expires_at) VALUES(?,?,?,?,?,?)');
      $receipt->execute([...$scope, $hash, $id, time() + 86400]);
      if (!$receipt->rowCount()) throw new RuntimeException('受付を保存できませんでした。');
      audit($db, $user, 'attachment.' . $action, $id, [
        'facility_id' => $facility, 'department_id' => $unit, 'attachment_kind' => $kind, 'reason' => $reason,
        'target_type' => $subject['type'], 'target_id' => $subject['target'] ?? $facility, 'target_version' => $subject['version'],
        'before' => $version, 'after' => $version + 1, 'revision' => $revision,
      ]);
      return [$id, true];
    });
    if ($used) $key = null;
    return [$saved, 'attachments' . ledgerSuffix($back) . ($action === 'delete' ? '#attachments' : '#attachment-' . $saved)];
  } finally {
    if ($key !== null) discardAttachment($root, $key);
    fclose($lock);
  }
}
