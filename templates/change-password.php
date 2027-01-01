<?php
declare(strict_types=1);

$reset = $page === 'reset-password';
$credentials = $reset ? [
  'login' => ['ログイン名', 'username'],
  'token' => ['再設定用の一時認証情報', 'one-time-code'],
] : ['current_password' => ['現在のパスワード', 'current-password']];
$credentials['password'] = ['新しいパスワード', 'new-password'];
$credentials['confirmation'] = ['新しいパスワード（確認）', 'new-password'];
?>
<?php if (!$reset): ?>
  <p class="info">この端末を含むすべての端末からログアウトします。変更する前に、ほかの画面の作業を保存してください。</p>
  <p>変更後は新しいパスワードでログインしてください。</p>
<?php endif ?>
<?php if ($error): ?><p>安全のため、<?= $reset ? '一時認証情報と' : '' ?>パスワードは再入力してください。</p><?php endif ?>
<div id="setup-unknown" class="alert" role="alert" tabindex="-1" hidden>処理結果が分かりません。再送せず、ログイン画面で変更結果を確認してください。</div>
<form action="/?page=<?= html($page) ?>" method="post" class="fields" data-credential>
  <?php csrfInput() ?>
  <?php if (!$reset): ?>
    <div class="field">
      <label for="account-login">ログイン名</label>
      <input id="account-login" type="text" autocomplete="username" readonly value="<?= html($v['user']['login']) ?>">
    </div>
  <?php endif ?>
  <?php foreach ($credentials as $name => [$label, $autocomplete]):
    $invalid = $error?->field === $name;
    $description = trim(($name === 'password' ? 'hint-password' : '') . ($invalid ? " error-$name" : ''));
    ?>
    <div class="field">
      <label for="<?= html($name) ?>"><?= html($label) ?><span class="required">必須</span></label>
      <input id="<?= html($name) ?>" name="<?= html($name) ?>" required autocomplete="<?= html($autocomplete) ?>"
        <?php if ($name === 'login'): ?>type="text" maxlength="50" value="<?= html(is_string($input['login'] ?? null) ? $input['login'] : '') ?>"
        <?php else: ?>type="password"<?php endif ?>
        <?php if ($invalid): ?>aria-invalid="true"<?php endif ?>
        <?php if ($description !== ''): ?>aria-describedby="<?= html($description) ?>"<?php endif ?>>
      <?php if ($name === 'password'): ?>
        <small id="hint-password">12文字以上、72バイト以内（日本語の多くは1文字3バイト）。<?= $reset ? '' : '現在とは異なるパスワードを入力してください。' ?></small>
      <?php endif ?>
      <?php if ($invalid): ?><strong class="invalid" id="error-<?= html($name) ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
    </div>
  <?php endforeach ?>
  <div class="actions">
    <a class="button secondary" href="/?page=<?= $reset ? 'login' : 'domains' ?>"><?= $reset ? 'ログインへ戻る' : '利用領域に戻る' ?></a>
    <button type="submit"><?= $reset ? 'パスワードを再設定' : 'パスワードを変更' ?></button>
  </div>
</form>
