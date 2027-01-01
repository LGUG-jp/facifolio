<?php
declare(strict_types=1);

$inResults = false;
$filters = $v['filters'];
$queryUrl = $baseUrl . ($v['q'] === '' ? '' : '&q=' . rawurlencode($v['q']));
$listUrl = $queryUrl . ledgerSuffix($filters);
$classifications = [
  'area' => ['area_master_id', '地域'],
  'type' => ['type_master_id', $labelDomain . '種別'],
  'management' => ['management_category_id', '管理区分'],
];
$groupOptions = [];
$choices = [];
$areas = isset($filters['area']) ? explode('.', (string) $filters['area']) : [];
foreach ($classifications as $name => [, $label]) {
  $options = $v['options'][$name] ?? [];
  foreach ($name === 'area' ? $areas : (array) ($filters[$name] ?? []) as $id) {
    if (!isset($options[$id])) $options[$id] = '利用できない条件（ID ' . $id . '・選び直してください）';
  }
  if ($options) $choices[$name] = [$label, $options];
  if ($options || ($filters['group'] ?? '') === $name) $groupOptions[$name] = $label;
}
$choices['status'] = ['状態', LEDGER_STATUSES];
if (isset($v['progress'])) {
  $choices['judgement'] = ['稼働中の設備（全期間）', [
    'prohibited' => '最新判定に使用禁止あり',
    'repair_needed' => '最新判定に要修繕あり',
  ]];
}
$choices['show'] = ['個人設定', ['favorite' => 'お気に入り', 'recent' => '最近使用']];
if ($groupOptions) $choices['group'] = ['グループ表示', $groupOptions];
$groupKey = $classifications[$filters['group'] ?? ''][0] ?? null;
?>
<?php if ($v['saved']): ?><p class="success" role="status"><?= html($labelDomain) ?>を登録しました。</p><?php endif ?>
<?php if ($v['updated']): ?><p class="success" role="status">変更を受け付けました。</p><?php endif ?>
<?php if (!empty($v['missingFields'])): ?>
  <details class="missing-fields">
    <summary>必須項目未入力（<?= html(groupDigits(count($v['missingFields']))) ?>件）</summary>
    <?php foreach ($v['missingFields'] as $missing):
      $anchor = $missing['equipment_id'] === null ? '#detail' : '#equipment-' . $missing['equipment_id'];
      ?>
      <a href="<?= html($listUrl . '&id=' . $missing['park_id'] . $anchor) ?>"><?= html($missing['name']) ?>
        （台帳ID <?= html($missing['park_id']) ?><?= $missing['equipment_id'] ? ' ／ 設備ID ' . html($missing['equipment_id']) : '' ?>）
        <?= html($missing['label']) ?>（項目ID <?= html($missing['id']) ?>）</a>
    <?php endforeach ?>
  </details>
<?php endif ?>
<?php $display = $v['display']; ?>
<dialog id="display-options" class="ledger-dialog" aria-labelledby="display-title">
  <form action="/?page=ledger-display" method="post" id="display-form" class="fields">
    <?php csrfInput() ?>
    <input type="hidden" name="domain" value="<?= html($domain) ?>">
    <input type="hidden" name="department_id" value="<?= html($v['departmentId']) ?>">
    <input type="hidden" name="display_version" value="<?= html($display['version']) ?>">
    <h2 id="display-title"><?= html($labelDomain) ?>台帳の表示設定</h2>
    <fieldset><legend>レイアウト</legend>
      <label><input type="radio" name="panes" value="3" aria-describedby="width-hint"<?= $display['panes'] === 3 ? ' checked' : '' ?>> 3ペイン（一覧と詳細）</label>
      <label><input type="radio" name="panes" value="2" aria-describedby="width-hint"<?= $display['panes'] === 2 ? ' checked' : '' ?>> 2ペイン（右側に詳細）</label>
    </fieldset>
    <fieldset><legend>一覧の密度</legend>
      <label><input type="radio" name="density" value="standard"<?= $display['density'] === 'standard' ? ' checked' : '' ?>> 標準（52px）</label>
      <label><input type="radio" name="density" value="compact"<?= $display['density'] === 'compact' ? ' checked' : '' ?>> コンパクト（40px）</label>
    </fieldset>
    <div class="field">
      <label for="list-width">3ペインの一覧幅　<output id="width-value" for="list-width"></output></label>
      <input id="list-width" type="range" name="width" min="330" max="600" value="<?= html($display['width']) ?>" aria-describedby="width-hint">
      <small id="width-hint">一覧幅は2ペインでも設定できますが、反映されるのは3ペインのときだけです。狭い画面では設定値を変えずに表示幅を調整します。</small>
    </div>
    <?php if (isset($v['progress'])): ?>
      <label><input type="checkbox" name="progress" value="1"<?= $display['progress'] ? ' checked' : '' ?>> 一覧に点検歴を表示（全期間の点検歴あり／稼働中の設備）</label>
      <small>年度内の実績は「点検率と未点検一覧」で確認できます。</small>
    <?php endif ?>
    <label><input type="checkbox" name="motion" value="1"<?= $display['motion'] ? ' checked' : '' ?>> 動きを減らす</label>
    <small>ご本人の<?= html($labelDomain) ?>台帳に保存します。初期化しても検索条件は変わりません。</small>
    <div class="actions">
      <button class="secondary" id="display-reset">初期化</button>
      <button type="button" class="secondary" id="display-cancel">キャンセル</button>
      <button>適用</button>
    </div>
  </form>
