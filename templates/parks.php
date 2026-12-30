<?php
declare(strict_types=1);

$selected = $v['selected'];
$scope = ['department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q']] + $v['backFilters'];
$domainScope = ledgerSuffix(['domain' => $domain] + $scope);
$canReport = !empty($v['reportAvailable']) && !$error;
$inResults = false;
$baseUrl = '/?page=' . $listPage . '&department_id=' . $v['departmentId'];
$filters = $v['filters'];
$listUrl = $baseUrl . ($v['q'] === '' ? '' : '&q=' . rawurlencode($v['q']))
  . ledgerSuffix($filters);
$classifications = [
  'area' => ['area_master_id', '地域'],
  'type' => ['type_master_id', $labelDomain . '種別'],
  'management' => ['management_category_id', '管理区分'],
];
$groupOptions = [];
$choices = [];
foreach ($classifications as $name => [, $label]) {
  $options = $v['options'][$name] ?? [];
  if (isset($filters[$name]) && !isset($options[$filters[$name]])) {
    $options[$filters[$name]] = '利用できない条件（選び直してください）';
  }
  if ($options) $choices[$name] = [$label, $options];
  if ($options || ($filters['group'] ?? '') === $name) $groupOptions[$name] = $label;
}
$choices['status'] = ['状態', LEDGER_STATUSES];
$choices['show'] = ['個人設定', ['favorite' => 'お気に入り', 'recent' => '最近使用']];
if ($groupOptions) $choices['group'] = ['グループ表示', $groupOptions];
$groupKey = $classifications[$filters['group'] ?? ''][0] ?? null;
?>
<?php if ($v['saved']): ?><p class="success" role="status"><?= html($labelDomain) ?>を登録しました。</p><?php endif ?>
<?php if ($v['updated']): ?><p class="success" role="status">変更を受け付けました。現在の<?= html($labelDomain) ?>詳細を表示しています。</p><?php endif ?>
<?php if (!empty($v['missingFields'])): ?>
  <details class="missing-fields">
    <summary>必須項目未入力（<?= count($v['missingFields']) ?>件）</summary>
    <?php foreach ($v['missingFields'] as $missing):
      $anchor = $missing['equipment_id'] === null ? '#detail' : '#equipment-' . $missing['equipment_id'];
      ?>
      <a href="<?= html($listUrl . '&id=' . $missing['park_id'] . $anchor) ?>"><?= html($missing['name']) ?>
        （台帳ID <?= html($missing['park_id']) ?><?= $missing['equipment_id'] ? ' ／ 設備ID ' . html($missing['equipment_id']) : '' ?>）
        <?= html($missing['label']) ?>（項目ID <?= html($missing['id']) ?>）</a>
    <?php endforeach ?>
  </details>
<?php endif ?>
<dialog id="menu-drawer" aria-label="業務メニュー">
  <button type="button" class="secondary">閉じる</button>
