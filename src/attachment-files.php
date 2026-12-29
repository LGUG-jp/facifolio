<?php
declare(strict_types=1);

function inspectAttachment(array $file, string $kind): array
{
  $path = $file['tmp_name'] ?? null;
  $name = $file['name'] ?? null;
  if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
    throw new HttpError(422, 'ファイルを受信できませんでした。容量を確認し、再度選択してください。', 'file');
  }
  if (!is_string($name) || strlen($name) > 255 || ($file['full_path'] ?? $name) !== $name
      || !preg_match('~\A(?![. ])[^\p{Cc}\p{Cf}<>:"/\\\\|?*]+\.[a-zA-Z]+\z~u', $name)
      || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])\./i', $name)) {
    throw new HttpError(422, 'ファイル名を確認してください。パスや制御文字は使えません。', 'file');
  }
  $size = filesize($path);
  if (!$size || $size !== ($file['size'] ?? null)) {
    throw new HttpError(422, '空または受信が不完全なファイルは登録できません。', 'file');
  }
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
  $expected = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
    'jpeg', 'jpg' => 'image/jpeg',
    'png' => 'image/png',
    'pdf' => $kind === 'drawing' ? 'application/pdf' : null,
    default => null,
  };
  if (!in_array($kind, ['photo', 'drawing'], true) || $mime !== $expected) {
    throw new HttpError(422, '拡張子と内容を確認してください。写真はJPEG・PNG、図面はPDF・JPEG・PNGのみです。', 'file');
  }
  if ($mime === 'application/pdf') {
    checkAttachmentPdf($path, $size);
  } else {
    $end = $mime === 'image/jpeg' ? "\xff\xd9" : "\0\0\0\0IEND\xae\x42\x60\x82";
    if ($size < strlen($end) || file_get_contents($path, false, null, -strlen($end)) !== $end) {
      throw new HttpError(422, '画像の末尾が不正です。', 'file');
    }
    attachmentImageSize($path, $mime);
  }
  $hash = hash_file('sha256', $path);
  if ($hash === false) throw new RuntimeException('添付の読取りに失敗しました。');
  return ['original_filename' => $name, 'mime_type' => $mime, 'size_bytes' => $size, 'sha256' => $hash];
}

// 本文全体を展開せず、最終更新の相互参照表または相互参照ストリームを確認する。
function checkAttachmentPdf(string $path, int $size): void
{
  $head = file_get_contents($path, false, null, 0, 65536);
  $tail = file_get_contents($path, false, null, max(0, $size - 1024));
  if (!preg_match('/\A%PDF-(?:1\.[0-7]|2\.0)[\r\n]/', $head)
      || !preg_match('/\s\d+\s+\d+\s+obj\b/', $head)
      || !preg_match('/\sstartxref\s+(\d+)\s+%%EOF\s*\z/', $tail, $match)
      || (int)$match[1] >= $size) {
    throw new HttpError(422, 'PDFの構造を確認できません。', 'file');
  }
  $xref = file_get_contents($path, false, null, (int)$match[1], 4096);
  if (!preg_match('/\Axref\s+\d+\s+\d+\s/', $xref)
      && !preg_match('~\A\d+\s+\d+\s+obj\s*<<.*?/Type\s*/XRef\b~s', $xref)) {
    throw new HttpError(422, 'PDFの相互参照情報が不正です。', 'file');
  }
}

function attachmentImageSize(string $path, string $mime): array
{
  $info = @getimagesize($path);
  if (!$info || $info['mime'] !== $mime || !$info[0] || !$info[1]) {
    throw new HttpError(422, '画像の形式や寸法を確認できません。', 'file');
  }
  [$width, $height] = $info;
  // GDの展開領域と作業領域に加え、縮小・保存・後続のDB処理用に余裕を残す。
  $limit = ini_parse_quantity(ini_get('memory_limit'));
  $pixels = $width * $height;
  if (max($width, $height) > 16384 || $pixels > 24000000
      || ($limit > 0 && $limit - memory_get_usage(true) < $pixels * 8 + 16 * 1024 * 1024)) {
    throw new HttpError(422, '画像が大きすぎます。解像度を下げてください。', 'file');
  }
  return [$width, $height];
}

function writeAttachmentThumbnail(string $path, string $mime, string $target): void
{
  [$width, $height] = attachmentImageSize($path, $mime);
  $image = $mime === 'image/png' ? @imagecreatefrompng($path) : @imagecreatefromjpeg($path);
  if (!$image || imagesx($image) !== $width || imagesy($image) !== $height) {
    throw new HttpError(422, '画像を読み込めません。破損していないか確認してください。', 'file');
  }
  $scale = min(1, 320 / max($width, $height));
  $w = max(1, (int)round($width * $scale));
  $h = max(1, (int)round($height * $scale));
  $thumb = imagecreatetruecolor($w, $h);
  imagealphablending($thumb, false);
  imagesavealpha($thumb, true);
  if (!imagecopyresampled($thumb, $image, 0, 0, 0, 0, $w, $h, $width, $height)
      || !@imagepng($thumb, $target) || !@imagecreatefrompng($target)) {
    throw new RuntimeException('縮小画像を保存できません。');
  }
}

function attachmentPath(string $root, string $key, bool $thumbnail): string
{
  if (!preg_match('/\A[a-f0-9]{32}\z/', $key)) throw new RuntimeException('添付の保存キーが不正です。');
  return $root . DIRECTORY_SEPARATOR . $key . ($thumbnail ? '.png' : '.bin');
}

function placeAttachment(string $root, array $file, array $meta): string
{
  $key = bin2hex(random_bytes(16));
  $original = attachmentPath($root, $key, false);
  $thumb = attachmentPath($root, $key, true);
  $image = $meta['mime_type'] !== 'application/pdf';
  foreach ([$original, $thumb, "$original.tmp", "$thumb.tmp"] as $path) {
    if (file_exists($path) || is_link($path)) throw new RuntimeException('添付の保存先が重複しました。');
  }
  // 受信先が別ボリュームでも、正式配置は非公開領域内のリネームで行う。
  try {
    if (!@move_uploaded_file($file['tmp_name'], "$original.tmp")
        || filesize("$original.tmp") !== $meta['size_bytes']
        || hash_file('sha256', "$original.tmp") !== $meta['sha256']) {
      throw new RuntimeException('添付を一時保存できません。');
    }
    if ($image) writeAttachmentThumbnail("$original.tmp", $meta['mime_type'], "$thumb.tmp");
    if (!@rename("$original.tmp", $original) || ($image && !@rename("$thumb.tmp", $thumb))) {
      throw new RuntimeException('添付を保存できません。');
    }
    return $key;
  } catch (Throwable $error) {
    discardAttachment($root, $key);
    throw $error;
  }
}

function discardAttachment(string $root, string $key): void
{
  foreach ([false, true] as $thumbnail) {
    $path = attachmentPath($root, $key, $thumbnail);
    foreach ([$path, "$path.tmp"] as $candidate) {
      if (is_file($candidate) && !@unlink($candidate)) error_log('添付の未確定ファイルを削除できません。保守点検が必要です。');
    }
  }
}