</dialog>
<p id="display-message" role="status"></p>
<span id="record-status" role="status" hidden></span>
<?php if ($v['jumpFailed']): ?>
  <p class="alert" role="alert">移動先を表示できません。元の条件で一覧を表示しました。</p>
<?php endif ?>
<dialog id="ledger-jump" class="ledger-dialog" aria-labelledby="jump-title" aria-describedby="jump-hint">
  <div class="dialog-bar">
    <h2 id="jump-title">台帳の横断検索</h2>
    <button type="button" class="secondary" id="jump-close">閉じる</button>
  </div>
  <p id="jump-hint">候補を選んで移動すると、現在の検索語と絞り込みを解除します。</p>
  <form class="picker" role="search" action="/" method="get">
    <input type="hidden" name="page" value="ledger-search">
    <label for="jump-q">横断検索の検索語</label>
    <input id="jump-q" type="search" name="q" placeholder="名称・よみ・別名・管理番号・所在地" role="combobox" autocomplete="off" autofocus
      aria-autocomplete="list" aria-controls="jump-options" aria-expanded="false">
    <div class="popup" hidden>
      <p role="status"></p>
      <ul id="jump-options" role="listbox" aria-label="移動先の候補"></ul>
    </div>
  </form>
</dialog>
<dialog id="record-retry" class="ledger-dialog" aria-labelledby="retry-title" aria-describedby="retry-message">
  <h2 id="retry-title">台帳を読み込めません</h2>
  <p id="retry-message"></p>
  <button type="button">再試行</button>
  <a href="<?= html($listUrl) ?>#results">一覧に戻る</a>
