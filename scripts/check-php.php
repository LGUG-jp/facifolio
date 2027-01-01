<?php
declare(strict_types=1);

// PHP 標準の字句解析で直接呼び出す関数の存在を照合する。メソッド・動的呼出し・型推論は対象外。
$functions = [];
$calls = [];
foreach (array_slice($argv, 1) as $file) {
  $tokens = PhpToken::tokenize(file_get_contents($file), TOKEN_PARSE);
  $header = [];
  $previous = null;
  $before = null;
  foreach ($tokens as $token) {
    if ($token->isIgnorable()) {
      continue;
    }
    if (count($header) < 7) $header[] = $token->text;
    if ($previous?->id === T_STRING && $token->text === '(') {
      $name = $previous->text;
      if ($before?->id === T_FUNCTION) {
        $functions[strtolower($name)] = true;
      } elseif (!$before?->is([T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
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
