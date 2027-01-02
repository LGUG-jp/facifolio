<?php
declare(strict_types=1);

const COLOR_THEMES = ['navy' => 'Navy', 'slate' => 'Slate', 'blue' => 'Blue', 'forest' => 'Forest', 'warm' => 'Warm'];
const COLOR_DEFAULTS = ['base' => 'navy', 'park' => '', 'facility' => '', 'version' => 0];

function colorPreferences(PDO $db, int $user): array
{
  try {
    $query = $db->prepare('SELECT base,park,facility,version FROM color_preferences WHERE user_id=?');
    $query->execute([$user]);
    $values = $query->fetch(PDO::FETCH_ASSOC);
  } catch (PDOException $error) {
    // 更新前の DB でも画面を表示する。書き込み時の失敗は呼出元に返す。
    if (($error->errorInfo[2] ?? '') !== 'no such table: color_preferences') throw $error;
    return COLOR_DEFAULTS;
  }
  if (!$values) return COLOR_DEFAULTS;
  foreach (['base', 'park', 'facility'] as $key) {
    if (!isset(COLOR_THEMES[$values[$key]])) $values[$key] = COLOR_DEFAULTS[$key];
  }
  return $values;
}

function saveColorPreferences(PDO $db, array $input): array
{
  return transaction($db, function () use ($db, $input) {
    $user = currentUser($db)['id'];
    $domains = availableDomains($db, $user);
    foreach (LEDGERS as $domain => $_) {
      if (!isset($domains[$domain]) && array_key_exists($domain, $input)) {
        throw new HttpError(403, '利用できない領域の配色は変更できません。再読み込みしてください。');
      }
    }
    $before = colorPreferences($db, $user);
    $after = $before;
    foreach (['base', ...array_keys($domains)] as $key) {
      $value = $input[$key] ?? null;
      if (!is_string($value) || (!isset(COLOR_THEMES[$value]) && ($key === 'base' || $value !== ''))) {
        throw new HttpError(422, '配色を選択してください。', $key);
      }
      $after[$key] = $value;
    }
    if (($input['version'] ?? null) !== (string) $before['version']) {
      throw new HttpError(409, '別の画面で配色設定が変更されました。再読み込みしてください。', reason: 'VERSION_CONFLICT');
    }
    ++$after['version'];
    $save = $db->prepare('INSERT INTO color_preferences(user_id,base,park,facility,version)
      VALUES (:user,:base,:park,:facility,:version)
      ON CONFLICT(user_id) DO UPDATE SET base=excluded.base,park=excluded.park,
        facility=excluded.facility,version=excluded.version');
    $save->execute(['user' => $user] + $after);
    if ($save->rowCount() !== 1) throw new RuntimeException('配色設定を保存できませんでした。');
    audit($db, $user, 'color.preferences', $user, compact('before', 'after'));
    return $after;
  });
}
