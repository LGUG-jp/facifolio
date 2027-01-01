<?php
declare(strict_types=1);

// PHP 標準の字句解析で直接呼び出す関数の存在と DB・HTTP の境界を照合する。動的呼出し・型推論は対象外。
$functions = [];
$calls = [];
foreach (array_slice($argv, 1) as $file) {
  $tokens = PhpToken::tokenize(file_get_contents($file), TOKEN_PARSE);
  $path = str_replace('\\', '/', substr(realpath($file), strlen(dirname(__DIR__)) + 1));
  $business = str_starts_with($path, 'src/') && !str_starts_with($path, 'src/http/');
  $application = preg_match('~^(src|public|bin|templates)/~', $path);
  $header = [];
  $previous = null;
  $before = null;
  foreach ($tokens as $token) {
    if ($token->isIgnorable()) {
      continue;
    }
    if (count($header) < 7) $header[] = $token->text;
    if ($business && $token->id === T_EXIT) {
      throw new RuntimeException("$file:$token->line: 業務処理では exit を使えません。");
    }
    if ($previous?->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && $token->text === '(') {
      $name = ltrim($previous->text, '\\');
      if ($application && $path !== 'src/database.php' && $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
          && strcasecmp($name, 'beginTransaction') === 0) {
        throw new RuntimeException("$file:$previous->line: 読取には readSnapshot、書込には transaction を使ってください。");
      }
      if ($before?->id === T_FUNCTION) {
        $functions[strtolower($name)] = true;
      } elseif (!$before?->is([T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
        if ($business && in_array(strtolower($name), ['header', 'http_response_code'], true)) {
          throw new RuntimeException("$file:$previous->line: $name は src/http/ で呼び出してください。");
        }
        $calls[$name] = "$file:$previous->line";
      }
    }
    $before = $previous;
    $previous = $token;
  }
  if ($header !== ['declare', '(', 'strict_types', '=', '1', ')', ';']) {
    throw new RuntimeException("$file: 先頭に declare(strict_types=1); が必要です。");
  }
}
if (!$calls || !$functions) {
  throw new RuntimeException('静的検査の対象がありません。');
}
foreach ($calls as $name => $location) {
  if (!isset($functions[strtolower($name)]) && !function_exists($name)) {
    throw new RuntimeException("$location: 未定義の関数 $name");
  }
}
echo '直接呼び出す関数 ', count($calls), " 種を確認しました\n";