</dialog>
<div class="panes">
  <nav id="ledger-menu" aria-label="<?= html($labelDomain) ?>台帳の操作">
    <h2>所管全体</h2>
    <details name="business" data-section="ledger" open>
      <summary><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-ledger"/></svg>台帳</summary>
      <a href="<?= html($baseUrl) ?>" aria-current="page"><?= html($labelDomain) ?>台帳</a>
      <?php if ($v['canCreate']): ?><a data-register href="<?= html($newLink) ?>"><?= html($labelDomain) ?>を登録</a><?php endif ?>
      <a href="/?page=history<?= html($domainScope) ?>">年度別登録履歴</a>
      <?php if ($selected): ?><a href="#detail">選択中の<?= html($labelDomain) ?>へ</a><?php endif ?>
    </details>
    <?php if (!empty($v['inspectionRole']) || !empty($v['workRole'])): ?>
      <details name="business" data-section="work">
        <summary><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-inspection"/></svg>点検・作業</summary>
        <?php if (!empty($v['inspectionRole'])): ?>
          <a data-register href="/?page=inspection-coverage<?= html(ledgerSuffix($scope)) ?>">所管の点検率と未点検一覧</a>
        <?php endif ?>
        <?php if (!empty($v['workRole'])): ?>
          <a data-register href="/?page=work-summary<?= html(ledgerSuffix($scope)) ?>">所管の作業日誌集計</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <?php if (!empty($v['repairRole']) || !empty($v['repairAvailable'])): ?>
      <details name="business" data-section="repair">
        <summary><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-repair"/></svg>修繕</summary>
        <?php if (!empty($v['repairRole'])): ?>
          <a data-register href="/?page=repairs&amp;recent=summary<?= html($domainScope) ?>">最近の修繕</a>
        <?php endif ?>
        <?php if (!empty($v['repairAvailable'])): ?>
          <a data-register href="/?page=repairs<?= html($domainScope) ?>">修繕履歴を横断検索</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <?php if (!empty($v['utilityAvailable'])): ?>
      <details name="business" data-section="utility">
        <summary><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-utility"/></svg>光熱費</summary>
        <?php if (!empty($v['utilityBatch'])): ?>
          <a data-register href="/?page=utility-batch<?= html($domainScope) ?>">月次一括入力</a>
        <?php endif ?>
        <a data-register href="/?page=utility-summary<?= html($domainScope) ?>">年度集計・前年同月比較</a>
      </details>
    <?php endif ?>
    <?php if ($canReport || !empty($v['importAvailable']) || $v['csvAvailable']): ?>
      <details name="business" data-section="csv">
        <summary><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-csv"/></svg>CSV入出力</summary>
        <?php if ($canReport): ?>
          <a data-register href="/?page=<?= $domain ?>-report<?= html(ledgerSuffix($scope)) ?>">帳票用CSVを出力</a>
        <?php endif ?>
        <?php if (!empty($v['importAvailable'])): ?>
          <a data-register href="/?page=<?= $domain ?>-csv&amp;create=1<?= html(ledgerSuffix([
            'layout' => $v['importLayout'] ?: null,
          ] + $scope)) ?>"><?= html($labelDomain) ?>をCSVで新規登録</a>
        <?php endif ?>
        <?php if ($v['csvAvailable']): ?>
          <a data-register href="/?page=park-csv<?= html(ledgerSuffix($scope)) ?>">追加項目をCSVで更新</a>
        <?php endif ?>
      </details>
    <?php endif ?>
    <p>個別の操作は、一覧で<?= html($labelDomain) ?>を選んでから詳細で行います。</p>
  </nav>
  <details class="results" id="ledger-list" open>
    <summary id="results">
      <span><?= html($labelDomain) ?>一覧<?php if (!$error): ?>（<?= count($v['parks']) ?>件）<?php endif ?></span>
      <span class="collapse-list"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-panel"/></svg>一覧を隠す</span><span class="expand-list">一覧を表示</span>
    </summary>
    <form class="ledger-search" role="search" method="get" action="/">
      <input type="hidden" name="page" value="<?= html($listPage) ?>">
      <input type="hidden" name="department_id" value="<?= html($v['departmentId']) ?>">
      <label for="q"><?= html($labelDomain) ?>名・よみ・別名・管理番号 <small>100文字以内</small></label>
      <div class="picker">
        <input type="search" name="q" id="q" value="<?= html($v['q']) ?>" autocomplete="off"
          role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="suggestions"
          <?php if ($error?->field === 'q'): ?>aria-invalid="true" aria-describedby="error-q"<?php endif ?>>
        <div class="popup" hidden>
          <p role="status"></p>
          <ul id="suggestions" role="listbox" aria-label="<?= html($labelDomain) ?>の候補"></ul>
        </div>
      </div>
      <button class="find">検索</button>
      <button type="button" class="secondary" id="filter-toggle" popovertarget="ledger-filters" aria-haspopup="dialog"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-filter"/></svg>絞り込み<?= $filters ? ' ' . count($filters) : '' ?></button>
      <dialog id="ledger-filters" class="ff-guide" popover aria-labelledby="filter-title">
        <h2 id="filter-title">絞り込み・表示設定</h2>
        <div class="fields">
          <?php foreach ($choices as $name => [$label, $options]): ?>
            <label class="field" for="filter-<?= $name ?>"><?= html($label) ?>
              <select name="<?= $name ?>" id="filter-<?= $name ?>">
                <option value=""><?= $name === 'group' ? 'グループなし' : 'すべて' ?></option>
                <?php foreach ($options as $value => $text): ?>
                  <option value="<?= html($value) ?>"<?= (string) ($filters[$name] ?? '') === (string) $value ? ' selected' : '' ?>><?= html($text) ?></option>
                <?php endforeach ?>
              </select>
            </label>
          <?php endforeach ?>
          <div class="choice">
            <input type="checkbox" name="daily" id="daily" value="1"<?= isset($filters['daily']) ? ' checked' : '' ?>>
            <label for="daily">日常管理対象のみ</label>
          </div>
        </div>
        <div class="actions">
          <button type="button" class="secondary" id="filter-cancel">キャンセル</button>
          <button>条件を適用</button>
        </div>
      </dialog>
      <?php if ($error?->field === 'q'): ?><strong class="invalid" id="error-q"><?= html($error->getMessage()) ?></strong><?php endif ?>
      <?php if ($v['q'] !== '' || $filters): ?>
        <div class="filter-chips">
          <?php foreach ($filters as $name => $value):
            $text = $name === 'daily' ? '日常管理対象のみ' : $choices[$name][0] . '：' . $choices[$name][1][$value];
            $remaining = array_diff_key($filters, [$name => true]);
            $url = $baseUrl . ledgerSuffix(($v['q'] === '' ? [] : ['q' => $v['q']]) + $remaining);
            ?>
            <a href="<?= html($url) ?>" aria-label="<?= html($text) ?>を解除"><?= html($text) ?><span aria-hidden="true">×</span></a>
          <?php endforeach ?>
          <a href="<?= html($baseUrl) ?>">条件を解除</a>
        </div>
      <?php endif ?>
    </form>
    <?php if ($error): ?>
      <p class="empty">検索語を修正してから検索してください。</p>
    <?php elseif (!$v['parks']): ?>
      <p class="empty"><?= $v['q'] === '' && !$filters ? '登録された' . $labelDomain . 'はありません。' : '該当する' . $labelDomain . 'がありません。検索条件を変更してください。' ?></p>
    <?php else:
      if ($groupKey) {
        $groups = [];
        foreach ($v['parks'] as $park) $groups[$park[$groupKey] ?? 0][] = $park;
      } else {
        $groups = [$v['parks']];
      }
      ?>
      <div class="result-list">
      <?php foreach ($groups as $groupId => $rows): ?>
        <?php if ($groupKey): ?>
          <details open data-group="<?= html($groupId) ?>">
            <summary><?= html($v['options'][$filters['group']][$groupId] ?? $rows[0][$groupKey . '_name'] ?? '未設定') ?>（<?= count($rows) ?>件）</summary>
        <?php endif ?>
        <ul>
        <?php foreach ($rows as $park):
          $current = $selected && $park['id'] === $selected['id'];
          $inResults = $inResults || $current;
          ?>
          <li>
            <a class="record-row" id="park-<?= html($park['id']) ?>" href="<?= html($listUrl . '&id=' . $park['id']) ?>#detail"<?= $current ? ' aria-current="true"' : '' ?>>
              <strong><?= html($park['name']) ?><?php if ($park['status'] !== 'active'): ?>（<?= html(LEDGER_STATUSES[$park['status']]) ?>）<?php endif ?>
                <?php if ($current): ?><span class="selected">選択中</span><?php endif ?>
                <span class="record-type"><?= html($park['type_master_id_name'] ?? '種別未設定') ?></span>
              </strong>
              <small>管理番号 <code><?= html(($park['management_no'] ?? '') === '' ? '未設定' : $park['management_no']) ?></code></small>
              <span><?= html(($park['address'] ?? '') === '' ? ($park['area_master_id_name'] ?? '所在地未設定') : $park['address']) ?></span>
              <small><?= html($park['department']) ?> · 台帳ID <?= html($park['id']) ?></small>
            </a>
          </li>
        <?php endforeach ?>
        </ul>
        <?php if ($groupKey): ?></details><?php endif ?>
      <?php endforeach ?>
      </div>
    <?php endif ?>
  </details>
  <section id="detail" tabindex="-1" aria-labelledby="detail-title">
    <div class="detail-bar">
      <button type="button" class="secondary" id="show-list" aria-controls="ledger-list" hidden>
        <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-panel"/></svg>一覧を表示
      </button>
      <h2 id="detail-title"><?= html($labelDomain) ?>詳細</h2>
      <?php if ($selected): ?>
        <?php if ($inResults): ?>
          <a href="#park-<?= html($selected['id']) ?>">一覧の選択行へ</a>
        <?php else: ?>
          <span>選択中の<?= html($labelDomain) ?>は検索条件に一致しません。</span>
        <?php endif ?>
        <a href="<?= html($listUrl) ?>#results">選択を解除</a>
      <?php endif ?>
    </div>
    <?php if ($selected): ?>
      <?php
      $inspectionScope = '&department_id=' . $v['departmentId'] . '&id=' . $selected['id'] . '&q=' . rawurlencode($v['q']) . $v['filterSuffix'];
      $tabs = ['basic' => '基本情報'];
      if (isset($v['equipmentRows'])) $tabs['equipment'] = '設備 ' . count($v['equipmentRows']);
      if (!empty($v['inspectionRole']) || !empty($v['workRole'])) {
        $tabs['work'] = !empty($v['inspectionRole']) ? (!empty($v['workRole']) ? '点検・日誌' : '点検') : '日誌';
      }
      if (!empty($v['repairRole'])) $tabs['repair'] = '修繕';
      if (!empty($v['utilityAvailable'])) $tabs['utility'] = '光熱費';
      if (isset($v['attachmentRows'])) $tabs['attachments'] = '写真・図面';
      ?>
      <div class="detail-heading">
        <svg class="record-scene" aria-hidden="true" viewBox="0 0 132 72"><use href="/assets/icons/ui.svg#scene-<?= html($v['scene']) ?>"/></svg>
        <div class="record-summary">
          <div class="record-kind">
            <span><?= html($labelDomain) ?>台帳</span>
            <?= html($selected['type_master_id_name'] ?? '種別未設定') ?>
          </div>
          <div class="record-title">
            <h3><?= html($selected['name']) ?></h3>
            <span class="record-state <?= html($selected['status']) ?>"><?= html(LEDGER_STATUSES[$selected['status']]) ?></span>
          </div>
        </div>
        <form id="preference" method="post" action="/?page=ledger-preference">
          <?php csrfInput() ?>
          <input type="hidden" name="domain" value="<?= html($domain) ?>">
          <input type="hidden" name="department_id" value="<?= html($v['departmentId']) ?>">
          <input type="hidden" name="id" value="<?= html($selected['id']) ?>">
          <input type="hidden" name="action" value="<?= $v['favorite'] ? 'unfavorite' : 'favorite' ?>">
          <button class="secondary" id="favorite"><?= $v['favorite'] ? 'お気に入りから削除' : 'お気に入りに追加' ?></button>
          <p role="alert" class="invalid"></p>
          <p role="status"></p>
        </form>
      </div>
      <p class="record-identity">
        <span>管理番号 <code><?= html(($selected['management_no'] ?? '') === '' ? '未設定' : $selected['management_no']) ?></code></span>
        <span>所在地 <b><?= html(($selected['address'] ?? '') === '' ? '未設定' : $selected['address']) ?></b></span>
        <?php if (($selected['address'] ?? '') === '' && isset($selected['area_master_id_name'])): ?>
          <span>地域 <b><?= html($selected['area_master_id_name']) ?></b></span>
        <?php endif ?>
        <span>台帳ID <?= html($selected['id']) ?></span>
      </p>
      <?php if (count($tabs) > 1): ?>
        <div class="detail-tabs" role="tablist" aria-label="この<?= html($labelDomain) ?>の操作" hidden>
          <?php foreach ($tabs as $key => $title): ?>
            <button type="button" class="secondary" role="tab" id="tab-<?= $key ?>" aria-controls="panel-<?= $key ?>"><?= html($title) ?></button>
          <?php endforeach ?>
        </div>
      <?php endif ?>
      <div id="panel-basic">
      <?php if (!empty($v['equipmentRows'])):
        $metrics = ['active' => '稼働中の設備'];
        if ($v['inspectionRole']) $metrics += ['missing' => '未点検', 'repair' => '直近で要修繕'];
        $counts = array_fill_keys(array_keys($metrics), 0);
        foreach ($v['equipmentRows'] as $item) {
          if ($item['status'] !== 'active') continue;
          ++$counts['active'];
          if (!$v['inspectionRole']) continue;
          if ($item['latest_result'] === null) ++$counts['missing'];
          if ($item['latest_result'] === 'repair_needed') ++$counts['repair'];
        }
        ?>
        <div class="equipment-metrics" hidden>
          <?php foreach ($metrics as $key => $label): ?>
            <button type="button" class="secondary" data-metric="<?= $key ?>" aria-controls="panel-equipment"
              aria-label="<?= $label ?> <?= $counts[$key] ?>件を表示">
              <?= $label ?><strong><?= $counts[$key] ?></strong>
            </button>
          <?php endforeach ?>
          <?php if ($v['inspectionRole']): ?><small>稼働中の設備のみ · 全期間の最新点検結果</small><?php endif ?>
        </div>
      <?php endif ?>
      <?php if ($v['canCreate'] && $selected['status'] !== 'retired'): ?>
        <div class="actions">
          <a class="button" href="<?= html('/?page=' . $editPage . $inspectionScope) ?>"><?= html($labelDomain) ?>名・属性を編集</a>
          <?php if ($domain === 'park'): ?>
            <a class="button secondary" href="<?= html('/?page=fields' . $inspectionScope) ?>">分類と追加項目を編集</a>
          <?php endif ?>
        </div>
      <?php endif ?>
      <h4><?= html($labelDomain) ?>の概要</h4>
      <dl class="record-facts">
        <div><dt>所管部署</dt><dd><?= html($selected['department']) ?></dd></div>
        <div><dt>日常管理対象</dt><dd><?= $selected['daily'] ? '対象' : '対象外' ?></dd></div>
        <?php foreach (['area_sqm', 'installed_on', 'reading', 'alias', 'note'] as $key): ?>
          <div>
            <dt><?= html(LEDGER_ATTRIBUTES[$key]) ?></dt>
            <dd class="attribute"><?= html($selected[$key] === '' ? '未設定' : $selected[$key]) ?></dd>
          </div>
        <?php endforeach ?>
      </dl>
      <?php if (isset($selected['area_master_id']) || isset($selected['type_master_id']) || isset($selected['management_category_id'])
        || !empty($v['fieldValues'][0]) || !empty($v['fieldHistory']['facility'][$selected['id']])): ?>
        <h4>分類と追加項目</h4>
        <dl>
          <?php foreach ($classifications as [$key, $label]): ?>
            <?php if (isset($selected[$key])): ?>
              <dt><?= html($label) ?></dt>
              <dd><?= html($selected[$key . '_name']) ?>（ID <?= html($selected[$key]) ?>）</dd>
            <?php endif ?>
          <?php endforeach ?>
          <?php $entity = 'facility'; $row = $selected; require __DIR__ . '/fields-detail.php' ?>
        </dl>
      <?php endif ?>
      <details class="record-admin">
      <summary>台帳管理情報</summary>
      <dl class="record-facts">
        <div><dt>台帳ID</dt><dd><code><?= html($selected['id']) ?></code></dd></div>
        <div><dt>版</dt><dd><?= html($selected['version']) ?></dd></div>
        <div><dt>登録日時</dt><dd><time datetime="<?= html($selected['created_at']) ?>"><?= html((new DateTimeImmutable($selected['created_at']))->format('Y年n月j日 H:i:s')) ?></time></dd></div>
      </dl>
      </details>
      </div>
      <?php if (isset($tabs['equipment'])): ?>
        <div id="panel-equipment"><?php require __DIR__ . '/equipment-list.php' ?></div>
      <?php endif ?>
      <?php if (isset($tabs['work'])): ?>
        <div id="panel-work" class="actions">
          <?php if (($v['inspectionRole'] ?? null) === 'staff'): ?>
            <a class="button" href="<?= html('/?page=inspections' . $inspectionScope) ?>">点検を登録</a>
          <?php endif ?>
          <?php if (!empty($v['inspectionRole'])): ?>
            <a class="button secondary" href="<?= html('/?page=inspection-history' . $inspectionScope) ?>">点検履歴</a>
          <?php endif ?>
          <?php if (($v['workRole'] ?? null) === 'staff' && $selected['status'] !== 'retired'): ?>
            <a class="button" href="<?= html('/?page=work-log' . $inspectionScope) ?>">日誌を登録</a>
          <?php endif ?>
          <?php if (!empty($v['workRole'])): ?>
            <a class="button secondary" href="<?= html('/?page=work-history' . $inspectionScope) ?>">作業履歴・集計</a>
          <?php endif ?>
        </div>
      <?php endif ?>
      <?php if (isset($tabs['repair'])):
        $repairUrl = '/?page=repairs&domain=' . $domain . '&facility_id=' . $selected['id']
          . '&department_id=' . $v['departmentId'] . '&q=' . rawurlencode($v['q']) . $v['filterSuffix'];
        ?>
        <div id="panel-repair" class="actions">
          <?php if ($v['repairRole'] === 'staff' && $selected['status'] !== 'retired'): ?>
            <a class="button" href="<?= html($repairUrl . '&new=1') ?>">修繕を登録</a>
          <?php endif ?>
          <a class="button secondary" href="<?= html($repairUrl) ?>">修繕履歴</a>
        </div>
      <?php endif ?>
      <?php if (isset($tabs['utility'])): ?>
        <div id="panel-utility" class="actions">
          <a class="button secondary" href="<?= html('/?page=utility&domain=' . $domain . $inspectionScope) ?>">光熱費の契約</a>
        </div>
      <?php endif ?>
      <?php if (isset($tabs['attachments'])): ?>
        <div id="panel-attachments">
          <div class="actions">
            <h2>写真・図面（<?= count($v['attachmentRows']) ?>件）</h2>
            <?php $manage = $v['canCreate'] && $selected['status'] !== 'retired'; ?>
            <a class="button secondary" href="<?= html('/?page=attachments' . $inspectionScope) ?>"><?= $manage ? '添付を登録・管理' : '添付の詳細一覧' ?></a>
          </div>
          <?php if (!$v['attachmentRows']): ?>
            <p class="empty">この公園には写真・図面が登録されていません。</p>
          <?php else: ?>
            <ul class="attachment-gallery">
            <?php foreach ($v['attachmentRows'] as $file):
              $base = '/?page=attachments&department_id=' . $v['departmentId'] . '&id=' . $selected['id']
                . '&attachment_id=' . $file['id'] . '&revision=' . $file['current_revision'];
              $title = ATTACHMENT_KINDS[$file['attachment_kind']] . ' ID ' . $file['id'] . '（第' . $file['current_revision'] . '版）';
              ?>
              <li>
                <?php if ($file['mime_type'] === 'application/pdf'): ?>
                  <div class="drawing-pdf">PDF 図面</div>
                <?php else: ?>
                  <button type="button" class="secondary open-preview" aria-haspopup="dialog" aria-label="<?= html($title . 'の縮小画像を拡大表示') ?>">
                    <img loading="lazy" alt="縮小画像" src="<?= html($base . '&file=thumbnail') ?>">
                    <span>拡大表示</span>
                  </button>
                <?php endif ?>
                <strong><?= html($title) ?></strong>
                <span><?= html($file['original_filename']) ?></span>
                <a data-original href="<?= html($base . '&file=original') ?>" aria-label="<?= html($title . 'の原本をダウンロード') ?>">原本をダウンロード</a>
                <a data-register href="<?= html('/?page=attachments' . $inspectionScope . '#attachment-' . $file['id']) ?>"><?= $manage ? '管理' : '詳細' ?>（添付 ID <?= html($file['id']) ?>）</a>
              </li>
            <?php endforeach ?>
            </ul>
            <dialog id="photo-preview" class="ledger-dialog" aria-labelledby="preview-title">
              <div class="dialog-bar">
                <h2 id="preview-title"></h2>
                <form method="dialog"><button class="secondary" autofocus>閉じる</button></form>
              </div>
              <p role="status"></p>
              <div class="preview-image"></div>
              <p>縮小画像です。細部は原本で確認してください。</p>
            </dialog>
          <?php endif ?>
        </div>
      <?php endif ?>
    <?php else: ?>
      <div class="record-prompt">
        <svg class="record-scene" aria-hidden="true" viewBox="0 0 132 72"><use href="/assets/icons/ui.svg#scene-<?= html($domain) ?>"/></svg>
        <?php if ($error || (!$v['parks'] && ($v['q'] !== '' || $filters))): ?>
          <h3>検索条件を見直してください</h3>
          <a href="#q">検索欄へ戻る</a>
        <?php elseif (!$v['parks']): ?>
          <h3><?= html($labelDomain) ?>はまだ登録されていません</h3>
          <?php if ($v['canCreate']): ?><a data-register href="<?= html($newLink) ?>"><?= html($labelDomain) ?>を登録</a><?php endif ?>
        <?php else: ?>
          <h3>一覧から<?= html($labelDomain) ?>を選択してください</h3>
          <p>同じ名称の場合は、種別・管理番号・所在地で見分けられます。</p>
          <a href="#q">名称や管理番号で検索</a>
        <?php endif ?>
      </div>
    <?php endif ?>
  </section>
</div>
