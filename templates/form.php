<?php
declare(strict_types=1);

$fields = match ($page) {
  'setup' => ['token' => '初期設定用の一時認証情報'],
  'organization' => [
    'municipality' => '自治体名', 'department' => '所管部署',
    'admin' => '管理者のログイン名', 'staff' => '職員のログイン名',
    'grant' => 'この職員に上記の所管部署で次に選ぶ領域の台帳を閲覧・登録・編集する権限を付与する',
  ],
  'standard' => ['domain' => '利用領域と標準設定'],
  'confirm' => [],
  'activate' => ['login' => 'ログイン名', 'token' => '初回認証情報', 'password' => '新しいパスワード'],
  'login' => ['login' => 'ログイン名', 'password' => 'パスワード'],
  'new' => ['name' => $labelDomain . '名', 'department_id' => '所管部署'],
};
$submit = match ($page) {
  'setup' => '認証して開始', 'organization' => '標準設定へ', 'standard' => '確認へ',
  'confirm' => '初期設定を確定', 'activate' => 'パスワードを設定', 'login' => 'ログイン', 'new' => $labelDomain . 'を登録',
};
?>
<?php if ($page === 'new'): ?>
  <div class="alert" role="alert" tabindex="-1" hidden id="unknown">
    <p>保存結果がわかりません。再送前に登録状況を確認してください。</p>
    <a href="/?page=<?= html(LEDGERS[$domain]) ?>&amp;department_id=<?= html($v['fieldForm']['department'] ?? $input['department_id'] ?? '') ?>" target="_blank" rel="noopener">別のタブで<?= html($labelDomain) ?>一覧を確認</a>
  </div>
  <?php if (count($v['departments']) > 1): ?>
    <dialog id="department-change" class="sheet" aria-labelledby="switch-title">
      <h2 id="switch-title">所管部署の変更</h2>
      <p>入力を破棄して変更先の候補を読み直します。</p>
      <form method="dialog" class="actions">
        <button class="secondary" value="cancel" autofocus>キャンセル</button>
        <button value="switch">部署を変更</button>
      </form>
    </dialog>
  <?php endif ?>
