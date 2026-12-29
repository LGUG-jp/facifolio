<?php
declare(strict_types=1);

const ATTACHMENT_KINDS = ['photo' => '写真', 'drawing' => '図面'];

function attachmentContext(PDO $db, int $user, array $input, string $action = 'view'): array
{
  $unit = positiveId($input['department_id'] ?? '');
  $role = domainAccess($db, $user, 'park', 'attachment')[$unit]['role'] ?? null;
  if (!$role) throw new HttpError(404, '対象が見つかりません。');
  $park = findPark($db, $unit, positiveId($input['id'] ?? ''));
  $write = $role === 'staff' && $park['status'] !== 'retired';
  $grant = $db->prepare('SELECT 1 FROM attachment_delete_grants WHERE user_id=? AND department_id=?');
  $grant->execute([$user, $unit]);
  $remove = $write && $grant->fetchColumn();
  if ($action !== 'view' && (!$write || (!$remove && in_array($action, ['delete', 'restore'], true)))) {
    throw new HttpError(403, 'この添付操作は許可されていません。');
  }
  return compact('park', 'write', 'remove');
}

function attachmentRecord(PDO $db, int $park, int $id, bool $allowDeleted = false): array
{
  $query = $db->prepare('SELECT a.*,v.original_filename,v.storage_key,v.mime_type,v.size_bytes,v.sha256,v.thumbnail_sha256
    FROM attachments a JOIN attachment_versions v ON v.attachment_id=a.id AND v.revision=a.current_revision
    WHERE a.id=? AND a.facility_id=? AND (a.deleted_at IS NULL OR CAST(? AS INTEGER)=1)');
  $query->execute([$id, $park, (int) $allowDeleted]);
  return $query->fetch() ?: throw new HttpError(404, '対象が見つかりません。');
}

// 呼出元で閲覧を許可した公園の現行版だけを返す。削除済みは復元権限を確認した管理画面に限る。
function attachmentRows(PDO $db, int $park, bool $deleted): array
{
  $query = $db->prepare('SELECT a.id,a.attachment_kind,a.version,a.current_revision,a.deleted_at,a.delete_reason,
      v.original_filename,v.mime_type,v.size_bytes,v.created_at
    FROM attachments a JOIN attachment_versions v ON v.attachment_id=a.id AND v.revision=a.current_revision
    WHERE a.facility_id=? AND a.deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . ' ORDER BY a.id DESC');
  $query->execute([$park]);
  return $query->fetchAll();
}

function attachmentPage(PDO $db, array &$view, array $input): void
{
  $context = attachmentContext($db, $view['user']['id'], $input);
  $deleted = ($input['deleted'] ?? '') === '1';
  if ($deleted && !$context['remove']) throw new HttpError(403, '削除済みの添付を確認する権限がありません。');
  $view['attachments'] = $context + parkLedgerReturn($input, $context['park']['department_id']) + [
    'rows' => attachmentRows($db, $context['park']['id'], $deleted), 'deleted' => $deleted, 'limits' => attachmentLimits($db),
    'saved' => $_SESSION['attachment_saved'] ?? null,
  ];
  unset($_SESSION['attachment_saved']);
}

function downloadAttachment(PDO $db, string $root, array $input): never
{
  [$stream, $type, $disposition, $hash] = transaction($db, function () use ($db, $root, $input) {
    $user = currentUser($db)['id'];
    $park = attachmentContext($db, $user, $input)['park'];
    $row = attachmentRecord($db, $park['id'], positiveId($input['attachment_id'] ?? ''));
    $thumbnail = $input['file'] === 'thumbnail';
    if (($thumbnail && $row['mime_type'] === 'application/pdf') || (!$thumbnail && $input['file'] !== 'original')) {
      throw new HttpError(404, '対象が見つかりません。');
    }
    if (isset($input['revision']) && $input['revision'] !== (string) $row['current_revision']) {
      throw new HttpError(409, '原本が差し替えられました。公園の添付一覧を再読込してください。', reason: 'VERSION_CONFLICT');
    }
    $path = attachmentPath($root, $row['storage_key'], $thumbnail);
    if (is_link($path) || !is_file($path) || !($stream = fopen($path, 'rb'))) {
      throw new RuntimeException('添付の実体を確認してください。');
    }
    if (!$thumbnail) {
      audit($db, $user, 'attachment.download', $row['id'], [
        'facility_id' => $park['id'], 'department_id' => $park['department_id'], 'revision' => $row['current_revision'],
        'purpose' => '公園台帳の原本確認', 'count' => 1,
      ]);
    }
    return [$stream, $thumbnail ? 'image/png' : $row['mime_type'], $thumbnail ? 'inline' :
      "attachment; filename*=UTF-8''" . rawurlencode($row['original_filename']), $thumbnail ? $row['thumbnail_sha256'] : $row['sha256']];
  });
  session_write_close();
  // 開いた実体を照合し、復元時のファイル取り違えを配信しない。大きい原本の読取りは書込ロック外。
  $digest = hash_init('sha256');
  hash_update_stream($digest, $stream);
  if (hash_final($digest) !== $hash || !rewind($stream)) throw new RuntimeException('添付の内容が一致しません。');
  header('Content-Type: ' . $type);
  header('Content-Disposition: ' . $disposition);
  header('Content-Length: ' . fstat($stream)['size']);
  fpassthru($stream);
  exit;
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
  if ($bytes > $limit) throw new HttpError(422, ATTACHMENT_KINDS[$kind] . "は{$limit}バイト以下にしてください。", 'file');
}

function saveAttachment(PDO $db, string $root, array $input, array $file): array
{
  $action = $input['action'] ?? '';
  if (!in_array($action, ['create', 'replace', 'delete', 'restore'], true)) throw new HttpError(400, '操作を確認してください。');
  $user = currentUser($db, true)['id'];
  $context = attachmentContext($db, $user, $input, $action);
  $park = $context['park'];
  $facility = $park['id'];
  $unit = $park['department_id'];
  $back = parkLedgerReturn($input, $unit)['back'];
  $id = $action === 'create' ? null : positiveId($input['attachment_id'] ?? '');
  $version = $id ? positiveId($input['version'] ?? '') : 0;
  $kind = $id ? attachmentRecord($db, $facility, $id, $context['remove'])['attachment_kind'] : ($input['attachment_kind'] ?? '');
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
    $hash = hash('sha256', json_encode([$facility, $action, $id, $version, $kind, $reason, $meta], JSON_THROW_ON_ERROR));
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
      $id, $version, $kind, $key, $meta, $reason, $thumbnailHash) {
      if (currentUser($db)['id'] !== $user) throw new HttpError(401, '再ログインしてください。');
      $context = attachmentContext($db, $user, $input, $action);
      $prior = attachmentReceipt($db, $scope, $hash);
      if ($prior !== null) {
        attachmentRecord($db, $facility, $prior, $context['remove']);
        return [$prior, false];
      }
      $old = $id ? attachmentRecord($db, $facility, $id, $context['remove']) : null;
      $now = nowJst();
      if ($old && ($old['version'] !== $version || ($old['deleted_at'] !== null) !== ($action === 'restore'))) {
        throw new HttpError(409, '添付の状態が変わりました。最新の一覧を確認してください。', reason: 'VERSION_CONFLICT',
          latest: ['version' => $old['version'], 'deleted' => $old['deleted_at'] !== null, 'filename' => $old['original_filename']]);
      }
      $revision = $old['current_revision'] ?? 0;
      if ($action === 'create') {
        $insert = $db->prepare('INSERT INTO attachments(facility_id,attachment_kind,version,current_revision,created_by,created_at) VALUES(?,?,1,1,?,?)');
        $insert->execute([$facility, $kind, $user, $now]);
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
