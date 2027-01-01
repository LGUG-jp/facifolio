<?php
declare(strict_types=1);

$section = match ($page) {
  'inspection-history', 'inspection-coverage', 'work-summary', 'work-history' => 'work',
  'utility-summary', 'utility' => 'utility',
  'repairs' => 'repair',
  'budget' => 'budget',
  'dashboard' => 'dashboard',
  'park-report', 'park-csv', 'history-import' => 'csv',
  default => 'ledger',
};
$current = static fn(bool $active): string => $active ? ' aria-current="page"' : '';
$recentRepairs = !empty($v['repairs']['recent']);
if ($scoped) {
  $domainScope = ledgerSuffix(['domain' => $domain] + $scope);
  $yearScope = ledgerSuffix(array_filter(['year' => $v['dashboard']['year'] ?? $v['budget']['year'] ?? $v['projects']['year'] ?? $v['maintenance']['year'] ?? $v['utilitySummary']['year'] ?? null]));
  $dashboardUrl = $v['dashboardBack'] ?? ('/?page=dashboard' . $domainScope . $yearScope . ledgerSuffix($v['dashboard']['compare'] ?? []));
  $canReport = !empty($menu['reportAvailable']) && !$invalidSearch;
}
?>
<div class="nav-brand">
  <a href="/" class="brand-home" aria-label="FaciFolio ホームへ戻る">
    <img class="ff-logo-dark" src="/assets/brand/FaciFolio-A5-dark.svg" width="267" height="60" alt="FaciFolio">
    <img class="ff-logo-light" src="/assets/brand/FaciFolio-A5-light.svg" width="267" height="60" alt="FaciFolio">
  </a>
  <button type="button" class="secondary ff-nav-item" id="menu-close" aria-label="メニューを閉じる" title="メニューを閉じる" hidden>
    <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-panel"/></svg>
  </button>