<?php endif ?>
<form action="/?page=<?= html($page === 'new' ? $newPage : $page) ?>" method="post" class="fields">
  <?php csrfInput() ?>
  <?php if ($page === 'new'): ?>
    <h2>基本情報</h2>
    <?php foreach ($v['back'] as $key => $value): ?>
      <input type="hidden" name="<?= html($key) ?>" value="<?= html($value) ?>">
    <?php endforeach ?>
  <?php endif ?>
  <?php if ($page === 'confirm' || $page === 'new'): ?>
    <input type="hidden" name="key" value="<?= html($v['key']) ?>">
  <?php endif ?>
  <?php if ($page === 'setup'): ?>
    <p>導入担当者が発行から<?= intdiv(AUTH_TOKEN_SECONDS, 60) ?>分以内に一時認証情報を入力してください。最後に確定するまで自治体や職員は登録されません。</p>
    <?php if ($error?->status === 401): ?><p>期限切れの場合は一時認証情報を再発行してから開始してください。</p><?php endif ?>
  <?php elseif ($page === 'organization'): ?>
    <p>管理者と職員には別々のログイン名を指定します。管理者には台帳の権限を付与しません。</p>
  <?php elseif ($page === 'activate'): ?>
    <p class="info">初めて利用する本人が、受け取ったログイン名と初回認証情報でパスワードを設定します。設定後は新しいパスワードでログインしてください。</p>
    <p>初回認証情報は発行から<?= intdiv(AUTH_TOKEN_SECONDS, 60) ?>分以内に一度だけ使えます。期限が切れた場合は導入担当者に再発行を依頼してください。</p>
    <?php if ($error): ?><p>初回認証情報とパスワードは安全のため再入力してください。</p><?php endif ?>
  <?php elseif ($page === 'standard'): ?>
    <p>職員「<?= html($input['staff']) ?>」が「<?= html($input['department']) ?>」で台帳を閲覧・登録・編集する領域を選んでください。</p>
  <?php elseif ($page === 'confirm'): ?>
    <dl>
      <dt>自治体名</dt><dd><?= html($input['municipality']) ?></dd>
      <dt>所管部署</dt><dd><?= html($input['department']) ?></dd>
      <dt>利用領域</dt><dd><?= html($v['chosen']) ?></dd>
      <dt>管理者</dt><dd><?= html($input['admin']) ?>（台帳権限なし）</dd>
      <dt>職員</dt><dd><?= html($input['staff']) ?>（上記部署で<?= html($v['chosen']) ?>台帳を閲覧・登録・編集）</dd>
    </dl>
    <a href="/?page=organization">自治体と権限を修正する</a>
  <?php endif ?>
  <?php foreach ($fields as $name => $label):
    $choice = $name === 'grant';
    $invalid = $error?->field === $name;
    $hint = match ($name) {
      'admin', 'staff' => '半角英数字と . _ - で3～50文字',
      'municipality', 'department', 'name' => '100文字以内',
      'password' => $page === 'activate' ? '12文字以上、72バイト以内（日本語の多くは1文字3バイト）' : '',
      default => '',
    };
    $description = trim(($hint ? "hint-$name" : '') . ($invalid ? " error-$name" : ''));
    $value = $input[$name] ?? ($name === 'department_id' ? ($v['fieldForm']['department'] ?? '') : '');
    ?>
    <div class="<?= $choice ? 'choice' : 'field' ?>">
      <label for="<?= html($name) ?>"><?= html($label) ?><span class="required">必須</span></label>
      <?php if ($name === 'department_id' || $name === 'domain'): ?>
        <select
      <?php else: ?>
        <input
        <?php if ($choice): ?>
          type="checkbox" value="1"
          <?= $value === '1' ? 'checked' : '' ?>
        <?php elseif ($name === 'token'): ?>
          type="password" autocomplete="one-time-code"
        <?php elseif ($name === 'password'): ?>
          type="password" autocomplete="<?= $page === 'activate' ? 'new-password' : 'current-password' ?>"
        <?php else: ?>
          type="text" value="<?= html($value) ?>" autocomplete="<?= $name === 'login' ? 'username' : 'off' ?>"
        <?php endif ?>
      <?php endif ?>
        id="<?= html($name) ?>" name="<?= html($name) ?>" required
        <?php if ($invalid): ?>aria-invalid="true"<?php endif ?>
        <?php if ($description !== ''): ?>aria-describedby="<?= html($description) ?>"<?php endif ?>>
      <?php if ($name === 'department_id' || $name === 'domain'): ?>
          <?php $options = $name === 'domain' ? ['park' => '公園管理', 'facility' => '施設管理', 'both' => '公園管理と施設管理'] : $v['departments']; ?>
          <option value=""><?= $name === 'domain' ? '利用領域' : '所管部署' ?>を選択</option>
          <?php foreach ($options as $id => $department): ?>
            <option value="<?= html($id) ?>"<?= (string) $id === (string) $value ? ' selected' : '' ?>><?= html($department) ?></option>
          <?php endforeach ?>
        </select>
      <?php endif ?>
      <?php if ($hint !== ''): ?><small id="hint-<?= html($name) ?>"><?= html($hint) ?></small><?php endif ?>
      <?php if ($invalid): ?><strong class="invalid" id="error-<?= html($name) ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
    </div>
  <?php endforeach ?>
  <?php if ($page === 'standard' || $page === 'confirm'): ?>
    <section class="defaults">
      <h2><?= $page === 'standard' ? '選択できる標準設定' : '適用する標準設定' ?></h2>
      <?php if ($page === 'standard'): ?><p>以下は両領域の例です。次の画面で選んだ領域と共通の設定だけを確認できます。</p><?php endif ?>
      <p>管理区分と作業種別は共通です。詳細設定と既存台帳の移行は後から行えます。</p>
      <?php foreach ($v['types'] as $group): ?><p><?= html($group) ?></p><?php endforeach ?>
    </section>
  <?php endif ?>
  <?php if ($page === 'confirm'): ?>
    <p class="info">確定後は初期設定に戻れません。管理者と職員の初回認証情報を一度だけ表示します。本人に個別に渡す準備をしてください。応答が途切れたら、再送せず開始画面で確定結果を確認してください。</p>
    <div id="setup-unknown" class="alert" role="alert" tabindex="-1" hidden>
      <strong>初期設定の確定結果を確認できません。</strong>
      再送せず、<a href="/" target="_blank" rel="noopener">開始画面を開いて確認してください（別タブ）</a>。
      <ul>
        <li>ログイン画面が開いた場合は確定済みです。初回認証情報を受け取れなかった場合は、サーバー管理者に初回パスワードを設定していない方の分だけ再発行を依頼してください。</li>
        <li>初期設定が開いた場合は、開いた画面で設定を続けてください。</li>
      </ul>
    </div>
  <?php endif ?>
  <?php if ($page === 'new') require __DIR__ . '/ledger-attributes.php' ?>
  <?php if (isset($v['fieldForm'])): ?>
    <?php $fieldForm = $v['fieldForm']; require __DIR__ . '/fields-form.php' ?>
  <?php endif ?>
  <div class="actions">
    <?php if ($page === 'standard'): ?><a class="button secondary" href="/?page=organization">自治体と権限へ戻る</a>
    <?php elseif ($page === 'confirm'): ?><a class="button secondary" href="/?page=standard">標準設定へ戻る</a>
    <?php elseif ($page === 'new'): ?>
      <details class="discard">
        <summary>元の<?= html($labelDomain) ?>台帳に戻る</summary>
        <p>新規登録の入力を破棄し、元の検索条件と<?= isset($v['back']['back_id']) ? '選択（台帳ID ' . html($v['back']['back_id']) . '）' : '一覧' ?>に戻ります。</p>
        <a href="<?= html($v['cancel']) ?>">キャンセルして戻る</a>
      </details>
    <?php elseif ($page === 'activate'): ?><a class="button secondary" href="/?page=login">設定済みの方はログインへ</a>
    <?php endif ?>
    <button<?= $page === 'new' ? ' class="add"' : '' ?>><?= html($submit) ?></button>
  </div>
</form>
<?php if ($page === 'login'): ?>
  <p><a href="/?page=activate">初めての方はパスワードを設定</a></p>
  <p><a href="/?page=reset-password">設定済みのパスワードを忘れた場合</a></p>
<?php endif ?>