</dialog>
<dialog id="record-peek" class="ledger-dialog" aria-labelledby="detail-title"></dialog>
<div class="panes">
  <button type="button" class="secondary" id="menu-toggle" aria-label="メニューを開く" title="メニューを開く" aria-controls="ledger-sidebar" hidden>
    <svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-menu"/></svg>
  </button>
  <details class="results" id="ledger-list" open>
    <summary id="results">
      <span><?= html($labelDomain) ?>一覧<?php if (!$error): ?>（<?= html(groupDigits(count($v['parks']))) ?>件）<?php endif ?></span>
      <?php if (isset($v['progress'])): ?>
        <small class="progress-guide row-progress"><span>全期間の点検歴あり</span>／<span>稼働中の設備</span></small>
      <?php endif ?>
      <span class="collapse-list"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-panel"/></svg>一覧を隠す</span><span class="expand-list">一覧を表示</span>
    </summary>
    <form class="ledger-search" role="search" method="get" action="/">
      <input type="hidden" name="page" value="<?= html($listPage) ?>">
      <input type="hidden" name="department_id" value="<?= html($v['departmentId']) ?>">
      <label for="q"><?= html($labelDomain) ?>一覧内を検索</label>
      <div class="picker">
        <input type="search" name="q" id="q" value="<?= html($v['q']) ?>" autocomplete="off" placeholder="名称・よみ・別名・管理番号"
          role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="suggestions"
          <?php if ($error?->field === 'q'): ?>aria-invalid="true" aria-describedby="error-q"<?php endif ?>>
        <div class="popup" hidden>
          <p role="status"></p>
          <ul id="suggestions" role="listbox" aria-label="<?= html($labelDomain) ?>の候補"></ul>
        </div>
      </div>
      <button class="find" aria-label="検索" title="検索"><span>検索</span></button>
      <p id="search-limit" class="invalid" role="alert" hidden>検索条件が長すぎます。地域の選択数か検索語を減らしてください。</p>
      <?php if (isset($choices['area'])): ?>
        <button type="button" class="secondary" id="area-toggle" popovertarget="area-options" aria-haspopup="dialog" hidden>地域<?= $areas ? ' ' . html(groupDigits(count($areas))) : '' ?></button>
        <dialog id="area-options" class="ff-guide" popover closedby="any" aria-labelledby="area-title">
          <h2 id="area-title">地域（複数選択）</h2>
          <p>選んだ地域のいずれかに一致する対象を表示します。未選択なら全地域です。</p>
          <div class="area-choices">
            <?php foreach ($choices['area'][1] as $id => $text): ?>
              <label class="choice"><input type="checkbox" value="<?= html($id) ?>"<?= in_array((string) $id, $areas, true) ? ' checked' : '' ?>><?= html($text) ?></label>
            <?php endforeach ?>
          </div>
          <div class="actions">
            <button type="button" class="secondary" id="area-clear">地域のみ解除</button>
            <button type="button" class="secondary" id="area-cancel">キャンセル</button>
            <button id="area-done">完了</button>
          </div>
        </dialog>
      <?php endif ?>
      <button type="button" class="secondary" id="filter-toggle" aria-label="絞り込み" title="絞り込み" popovertarget="ledger-filters" aria-haspopup="dialog"><svg class="menu-icon" aria-hidden="true" viewBox="0 0 24 24"><use href="/assets/icons/ui.svg#i-filter"/></svg> <span>絞り込み</span></button>
      <dialog id="ledger-filters" class="ff-guide" popover closedby="any" aria-labelledby="filter-title">
        <h2 id="filter-title">絞り込み</h2>
        <div class="fields">
          <?php foreach ($choices as $name => [$label, $options]): ?>
            <label class="field" for="filter-<?= $name ?>"><?= html($label) ?>
              <select name="<?= $name ?>" id="filter-<?= $name ?>">
                <option value=""><?= $name === 'group' ? 'グループなし' : 'すべて' ?></option>
                <?php if ($name === 'area' && count($areas) > 1): ?>
                  <option value="<?= html($filters['area']) ?>" selected>選択中の<?= html(groupDigits(count($areas))) ?>地域</option>
                <?php endif ?>
                <?php foreach ($options as $value => $text): ?>
                  <option value="<?= html($value) ?>"<?= (string) ($filters[$name] ?? '') === (string) $value ? ' selected' : '' ?>><?= html($text) ?></option>
                <?php endforeach ?>
              </select>
            </label>
          <?php endforeach ?>
          <?php if (isset($choices['judgement'])): ?>
            <small>期間を指定して未点検の設備を探すには「点検率と未点検一覧」を開いてください。</small>
          <?php endif ?>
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
      <p id="conditions-pending" role="status" hidden>検索条件が未適用です。検索すると一覧に反映されます。</p>
      <?php if ($v['q'] !== '' || $filters): ?>
        <div class="filter-chips">
          <?php foreach ($filters as $name => $value):
            $other = array_diff_key($filters, [$name => true]);
            foreach ($name === 'area' ? $areas : [$value] as $id):
              $text = $name === 'daily' ? '日常管理対象のみ' : $choices[$name][0] . '：' . $choices[$name][1][$id];
              $remaining = $other;
              if ($name === 'area' && count($areas) > 1) $remaining['area'] = implode('.', array_diff($areas, [$id]));
              ?>
              <a href="<?= html($queryUrl . ledgerSuffix($remaining)) ?>" aria-label="<?= html($text) ?>を解除"><?= html($text) ?><span aria-hidden="true">×</span></a>
            <?php endforeach ?>
          <?php endforeach ?>
          <?php if (count($areas) > 1): ?>
            <a href="<?= html($queryUrl . ledgerSuffix(array_diff_key($filters, ['area' => true]))) ?>">地域のみ解除</a>
          <?php endif ?>
          <?php if ($filters): ?><a href="<?= html($queryUrl) ?>">絞込を解除</a><?php endif ?>
          <?php if ($v['q'] !== ''): ?><a href="<?= html($baseUrl) ?>">全解除</a><?php endif ?>
        </div>
      <?php endif ?>
    </form>
    <?php if ($error): ?>
      <p class="empty">検索語を修正してから検索してください。</p>
    <?php elseif (!$v['parks']): ?>
      <div class="empty">
        <?php if (!$v['recordCount']): ?>
          <p>この所管に登録された<?= html($labelDomain) ?>はありません。</p>
        <?php elseif ($v['q'] === ''): ?>
          <p>該当する<?= html($labelDomain) ?>がありません。絞り込み条件を変更してください。</p>
        <?php else: ?>
          <p>該当する<?= html($labelDomain) ?>がありません。検索語や絞り込み条件を確認してください。</p>
        <?php endif ?>
        <?php if ($v['q'] !== ''): ?>
          <p>一覧内の検索に所在地は含まれません。横断検索で候補を選んで移動すると、一覧の検索語と絞り込みを解除します。</p>
          <button type="button" id="search-address" class="secondary" aria-haspopup="dialog" aria-controls="ledger-jump" hidden>「<?= html($v['q']) ?>」で所在地も含めて公園・施設を探す</button>
        <?php endif ?>
      </div>
    <?php else:
      $nameCounts = array_count_values(array_column($v['parks'], 'name'));
      if ($groupKey) {
        $groups = [];
        foreach ($v['parks'] as $park) $groups[$park[$groupKey] ?? 0][] = $park;
      } else {
        $groups = [$v['parks']];
      }
      ?>
      <div class="result-list">
      <div class="record-columns" aria-hidden="true">
        <span><?= html($labelDomain) ?>名・種別</span><span>管理番号</span><span>所在地</span><span>所管部署・台帳ID</span>
        <?php if (isset($v['progress'])): ?><span class="row-progress">点検歴・最新判定</span><?php endif ?>
      </div>
      <?php foreach ($groups as $groupId => $rows): ?>
        <?php if ($groupKey): ?>
          <details open data-group="<?= html($groupId) ?>">
            <summary><?= html($v['options'][$filters['group']][$groupId] ?? $rows[0][$groupKey . '_name'] ?? '未設定') ?>（<?= html(groupDigits(count($rows))) ?>件）</summary>
        <?php endif ?>
        <ul>
        <?php foreach ($rows as $park):
          $current = $selected && $park['id'] === $selected['id'];
          $inResults = $inResults || $current;
          ?>
          <li>
            <a class="record-row" id="park-<?= html($park['id']) ?>" href="<?= html($listUrl . '&id=' . $park['id']) ?>#detail"<?= $current ? ' aria-current="true"' : '' ?><?= $nameCounts[$park['name']] > 1 ? ' data-same-name' : '' ?>>
              <strong><?= html($park['name']) ?><?php if ($park['status'] !== 'active'): ?>（<?= html(LEDGER_STATUSES[$park['status']]) ?>）<?php endif ?>
                <?php if ($current): ?><span class="selected">選択中</span><?php endif ?>
                <span class="record-type"><?= html($park['type_master_id_name'] ?? '種別未設定') ?></span>
              </strong>
              <small><span>管理番号 </span><code><?= html(($park['management_no'] ?? '') === '' ? '未設定' : $park['management_no']) ?></code></small>
              <span><?= html(($park['address'] ?? '') === '' ? ($park['area_master_id_name'] ?? '所在地未設定') : $park['address']) ?></span>
              <small><?= html($park['department']) ?> · 台帳ID <?= html($park['id']) ?></small>
              <?php if (isset($v['progress'])):
                $counts = $v['progress'][$park['id']] ?? null;
                ?>
                <span class="row-progress"><?php
                  if ($counts && $counts['total']):
                    $done = groupDigits($counts['done']);
                    $total = groupDigits($counts['total']);
                    ?><span role="img" aria-label="<?= html("全期間の点検歴あり {$done}件／稼働中の設備 {$total}件") ?>">点検歴 <?= html("$done/$total") ?></span><?php
                  else: ?>点検歴 対象なし<?php endif;
                  if (!empty($counts['prohibited'])): ?> <b data-result="prohibited">× 使用禁止 <?= html(groupDigits($counts['prohibited'])) ?></b><?php endif;
                  if (!empty($counts['repair_needed'])): ?> <b data-result="repair_needed">！要修繕 <?= html(groupDigits($counts['repair_needed'])) ?></b><?php endif;
                ?></span>
              <?php endif ?>
            </a>
          </li>
        <?php endforeach ?>
        </ul>
        <?php if ($groupKey): ?></details><?php endif ?>
      <?php endforeach ?>
      </div>
    <?php endif ?>
  </details>
  <div id="list-resizer" role="separator" tabindex="0" aria-label="一覧幅" aria-controls="ledger-list"
    aria-orientation="vertical" aria-valuemin="330" aria-valuemax="600" hidden></div>
  <section id="detail" tabindex="-1" aria-labelledby="detail-title">
    <div class="detail-bar">
      <div id="peek-actions" hidden>
        <button type="button" class="secondary" id="peek-close">閉じる</button>
        <button type="button" class="secondary" id="peek-prev" disabled>前へ</button>
        <button type="button" class="secondary" id="peek-next">次へ</button>
        <?php displaySettingsButton() ?>
      </div>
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
      $canInspect = $v['inspectionRole'] === 'staff' && $selected['status'] !== 'retired';
      $tabs = ['basic' => '基本情報'];
      if (isset($v['equipmentRows'])) $tabs['equipment'] = '設備 ' . groupDigits(count($v['equipmentRows']));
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
        if ($v['inspectionRole']) $metrics += ['missing' => '未点検', 'repair' => '直近で要修繕', 'prohibited' => '最新点検で使用禁止'];
        $counts = array_fill_keys(array_keys($metrics), 0);
        foreach ($v['equipmentRows'] as $item) {
          if ($item['status'] !== 'active') continue;
          ++$counts['active'];
          if (!$v['inspectionRole']) continue;
          if ($item['latest_result'] === null) ++$counts['missing'];
          if ($item['latest_result'] === 'repair_needed') ++$counts['repair'];
          if ($item['latest_result'] === 'prohibited') ++$counts['prohibited'];
        }
        ?>
        <div class="equipment-metrics" hidden<?= isset($metrics['prohibited']) && !$counts['prohibited']
          ? ' data-prohibited="' . html($metrics['prohibited']) . '"' : '' ?>>
          <?php foreach ($metrics as $key => $label): ?>
            <?php if ($key === 'prohibited' && !$counts[$key]) continue; ?>
            <button type="button" class="secondary" data-metric="<?= $key ?>" aria-controls="panel-equipment"
              aria-label="<?= $label ?> <?= html(groupDigits($counts[$key])) ?>件を表示">
              <span><?= $label ?></span><strong><?= html(groupDigits($counts[$key])) ?></strong>
            </button>
          <?php endforeach ?>
          <?php if ($v['inspectionRole']): ?><small>稼働中の設備のみ · 全期間の最新点検結果</small><?php endif ?>
        </div>
      <?php endif ?>
      <?php if ($canInspect || ($v['canCreate'] && $selected['status'] !== 'retired')): ?>
        <div class="actions">
          <?php if ($canInspect): ?>
            <a id="inspection-entry-basic" class="button" href="<?= html('/?page=inspections' . $inspectionScope) ?>">点検を登録</a>
          <?php endif ?>
          <?php if ($v['canCreate']): ?>
            <a class="button secondary" href="<?= html('/?page=' . $editPage . $inspectionScope) ?>"><?= html($labelDomain) ?>名・属性を編集</a>
            <?php if ($domain === 'park'): ?>
              <a class="button secondary" href="<?= html('/?page=fields' . $inspectionScope) ?>">分類と追加項目を編集</a>
            <?php endif ?>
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
            <dd class="attribute"><?= html($selected[$key] === '' ? '未設定' : ($key === 'area_sqm' ? groupDigits($selected[$key]) : $selected[$key])) ?></dd>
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
        <div id="panel-work" class="record-work">
          <h4><?= html($selected['name']) ?>（台帳ID <?= html($selected['id']) ?>）の記録</h4>
          <?php if ($v['inspectionRole']): ?>
            <section>
              <h5>点検</h5>
              <div class="actions">
                <?php if ($canInspect): ?>
                  <a id="inspection-entry" class="button" href="<?= html('/?page=inspections' . $inspectionScope) ?>">点検を登録</a>
                <?php endif ?>
                <a id="inspection-history" class="button secondary" href="<?= html('/?page=inspection-history' . $inspectionScope) ?>" aria-label="点検履歴をすべて見る">すべて見る</a>
              </div>
              <?php $records = $v['recentRecords']['inspection']; require __DIR__ . '/recent-records.php' ?>
            </section>
          <?php endif ?>
          <?php if ($v['workRole']): ?>
            <section>
              <h5>作業日誌</h5>
              <div class="actions">
                <?php if ($v['workRole'] === 'staff' && $selected['status'] !== 'retired'): ?>
                  <a class="button" href="<?= html('/?page=work-log' . $inspectionScope) ?>">日誌を登録</a>
                <?php endif ?>
                <a id="work-history" class="button secondary" href="<?= html('/?page=work-history' . $inspectionScope . '&facility_id=' . $selected['id']) ?>" aria-label="作業履歴・集計をすべて見る">すべて見る</a>
              </div>
              <?php $records = $v['recentRecords']['work']; require __DIR__ . '/recent-records.php' ?>
            </section>
          <?php endif ?>
          <div class="department-totals">
            <strong><?= html($selected['department']) ?>の全公園</strong>
            <?php if ($v['inspectionRole']): ?>
              <a id="inspection-coverage" data-register href="<?= html('/?page=inspection-coverage' . $inspectionScope . '&from_detail=1') ?>">点検率と未点検一覧</a>
            <?php endif ?>
            <?php if ($v['workRole']): ?>
              <a data-register href="<?= html('/?page=work-summary' . $inspectionScope) ?>">作業日誌集計</a>
            <?php endif ?>
          </div>
        </div>
      <?php endif ?>
      <?php if (isset($tabs['repair'])):
        $repairUrl = '/?page=repairs&domain=' . $domain . '&facility_id=' . $selected['id']
          . '&department_id=' . $v['departmentId'] . '&q=' . rawurlencode($v['q']) . $v['filterSuffix'];
        ?>
        <div id="panel-repair" class="record-work">
          <h4><?= html($selected['name']) ?>（台帳ID <?= html($selected['id']) ?>）の修繕記録</h4>
          <section>
            <div class="actions">
              <?php if ($v['repairRole'] === 'staff' && $selected['status'] !== 'retired'): ?>
                <a id="repair-entry" class="button" href="<?= html($repairUrl . '&new=1') ?>">修繕を登録</a>
              <?php endif ?>
              <a id="repair-history" class="button secondary" href="<?= html($repairUrl) ?>" aria-label="修繕履歴をすべて見る">すべて見る</a>
            </div>
            <?php $records = $v['recentRecords']['repair']; require __DIR__ . '/recent-records.php' ?>
            <?php if (!empty($v['inspectionRole'])): ?>
              <?php guideButton('repair-result-guide', '「要修繕」の意味', '「要修繕」は点検時の判定です。修繕の進捗を示すものではありません。') ?>
            <?php endif ?>
          </section>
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
            <h4>写真・図面（<?= html(groupDigits(count($v['attachmentRows']))) ?>件）</h4>
            <?php $manage = $v['canCreate'] && $selected['status'] !== 'retired';
              $attachmentUrl = '/?page=attachments' . ($domain === 'facility' ? '&domain=facility' : ''); ?>
            <a class="button secondary" href="<?= html($attachmentUrl . $inspectionScope) ?>"><?= $manage ? '添付を登録・管理' : '添付の詳細一覧' ?></a>
          </div>
          <?php if (!$v['attachmentRows']): ?>
            <p class="empty">この<?= html($labelDomain) ?>には写真・図面が登録されていません。</p>
          <?php else: ?>
            <ul class="attachment-gallery">
            <?php foreach ($v['attachmentRows'] as $file):
              $base = $attachmentUrl . '&department_id=' . $v['departmentId'] . '&id=' . $selected['id']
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
                <a data-register href="<?= html($attachmentUrl . $inspectionScope . '#attachment-' . $file['id']) ?>"><?= $manage ? '管理' : '詳細' ?>（添付 ID <?= html($file['id']) ?>）</a>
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
          <a href="#q">名称や管理番号で検索</a>
        <?php endif ?>
      </div>
    <?php endif ?>
  </section>
</div>
