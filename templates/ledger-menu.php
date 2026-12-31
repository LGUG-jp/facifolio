<?php
declare(strict_types=1);

$scope = ['department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q']] + $v['backFilters'];
$domainScope = ledgerSuffix(['domain' => $domain] + $scope);
$canReport = !empty($v['reportAvailable']) && !$error;
?>
<div class="nav-brand">
  <img class="ff-logo-dark" src="/assets/brand/FaciFolio-A5-dark.svg" width="267" height="60" alt="FaciFolio">
  <img class="ff-logo-light" src="/assets/brand/FaciFolio-A5-light.svg" width="267" height="60" alt="FaciFolio">
  <button type="button" class="secondary ff-nav-item" id="menu-close" aria-label="メニューを閉じる" title="メニューを閉じる" hidden>
    <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-panel"/></svg>
  </button>
</div>
<div class="nav-scroll">
  <button type="button" id="jump-open" class="secondary ff-nav-item find" aria-keyshortcuts="Control+k Meta+k" aria-haspopup="dialog" hidden>
    横断検索 <kbd>Ctrl+K</kbd>
  </button>
  <div class="nav-domains" role="group" aria-label="管理領域">
    <?php foreach ($v['domains'] as $id => $url): ?>
      <?php if ($domain === $id): ?>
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
  <?php if (count($v['departments']) > 1): ?>
    <button type="button" class="secondary ff-nav-item bar-trigger" id="scope-toggle" popovertarget="scope-options" aria-label="部署を切り替え：<?= html($v['department']) ?>">
      <?= html($v['department']) ?>
    </button>
    <div id="scope-options" class="ff-guide bar-panel" popover>
      <small>現在の所管・領域</small>
      <strong><?= html($v['department']) ?> ／ <?= html($labelDomain) ?>管理</strong>
      <h2>部署を切り替え</h2>
      <?php foreach ($v['departments'] as $id => $name): ?>
        <?php if ($id !== $v['departmentId']): ?>
          <a href="/?page=<?= html($listPage) ?>&amp;department_id=<?= html($id) ?>"><?= html($name) ?></a>
        <?php endif ?>
      <?php endforeach ?>
    </div>
  <?php else: ?>
    <strong class="nav-department"><?= html($v['department']) ?></strong>
  <?php endif ?>
  <nav id="ledger-menu" aria-label="<?= html($labelDomain) ?>台帳の操作">
    <h2>所管全体</h2>
    <details name="business" data-section="ledger" open>
      <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-ledger"/></svg>台帳</summary>
      <a class="ff-nav-item" href="<?= html($baseUrl) ?>" aria-current="page"><?= html($labelDomain) ?>台帳</a>
      <?php if ($v['canCreate']): ?><a class="ff-nav-item" data-register href="<?= html($newLink) ?>"><?= html($labelDomain) ?>を登録</a><?php endif ?>
      <a class="ff-nav-item" href="/?page=history<?= html($domainScope) ?>">年度別登録履歴</a>
      <?php if ($selected): ?><a class="ff-nav-item" href="#detail">選択中の<?= html($labelDomain) ?>へ</a><?php endif ?>
    </details>
    <?php if (!empty($v['inspectionRole']) || !empty($v['workRole'])): ?>
      <details name="business" data-section="work">
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-inspection"/></svg>点検・作業</summary>
        <?php if (!empty($v['inspectionRole'])): ?>
          <a class="ff-nav-item" data-register href="/?page=inspection-coverage<?= html(ledgerSuffix($scope)) ?>">所管の点検率と未点検一覧</a>
        <?php endif ?>
        <?php if (!empty($v['workRole'])): ?>
          <a class="ff-nav-item" data-register href="/?page=work-summary<?= html(ledgerSuffix($scope)) ?>">所管の作業日誌集計</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <?php if (!empty($v['repairRole']) || !empty($v['repairAvailable'])): ?>
      <details name="business" data-section="repair">
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-repair"/></svg>修繕</summary>
        <?php if (!empty($v['repairRole'])): ?>
          <a class="ff-nav-item" data-register href="/?page=repairs&amp;recent=summary<?= html($domainScope) ?>">最近の修繕</a>
        <?php endif ?>
        <?php if (!empty($v['repairAvailable'])): ?>
          <a class="ff-nav-item" data-register href="/?page=repairs<?= html($domainScope) ?>">修繕履歴を横断検索</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <?php if (!empty($v['utilityAvailable'])): ?>
      <details name="business" data-section="utility">
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-utility"/></svg>光熱費</summary>
        <?php if (!empty($v['utilityBatch'])): ?>
          <a class="ff-nav-item" data-register href="/?page=utility-batch<?= html($domainScope) ?>">月次一括入力</a>
        <?php endif ?>
        <a class="ff-nav-item" data-register href="/?page=utility-summary<?= html($domainScope) ?>">年度集計・前年同月比較</a>
      </details>
    <?php endif ?>
    <?php if ($canReport || !empty($v['importAvailable']) || $v['csvAvailable']): ?>
      <details name="business" data-section="csv">
        <summary class="ff-nav-item"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-csv"/></svg>CSV入出力</summary>
        <?php if ($canReport): ?>
          <a class="ff-nav-item" data-register href="/?page=<?= $domain ?>-report<?= html(ledgerSuffix($scope)) ?>">帳票用CSVを出力</a>
        <?php endif ?>
        <?php if (!empty($v['importAvailable'])): ?>
          <a class="ff-nav-item" data-register href="/?page=<?= $domain ?>-csv&amp;create=1<?= html(ledgerSuffix([
            'layout' => $v['importLayout'] ?: null,
          ] + $scope)) ?>"><?= html($labelDomain) ?>をCSVで新規登録</a>
        <?php endif ?>
        <?php if ($v['csvAvailable']): ?>
          <a class="ff-nav-item" data-register href="/?page=park-csv<?= html(ledgerSuffix($scope)) ?>">追加項目をCSVで更新</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <p>個別の操作は、一覧で<?= html($labelDomain) ?>を選んでから詳細で行います。</p>
  </nav>
</div>
