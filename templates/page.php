<?php
declare(strict_types=1);

function html(string|int $value): string
{
  return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfInput(): void
{
  ?>
  <input type="hidden" name="csrf" value="<?= html(csrfToken()) ?>">
  <?php
}

function managementLinks(array $v): void
{
  ?>
  <nav aria-label="管理設定" class="management">
    <section>
      <h2>自治体の基本設定</h2>
      <a href="/?page=domain-settings">領域・部署と権限</a>
      <?php if ($v['masterSettings']): ?><a href="/?page=master-settings">分類と追加項目</a><?php endif ?>
      <?php if ($v['equipmentSettings']): ?><a href="/?page=equipment-settings">設備種別・移設・原資料確認</a><?php endif ?>
      <a href="/?page=attachment-settings">写真・図面の容量と権限</a>
    </section>
    <section>
      <h2>業務別の権限</h2>
      <a href="/?page=csv-settings">台帳のCSV登録・更新・出力</a>
      <?php if ($v['workSettings']): ?><a href="/?page=work-settings">作業日誌</a><?php endif ?>
      <a href="/?page=repair-grants">修繕履歴・光熱費の原資料確認等</a>
      <?php if ($v['utilitySettings']): ?><a href="/?page=utility-settings">光熱費の一括登録</a><?php endif ?>
    </section>
  </nav>
  <?php
}

function renderPage(string $page, array $v): void
{
  $domain = $v['domain'] ?? 'park';
  $labelDomain = DOMAIN_NAMES[$domain];
  $listPage = LEDGERS[$domain];
  $newPage = $domain === 'park' ? 'new' : 'facility-new';
  $editPage = $domain === 'park' ? 'edit' : 'facility-edit';
  $steps = ['setup' => '開始認証', 'organization' => '自治体と権限', 'standard' => '標準設定', 'confirm' => '確認と確定'];
  $hasReceipt = $page === 'error' && (isset($v['submittedName']) || !empty($v['submitted']) || isset($v['submittedCsv']));
  $title = match ($page) {
    'complete' => '初期設定が完了しました',
    'activate' => '初回パスワード設定',
    'login' => 'ログイン',
    'parks' => $v['department'] === '' ? '利用権限のご案内' : $labelDomain . '台帳',
    'domains' => $v['domains'] ? '利用領域を選択' : '利用権限のご案内',
    'domain-settings' => '領域・部署と権限の設定',
    'history' => $labelDomain . '台帳の年度別登録履歴',
    'new' => $labelDomain . 'の登録',
    'edit' => $labelDomain . '名・属性の編集',
    'master-settings' => '分類と追加項目の設定',
    'sharing' => '設定の共有',
    'fields' => '台帳の分類と追加項目',
    'equipment-batch' => '設備の一括登録',
    'work-log' => isset($v['log']) ? '作業日誌の訂正・取消' : '日誌を登録',
    'work-history' => '作業履歴・集計',
    'work-summary' => '所管の作業日誌集計',
    'repair-grants' => '台帳・年度ごとの権限設定',
    'repairs' => $labelDomain . 'の修繕履歴',
    'utility' => $labelDomain . 'の光熱費契約',
    'utility-batch' => $labelDomain . 'の光熱費の月次一括入力',
    'utility-summary' => $labelDomain . 'の光熱費の年度集計・前年同月比較',
    'utility-settings' => '光熱費の一括新規登録権限',
    'attachments' => '公園の写真・図面',
    'attachment-settings' => '写真・図面の容量と削除・復元権限',
    'inspections' => '点検を登録',
    'inspection-coverage' => '所管の点検率と未点検一覧',
    'inspection-history' => '点検履歴',
    'park-report' => $labelDomain . '台帳から帳票用CSVを出力',
    'park-csv' => $v['csvCreate'] ? $labelDomain . 'をCSVで新規登録' : '公園の追加項目をCSVで更新',
    'csv-settings' => '台帳のCSV新規登録・更新・出力権限',
    'work-settings' => '作業日誌の権限設定',
    'equipment-settings' => !isset($v['settings']['targets']['grant']) ? '原資料確認の設定'
      : (isset($v['settings']['targets']['confirmation-grant']) ? '設備種別・移設・原資料確認の設定' : '設備種別・移設の設定'),
    'equipment-type' => $v['typeState']['type'] === null ? '設備種別の追加' : '設備種別の編集',
    'equipment' => match ($v['mode']) {
      'new' => '設備の新設登録', 'incoming' => '移設元を記録しない移設登録', 'move' => '別の公園へ移設',
    },
    'error' => match (true) {
      isset($v['retry']) => '処理結果と再試行',
      $v['error']->status === 401 => '認証が必要です',
      $v['error']->status === 403 => 'この操作は許可されていません',
      $v['error']->status === 500 => '処理結果を確認してください',
      default => '処理を完了できませんでした',
    },
    default => '初期設定：' . $steps[$page],
  };
  $ledger = $page === 'parks' && $v['department'] !== '';
  $management = in_array($page, ['parks', 'domains'], true) && canManageDomains($v['user']);
  $hasAccount = $page !== 'error' && $v['user'] !== null;
  $error = $v['error'];
  $onboarding = isset($steps[$page]) || $page === 'complete' || $page === 'activate';
  $input = $v['input'];
  $grantPage = in_array($page, ['equipment-settings', 'work-settings', 'csv-settings', 'utility-settings', 'repair-grants', 'attachment-settings'], true);
  $ledgerForm = in_array($page, ['new', 'edit'], true)
    || ($page === 'fields' && $v['fields']['entity'] === 'facility');
  if ($ledger && $v['canCreate']) {
    $newLink = '/?' . http_build_query([
      'page' => $newPage, 'department_id' => $v['departmentId'], 'back_department' => $v['departmentId'],
      'back_id' => $v['selected']['id'] ?? null, 'q' => $error ? '' : $v['q'],
    ] + $v['backFilters'], '', '&', PHP_QUERY_RFC3986);
  }
  ?>
<!doctype html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= html($title) ?> | FaciFolio</title>
  <link rel="icon" type="image/svg+xml" href="/assets/brand/FaciFolio-A5-favicon.svg">
  <?php if ($onboarding): ?>
    <link rel="stylesheet" href="/assets/setup.css">
    <script src="/assets/setup.js" defer></script>
  <?php endif ?>
  <link rel="stylesheet" href="/assets/tokens.css">
  <link rel="stylesheet" href="/assets/controls.css">
  <?php if ($page === 'sharing'): ?>
    <link rel="stylesheet" href="/assets/sharing.css">
    <script src="/assets/sharing.js" defer></script>
  <?php endif ?>
  <?php if ($page === 'history'): ?><link rel="stylesheet" href="/assets/history.css"><?php endif ?>
  <link rel="stylesheet" href="/assets/app.css">
  <?php if ($ledgerForm): ?><link rel="stylesheet" href="/assets/ledger-form.css"><?php endif ?>
  <?php if ($page === 'park-report'): ?><link rel="stylesheet" href="/assets/park-report.css"><script src="/assets/park-report.js" defer></script><?php endif ?>
  <?php if ($page === 'domain-settings'): ?><script src="/assets/domain-settings.js" defer></script><?php endif ?>
  <?php if ($page === 'domain-settings'): ?><link rel="stylesheet" href="/assets/domain-settings.css"><?php endif ?>
  <?php if ($page === 'work-log'): ?>
    <link rel="stylesheet" href="/assets/work-log.css">
    <script src="/assets/work-log.js" defer></script>
  <?php elseif ($page === 'work-history' || $page === 'work-summary'): ?>
    <link rel="stylesheet" href="/assets/work-history.css">
    <?php if ($page === 'work-history'): ?><script src="/assets/work-history.js" defer></script><?php endif ?>
  <?php endif ?>
  <?php if ($page === 'repairs'): ?>
    <link rel="stylesheet" href="/assets/repairs.css">
    <script src="/assets/repairs.js" defer></script>
  <?php endif ?>
  <?php if (in_array($page, ['inspections', 'inspection-history', 'inspection-coverage'], true)): ?><link rel="stylesheet" href="/assets/inspections.css"><?php endif ?>
  <?php if ($page === 'inspections'): ?><script src="/assets/inspections.js" defer></script><?php endif ?>
  <?php if ($hasAccount): ?><script src="/assets/header.js" defer></script><?php endif ?>
  <?php if ($ledger): ?><script src="/assets/ledger.js" defer></script><?php endif ?>
  <?php if ($grantPage || $page === 'equipment-type'): ?>
    <link rel="stylesheet" href="/assets/operation-grants.css">
    <script src="/assets/operation-grants.js" defer></script>
  <?php endif ?>
  <?php if ($page === 'equipment'): ?><link rel="stylesheet" href="/assets/equipment-entry.css"><?php endif ?>
  <?php if ($page === 'equipment'): ?><script src="/assets/equipment.js" defer></script><?php endif ?>
  <?php if ($page === 'park-csv'): ?><link rel="stylesheet" href="/assets/park-csv.css"><?php endif ?>
  <?php if ($page === 'park-csv'): ?><script src="/assets/park-csv.js" defer></script><?php endif ?>
  <?php if ($page === 'equipment-batch'): ?><link rel="stylesheet" href="/assets/equipment-batch.css"><?php endif ?>
  <?php if ($page === 'equipment-batch'): ?><script src="/assets/equipment-batch.js" defer></script><?php endif ?>
  <?php if ($page === 'utility-batch'): ?><link rel="stylesheet" href="/assets/utility-batch.css"><?php endif ?>
  <?php if ($page === 'utility-batch'): ?><script src="/assets/utility-batch.js" defer></script><?php endif ?>
  <?php if ($page === 'utility'): ?><link rel="stylesheet" href="/assets/utility.css"><script src="/assets/utility.js" defer></script><?php endif ?>
  <?php if ($page === 'utility-summary'): ?><link rel="stylesheet" href="/assets/utility-summary.css"><?php endif ?>
  <?php if ($page === 'master-settings'): ?><link rel="stylesheet" href="/assets/master-settings.css"><?php endif ?>
  <?php if (in_array($page, ['new', 'equipment', 'fields'], true)): ?><script src="/assets/fields.js" defer></script><?php endif ?>
  <?php if (isset($v['preview'])): ?><script src="/assets/equipment-type.js" defer></script><?php endif ?>
  <?php // edit.js はエラー応答の body だけを差し替えるため、送信元でも読み込む。 ?>
  <?php if ($page === 'error' || in_array($page, ['edit', 'equipment', 'fields', 'new', 'facility-new', 'facility-edit', 'park-csv', 'facility-csv'], true)): ?><link rel="stylesheet" href="/assets/recovery.css"><?php endif ?>
  <?php if ($page === 'attachments'): ?><link rel="stylesheet" href="/assets/attachments.css"><?php endif ?>
  <?php if (in_array($v['retryPage'] ?? $page, ['edit', 'equipment', 'fields', 'new', 'facility-new', 'facility-edit', 'park-csv', 'facility-csv', 'utility', 'attachments'], true)): ?><script src="/assets/edit.js" defer></script><?php endif ?>
</head>
<body class="ff-app<?= $page === 'login' ? ' sign-in' : '' ?>">
  <a class="skip" href="#main">本文へ移動</a>
  <header<?= $hasAccount ? ' class="app-bar"' : '' ?>>
    <?php if ($ledger): ?>
      <button type="button" class="secondary" id="menu-toggle" aria-label="メニュー" aria-controls="ledger-menu" hidden>
        <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-menu"/></svg>
      </button>
    <?php endif ?>
    <picture class="brand">
      <?php if ($hasAccount): ?><source media="(max-width: 44rem)" srcset="/assets/brand/FaciFolio-A5-favicon.svg" width="32" height="32"><?php endif ?>
      <img src="/assets/brand/FaciFolio-A5-<?= $page === 'login' ? 'light' : 'dark' ?>.svg" width="267" height="60" alt="FaciFolio">
    </picture>
    <?php if ($page === 'login'): ?>
      <span class="brand-caption">公園・施設管理システム</span>
    <?php endif ?>
    <?php if ($v['municipality'] !== ''): ?>
      <span class="municipality"><?= html($v['municipality']) ?></span>
    <?php endif ?>
    <?php if ($ledger): ?>
      <?php $otherDomains = array_diff_key($v['domains'], [$domain => true]); ?>
      <?php $canSwitch = $otherDomains || count($v['departments']) > 1; ?>
      <?php if ($canSwitch): ?><button type="button" class="secondary bar-trigger" id="scope-toggle" popovertarget="scope-options"><?php endif ?>
      <span class="current-scope">
        <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-<?= html($domain) ?>"/></svg>
        <span class="bar-label"><?= html($v['department']) ?></span>
        <span class="domain-name"><?= html($labelDomain) ?></span>
      </span>
      <?php if ($canSwitch): ?>
        </button>
        <div id="scope-options" class="ff-guide bar-panel" popover>
          <small>現在の所管・領域</small>
          <strong><?= html($v['department']) ?> ／ <?= html($labelDomain) ?>管理</strong>
          <?php if (count($v['departments']) > 1): ?>
            <h2>部署を切り替え</h2>
            <?php foreach ($v['departments'] as $id => $name): ?>
              <?php if ($id !== $v['departmentId']): ?>
                <a href="/?page=<?= html($listPage) ?>&amp;department_id=<?= html($id) ?>"><?= html($name) ?></a>
              <?php endif ?>
            <?php endforeach ?>
          <?php endif ?>
          <?php foreach ($otherDomains as $other => $url): ?>
            <h2>領域を切り替え</h2>
            <a href="/?page=<?= html($url) ?>">
              <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-<?= html($other) ?>"/></svg>
              <?= html(DOMAIN_NAMES[$other]) ?>管理に切り替え
            </a>
          <?php endforeach ?>
        </div>
      <?php endif ?>
    <?php endif ?>
    <?php if ($ledger && $management): ?>
      <button type="button" class="secondary bar-trigger" id="settings-toggle" popovertarget="settings-options">管理設定</button>
      <div id="settings-options" class="ff-guide bar-panel" popover>
        <?php managementLinks($v) ?>
      </div>
    <?php endif ?>
    <?php if ($hasAccount): ?>
      <button type="button" class="secondary bar-trigger" id="account-toggle" popovertarget="account-options"
        aria-label="アカウント：<?= html($v['user']['login']) ?>">
        <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-account"/></svg>
        <span class="bar-label"><?= html($v['user']['login']) ?></span>
      </button>
      <form id="account-options" class="account ff-guide bar-panel" popover action="/?page=logout" method="post">
        <?php csrfInput() ?>
        <small>ログイン名</small>
        <strong><?= html($v['user']['login']) ?></strong>
        <?php if ($v['municipality'] !== ''): ?><p><?= html($v['municipality']) ?></p><?php endif ?>
        <h2>所属部署</h2>
        <?= $v['accountDepartments'] ? html(implode('、', $v['accountDepartments'])) : '利用できる部署なし' ?>
        <?php if ($ledger): ?>
          <h2>現在の所管・領域</h2>
          <?= html($v['department']) ?> ／ <?= html($labelDomain) ?>管理
        <?php endif ?>
        <button class="secondary">
          <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-logout"/></svg>ログアウト
        </button>
      </form>
    <?php endif ?>
  </header>
  <main id="main" class="<?= match (true) {
    $onboarding => 'sheet onboarding',
    $ledger => 'ledger',
    $ledgerForm => 'sheet ledger-form',
    $page === 'login' => 'login',
    $page === 'error' => 'sheet recovery',
    isset($v['catalog']), in_array($page, ['equipment-batch', 'utility-batch', 'utility-summary', 'work-history', 'work-summary', 'repairs', 'inspection-coverage'], true) => 'sheet inspections',
    default => 'sheet',
  } ?>" tabindex="-1">
    <?php if (isset($steps[$page])): ?>
      <ol class="steps" aria-label="初期設定の進行状況">
        <?php foreach ($steps as $id => $label): ?>
          <li<?= $id === $page ? ' aria-current="step"' : '' ?>><?= html($label) ?><?= $id === $page ? '（現在）' : '' ?></li>
        <?php endforeach ?>
      </ol>
    <?php endif ?>
    <div class="heading">
      <h1><?= html($title) ?></h1>
      <?php if (isset($steps[$page])): ?><span class="info">導入担当者・未確定</span><?php endif ?>
      <?php if ($page === 'master-settings' && !empty($v['equipmentSettings'])): ?>
        <a class="button secondary" href="/?page=equipment-settings">設備種別・移設・原資料確認の設定</a>
      <?php endif ?>
      <?php if ($ledger && $v['canCreate']): ?>
        <a class="button add" data-register href="<?= html($newLink) ?>"><?= html($labelDomain) ?>を登録</a>
      <?php endif ?>
      <?php if ($ledgerForm): ?>
        <span class="unsaved" role="status"<?= (($error?->status === 422 && !$error->unchanged) || $error?->reason === 'VERSION_CONFLICT') ? '' : ' hidden' ?>>未保存</span>
      <?php endif ?>
    </div>
    <?php if ($error !== null): ?>
      <div class="alert" role="alert" tabindex="-1" autofocus<?= (($ledgerForm && !$error->unchanged)
        || $hasReceipt || ($page === 'error' && isset($v['retry']))) ? ' data-retained-input' : '' ?>>
        <?php if ($page === 'error' && $error->status === 500): ?>
          処理結果が分かりません。再登録する前に、一覧や履歴、設定画面で反映状況を確認してください。
        <?php elseif ($error->field !== '' && $page !== 'error'): ?>
          <a href="#<?= html($error->field) ?>"><?= html($error->getMessage()) ?></a>
        <?php else: ?>
          <?= html($error->getMessage()) ?>
        <?php endif ?>
      </div>
    <?php endif ?>
    <?php if ($page === 'error' && isset($v['retry'])): ?>
      <div class="alert" id="unknown" role="alert" hidden tabindex="-1">
        <p>処理結果が分かりません。再送前に一覧や履歴で登録状況を確認してください。</p>
        <?php if (in_array($v['retryPage'], ['new', 'facility-new'], true)): ?>
          <a href="/?page=<?= html($listPage) ?>&amp;department_id=<?= html($v['retry']['department_id']) ?>" target="_blank" rel="noopener">別のタブで<?= html($labelDomain) ?>一覧を確認</a>
        <?php endif ?>
      </div>
    <?php elseif (in_array($page, ['park-csv', 'facility-csv'], true)): ?>
      <div class="alert" id="unknown" role="alert" hidden tabindex="-1">
        保存結果が未確定です。入力は保持しています。同じ内容で再送するか、台帳で登録状況を確認してください。確認前に新しく取り込まないでください。
      </div>
    <?php endif ?>
    <?php if ($error?->status === 500): ?>
      <p>保存結果を確認し、解決しない場合は管理者に障害識別子 <code><?= html(requestId()) ?></code> をお知らせください。</p>
    <?php endif ?>
    <?php if ($page === 'error'): ?>
      <?php if ($hasReceipt): ?>
        <p>画面を離れる前に、下の「入力控え」から必要な内容をコピーしてください。</p>
      <?php endif ?>
      <div class="actions">
        <?php if (!empty($v['returnSettings'])): ?>
          <a class="button secondary" href="/?page=domain-settings">現在の設定を確認する</a>
        <?php elseif ($error->status === 401): ?>
          <a class="button" href="/">開始画面から認証し直す</a>
        <?php else: ?>
          <a class="button secondary" href="/">開始画面へ戻る</a>
        <?php endif ?>
        <?php if (isset($v['retry'])): ?>
          <form class="fields" method="post" action="/?page=<?= html($v['retryPage']) ?>">
            <?php csrfInput() ?>
            <?php foreach ($v['retry'] as $field => $value): ?>
              <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
            <?php endforeach ?>
            <button>同じ内容で再試行</button>
          </form>
        <?php endif ?>
      </div>
      <?php if ($hasReceipt): ?><h2>入力控え</h2><?php endif ?>
    <?php endif ?>
    <?php if (isset($v['submittedType'])): ?>
      <p>送信した施設種別：<?= $v['submittedType'] === '' ? '未設定' : 'ID ' . html($v['submittedType']) ?></p>
      <?php if ($v['submittedMapping']): ?>
        <p>送信した列の対応です。必要な内容を控えてください。</p>
        <dl>
          <?php foreach ($v['submittedMapping'] as $header => $target): ?>
            <dt><?= html($header) ?></dt><dd><?= html($target) ?></dd>
          <?php endforeach ?>
        </dl>
      <?php endif ?>
    <?php endif ?>
    <?php if ($ledger): ?>
      <?php require __DIR__ . '/parks.php' ?>
    <?php elseif ($page === 'domain-settings'): ?>
      <?php require __DIR__ . '/domain-settings.php' ?>
    <?php elseif ($page === 'history'): ?>
      <?php require __DIR__ . '/history.php' ?>
    <?php elseif ($page === 'parks' || $page === 'domains'): ?>
      <?php if ($page === 'domains' && $v['domains']): ?>
        <nav class="domain-choices" aria-label="利用領域">
          <?php foreach ($v['domains'] as $id => $url): ?>
            <a href="/?page=<?= html($url) ?>">
              <svg aria-hidden="true" viewBox="0 0 132 72"><use href="/assets/icons/ui.svg#scene-<?= html($id) ?>"/></svg>
              <?= html(DOMAIN_NAMES[$id]) ?>管理
            </a>
          <?php endforeach ?>
        </nav>
      <?php elseif ($management): ?>
        <p>利用できる業務領域がありません。自治体の管理設定は以下から開けます。</p>
      <?php else: ?>
        <p>利用できる業務領域がありません。業務権限が必要な場合は管理者に連絡してください。</p>
      <?php endif ?>
      <?php if ($management) managementLinks($v) ?>
    <?php elseif ($page === 'complete'): ?>
      <p class="success">確定済みです。初期設定は終了し、再開できません。</p>
      <h2>導入担当者から本人へ個別に渡す</h2>
      <p>初回認証情報はこの画面で一度だけ表示します。画面全体を共有せず、本人確認のうえ、その人のログイン名と初回認証情報だけを渡してください。</p>
      <p>本人が発行から<strong><?= intdiv(AUTH_TOKEN_SECONDS, 60) ?>分以内</strong>に「初回パスワード設定」で一度だけ使用できます。全員に渡してから画面を離れてください。</p>
      <?php foreach (['admin' => '管理者', 'staff' => '職員'] as $role => $label): ?>
        <details class="handoff" name="handoff">
          <summary><?= html($label) ?>のログイン名：<?= html($input[$role]) ?>（初回認証情報を表示）</summary>
          <code><?= html($v['codes'][$input[$role]]) ?></code>
        </details>
      <?php endforeach ?>
      <div class="actions">
        <a class="button secondary" href="/?page=login">設定済みの方はログインへ</a>
        <a class="button" href="/?page=activate">本人の初回パスワード設定へ</a>
      </div>
    <?php elseif (in_array($page, ['fields', 'master-settings', 'sharing', 'repairs', 'repair-grants', 'park-csv', 'park-report', 'utility', 'utility-batch', 'utility-summary', 'attachments', 'attachment-settings'], true)): ?>
      <?php require __DIR__ . '/' . $page . '.php' ?>
    <?php elseif ($page === 'work-log'): ?>
      <?php require __DIR__ . '/work-log.php' ?>
    <?php elseif ($page === 'work-history'): ?>
      <?php require __DIR__ . '/work-history.php' ?>
    <?php elseif ($page === 'work-summary'): ?>
      <?php require __DIR__ . '/work-summary.php' ?>
    <?php elseif ($page === 'inspection-coverage'): ?>
      <?php require __DIR__ . '/inspection-coverage.php' ?>
    <?php elseif ($page === 'inspections' || $page === 'inspection-history'): ?>
      <?php require __DIR__ . '/inspections.php' ?>
    <?php elseif ($page === 'equipment'): ?>
      <?php require __DIR__ . '/equipment.php' ?>
    <?php elseif ($page === 'equipment-batch'): ?>
      <?php require __DIR__ . '/equipment-batch.php' ?>
    <?php elseif ($page === 'equipment-type'): ?>
      <?php require __DIR__ . '/equipment-type.php' ?>
    <?php elseif ($grantPage): ?>
      <?php require __DIR__ . '/equipment-settings.php' ?>
    <?php elseif ($page === 'edit'): ?>
      <?php require __DIR__ . '/edit.php' ?>
    <?php elseif ($page === 'error'): ?>
      <?php if (isset($v['submittedName'])): ?>
        <dl><dt>入力した<?= html($labelDomain) ?>名</dt><dd><?= html($v['submittedName']) ?></dd></dl>
      <?php endif ?>
      <?php if (isset($v['submittedCsv'])): ?>
        <label for="submitted-csv">送信したCSV</label>
        <textarea id="submitted-csv" rows="8" readonly><?= html($v['submittedCsv']) ?></textarea>
      <?php endif ?>
      <?php if (!empty($v['submitted'])): ?>
        <dl>
          <?php foreach ($v['submitted'] as $field => $label): ?>
            <dt><?= html($label) ?></dt><dd><?= html($input[$field]) ?></dd>
          <?php endforeach ?>
        </dl>
      <?php endif ?>
    <?php else: ?>
      <?php require __DIR__ . '/form.php' ?>
    <?php endif ?>
  </main>
</body>
</html>
  <?php
}
