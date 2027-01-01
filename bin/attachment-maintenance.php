<?php
declare(strict_types=1);

function maintainAttachments(PDO $db, array $config, ?string $confirmation): bool
{
  $dir = $config['storage_path'];
  $path = $dir . '/.attachments.lock';
  $lock = is_link($path) ? false : fopen($path, 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "添付の排他を確保できません。書込みを止め、進行中の処理が終了してから再実行してください。\n");
    return false;
  }
  try {
    if (!verifyAttachmentVersions($db, $dir)) {
      fwrite(STDERR, "添付の参照切れまたは破損です。清掃せず、DB・設定・添付を同時点の整合バックアップから復元してください。\n");
      return false;
    }
    $reference = $db->prepare('SELECT 1 FROM attachment_versions WHERE storage_key = ?');
    $candidates = [];
    foreach (new DirectoryIterator($dir) as $file) {
      $name = $file->getFilename();
      if (!preg_match('/\A([0-9a-f]{32})\.(bin|png)(\.tmp)?\z/', $name, $match)
        || $file->isLink() || !$file->isFile()) {
        continue;
      }
      $reference->execute([$match[1]]);
      if (!$reference->fetchColumn()) {
        $candidates[] = $name;
      }
    }
    $reference->closeCursor();
    sort($candidates, SORT_STRING);
    echo '削除候補: ', count($candidates), " 件\n";
    $digest = hash_init('sha256', HASH_HMAC, $config['app_secret']);
    hash_update($digest, $config['db_path'] . "\0" . $dir . "\0");
    foreach ($candidates as $name) {
      echo $name, "\n";
      $hash = hash_file('sha256', $dir . '/' . $name);
      if ($hash === false) {
        throw new RuntimeException();
      }
      hash_update($digest, $name . $hash . "\0");
    }
    $token = hash_final($digest);
    if ($confirmation === null) {
      if ($candidates) {
        echo "削除する場合は候補を確認し、書込み停止中に --delete を指定してください。\n確認値: $token\n";
      }
      return true;
    }
    if (!$candidates || !hash_equals($token, $confirmation)) {
      fwrite(STDERR, "確認値または削除候補が変わりました。指定なしで再確認してください。\n");
      return false;
    }
    // 重い照合は書込みトランザクション外。削除直前の再確認から削除まで DB 更新を止める。
    transaction($db, static function () use ($reference, $candidates, $dir): void {
      foreach ($candidates as $name) {
        $path = $dir . '/' . $name;
        clearstatcache(true, $path);
        $reference->execute([substr($name, 0, 32)]);
        if ($reference->fetchColumn() || is_link($path) || !is_file($path) || !unlink($path)) {
          throw new RuntimeException();
        }
        echo "削除済み: $name\n";
      }
    });
    return true;
  } finally {
    fclose($lock);
  }
}

function verifyAttachmentVersions(PDO $db, string $dir): bool
{
  $valid = true;
  // 登録時の台帳と対象を照合する。移設・撤去や履歴の取消は参照切れではない。
  $unlinked = $db->query("SELECT a.id FROM attachments a WHERE NOT EXISTS (
    SELECT 1 FROM facilities f WHERE f.id=a.facility_id AND CASE a.target_type
      WHEN 'ledger' THEN a.target_id IS NULL
      WHEN 'equipment' THEN f.domain='park' AND EXISTS (
        SELECT 1 FROM equipments WHERE id=a.target_id AND facility_id=f.id)
      WHEN 'inspection' THEN f.domain='park' AND EXISTS (
        SELECT 1 FROM inspections WHERE id=a.target_id AND facility_id=f.id)
      WHEN 'work_log' THEN f.domain='park' AND EXISTS (
        SELECT 1 FROM work_logs WHERE id=a.target_id AND facility_id=f.id)
      WHEN 'repair_before' THEN EXISTS (SELECT 1 FROM repairs WHERE id=a.target_id AND facility_id=f.id)
      WHEN 'repair_after' THEN EXISTS (SELECT 1 FROM repairs WHERE id=a.target_id AND facility_id=f.id)
    END)");
  foreach ($unlinked as $row) {
    fwrite(STDERR, "添付 ID {$row['id']}: 台帳と添付対象の対応が不正です。\n");
    $valid = false;
  }
  $missing = $db->query('SELECT a.id FROM attachments a LEFT JOIN attachment_versions v ON v.attachment_id = a.id
    GROUP BY a.id HAVING count(v.revision) <> a.current_revision OR max(v.revision) <> a.current_revision');
  foreach ($missing as $row) {
    fwrite(STDERR, "添付 ID {$row['id']}: 版の対応が不正です。\n");
    $valid = false;
  }
  $versions = $db->query('SELECT attachment_id, revision, storage_key, size_bytes, sha256, thumbnail_sha256, mime_type FROM attachment_versions');
  foreach ($versions as $version) {
    $key = $version['storage_key'];
    $label = "添付 ID {$version['attachment_id']} 第{$version['revision']}版";
    $original = $dir . '/' . $key . '.bin';
    if (!preg_match('/\A[0-9a-f]{32}\z/', $key) || is_link($original) || !is_file($original)
      || filesize($original) !== $version['size_bytes'] || hash_file('sha256', $original) !== $version['sha256']) {
      fwrite(STDERR, "$label: 原本の欠落または破損です。\n");
      $valid = false;
      continue;
    }
    if ($version['mime_type'] !== 'application/pdf') {
      $thumbnail = $dir . '/' . $key . '.png';
      $size = !is_link($thumbnail) && is_file($thumbnail) ? @getimagesize($thumbnail) : false;
      if (!$size || $size[2] !== IMAGETYPE_PNG || max($size[0], $size[1]) > 320
          || hash_file('sha256', $thumbnail) !== $version['thumbnail_sha256'] || !@imagecreatefrompng($thumbnail)) {
        fwrite(STDERR, "$label: 縮小画像の欠落または破損です。\n");
        $valid = false;
      }
    }
  }
  return $valid;
}