</div>
<div class="nav-scroll">
  <?php if ($ledger): ?>
  <button type="button" id="jump-open" class="secondary ff-nav-item find" aria-keyshortcuts="Control+k Meta+k" aria-haspopup="dialog" hidden>
    横断検索 <kbd>Ctrl+K</kbd>
  </button>
  <?php endif ?>
  <?php if ($menu['domains']): ?>
  <div class="nav-domains" role="group" aria-label="管理領域">
    <?php foreach ($menu['domains'] as $id => $url): ?>
      <?php if ($scoped && $domain === $id): ?>
        <span aria-current="true">
          <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-<?= html($id) ?>"/></svg>
          <?= html($labelDomain) ?>
        </span>
      <?php else: ?>
        <a class="ff-nav-item" href="/?page=<?= html($url) ?>" aria-label="<?= html(DOMAIN_NAMES[$id]) ?>管理に切り替え">
          <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-<?= html($id) ?>"/></svg>
          <?= html(DOMAIN_NAMES[$id]) ?>
        </a>
      <?php endif ?>
    <?php endforeach ?>
  </div>
  <?php endif ?>
  <?php if ($scoped): ?>
  <?php if (count($menu['departments']) > 1): ?>
    <button type="button" class="secondary ff-nav-item bar-trigger" id="scope-toggle" popovertarget="scope-options" aria-label="部署を切り替え：<?= html($menu['department']) ?>">
      <?= html($menu['department']) ?>
    </button>
    <nav id="scope-options" class="ff-guide bar-panel" popover aria-label="部署を切り替え">
      <small>現在の所管・領域</small>
      <strong><?= html($menu['department']) ?> ／ <?= html($labelDomain) ?>管理</strong>
      <p class="menu-label">部署を切り替え</p>
      <?php foreach ($menu['departments'] as $id => $name): ?>
        <?php if ($id !== $menu['departmentId']): ?>
          <a href="/?page=<?= html($listPage) ?>&amp;department_id=<?= html($id) ?>"><?= html($name) ?></a>
        <?php endif ?>
      <?php endforeach ?>
    </nav>
  <?php else: ?>
    <strong class="nav-department"><?= html($menu['department']) ?></strong>
  <?php endif ?>
  <?php if (in_array($page, ['inspection-history', 'work-history', 'utility', 'attachments'], true)): ?>
    <strong class="nav-department" aria-current="page"><?= html($title) ?></strong>
  <?php endif ?>
  <nav id="ledger-menu" aria-label="<?= html($labelDomain) ?>台帳の操作">
    <p class="menu-label">所管全体</p>
    <a class="ff-nav-item" data-register href="<?= html($dashboardUrl) ?>"<?= $current($page === 'dashboard') ?>><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-dashboard"/></svg>ダッシュボード</a>
    <details name="business" data-section="ledger"<?= $section === 'ledger' ? ' open' : '' ?>>
      <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-ledger"/></svg>台帳</summary>
      <a class="ff-nav-item" href="<?= html($baseUrl) ?>"<?= $current($ledger) ?>><?= html($labelDomain) ?>台帳</a>
      <?php if ($menu['canCreate']): ?><a class="ff-nav-item" data-register href="<?= html($newLink) ?>"><?= html($labelDomain) ?>を登録</a><?php endif ?>
      <a class="ff-nav-item" href="/?page=history<?= html($domainScope) ?>"<?= $current($page === 'history') ?>>年度別登録履歴</a>
      <?php if ($ledger && $selected): ?><a class="ff-nav-item" href="#detail">選択中の<?= html($labelDomain) ?>へ</a><?php endif ?>
    </details>
    <?php if (!empty($menu['inspectionRole']) || !empty($menu['workRole'])): ?>
      <details name="business" data-section="work"<?= $section === 'work' ? ' open' : '' ?>>
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-inspection"/></svg>点検・作業</summary>
        <?php if (!empty($menu['inspectionRole'])): ?>
          <a class="ff-nav-item" data-register href="/?page=inspection-coverage<?= html(ledgerSuffix($scope)) ?>"<?= $current($page === 'inspection-coverage') ?>>所管の点検率と未点検一覧</a>
        <?php endif ?>
        <?php if (!empty($menu['workRole'])): ?>
          <a class="ff-nav-item" data-register href="/?page=work-summary<?= html(ledgerSuffix($scope)) ?>"<?= $current($page === 'work-summary') ?>>所管の作業日誌集計</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <?php if (!empty($menu['repairRole']) || !empty($menu['repairAvailable'])): ?>
      <details name="business" data-section="repair"<?= $section === 'repair' ? ' open' : '' ?>>
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-repair"/></svg>修繕</summary>
        <?php if (!empty($menu['repairRole'])): ?>
          <a class="ff-nav-item" data-register href="/?page=repairs&amp;recent=summary<?= html($domainScope) ?>"<?= $current($recentRepairs) ?>>最近の修繕</a>
        <?php endif ?>
        <?php if (!empty($menu['repairAvailable'])): ?>
          <a class="ff-nav-item" data-register href="/?page=repairs<?= html($domainScope) ?>"<?= $current($page === 'repairs' && !$recentRepairs) ?>>修繕履歴を横断検索</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <?php if (!empty($menu['projectsAvailable'])): ?>
      <a class="ff-nav-item" data-register href="/?page=projects<?= html($domainScope . $yearScope) ?>"<?= $current($page === 'projects') ?>><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-repair"/></svg>工事案件</a>
    <?php endif ?>
    <?php if (!empty($menu['maintenanceAvailable'])): ?>
      <a class="ff-nav-item" data-register href="/?page=maintenance<?= html($domainScope . $yearScope) ?>"<?= $current($page === 'maintenance') ?>><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-inspection"/></svg>維持管理</a>
    <?php endif ?>
    <?php if (!empty($menu['budgetAvailable'])): ?>
      <a class="ff-nav-item" data-register href="/?page=budget<?= html($domainScope . $yearScope) ?>"<?= $current($page === 'budget') ?>><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-budget"/></svg>簡易予算</a>
    <?php endif ?>
    <?php if (!empty($menu['utilityAvailable'])): ?>
      <details name="business" data-section="utility"<?= $section === 'utility' ? ' open' : '' ?>>
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-utility"/></svg>光熱費</summary>
        <?php if (!empty($menu['utilityBatch'])): ?>
          <a class="ff-nav-item" data-register href="/?page=utility-batch<?= html($domainScope) ?>">月次一括入力</a>
        <?php endif ?>
        <a class="ff-nav-item" data-register href="/?page=utility-summary<?= html($domainScope . $yearScope) ?>"<?= $current($page === 'utility-summary') ?>>年度集計・前年同月比較</a>
      </details>
    <?php endif ?>
    <?php if (!empty($menu['historyKinds']) || $canReport || !empty($menu['importAvailable']) || $menu['csvAvailable']): ?>
      <details name="business" data-section="csv"<?= $section === 'csv' ? ' open' : '' ?>>
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-csv"/></svg>CSV入出力</summary>
        <?php if ($canReport): ?>
          <a class="ff-nav-item" data-register href="/?page=<?= $domain ?>-report<?= html(ledgerSuffix($scope)) ?>"<?= $current($page === 'park-report') ?>>帳票用CSVを出力</a>
        <?php endif ?>
        <?php if (!empty($menu['importAvailable'])): ?>
          <a class="ff-nav-item" data-register href="/?page=<?= $domain ?>-csv&amp;create=1<?= html(ledgerSuffix([
            'layout' => $menu['importLayout'] ?: null,
          ] + $scope)) ?>"<?= $current($page === 'park-csv' && $v['csvCreate']) ?>><?= html($labelDomain) ?>をCSVで新規登録</a>
        <?php endif ?>
        <?php foreach ($menu['historyKinds'] ?? [] as $kind => $revision): ?>
          <a class="ff-nav-item" data-register href="/?page=history-import<?= html(ledgerSuffix(['domain' => $domain, 'kind' => $kind] + $scope)) ?>"<?= $current($page === 'history-import' && $v['historyKind'] === $kind) ?>><?= html(DOMAIN_FEATURES[$domain][$kind]) ?>をCSVで移行</a>
        <?php endforeach ?>
        <?php if ($menu['csvAvailable']): ?>
          <a class="ff-nav-item" data-register href="/?page=<?= $domain ?>-csv<?= html(ledgerSuffix($scope)) ?>"<?= $current($page === 'park-csv' && !$v['csvCreate']) ?>>追加項目をCSVで更新</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <p>個別の操作は、一覧で<?= html($labelDomain) ?>を選んでから詳細で行います。</p>
  </nav>
  <?php endif ?>
</div>
