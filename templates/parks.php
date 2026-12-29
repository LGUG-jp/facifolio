<?php
declare(strict_types=1);

$selected = $v['selected'];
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
<form class="search" role="search" method="get" action="/">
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
  <button class="secondary find">検索</button>
  <?php if ($v['q'] !== '' || $filters): ?><a href="<?= html($baseUrl) ?>">条件を解除</a><?php endif ?>
  <details class="filters"<?= $filters ? ' open' : '' ?>>
    <summary>絞り込み・表示設定</summary>
    <div class="search">
      <?php foreach ($choices as $name => [$label, $options]): ?>
        <label for="filter-<?= $name ?>"><?= html($label) ?>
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
      <button class="secondary">条件を適用</button>
    </div>
  </details>
  <?php if ($error?->field === 'q'): ?><strong class="invalid" id="error-q"><?= html($error->getMessage()) ?></strong><?php endif ?>
</form>
<div class="panes">
  <nav aria-label="<?= html($labelDomain) ?>台帳の操作">
    <details>
      <summary>メニュー</summary>
      <?php if (!empty($v['inspectionRole'])): ?>
        <a data-register href="/?page=inspection-coverage<?= html(ledgerSuffix([
          'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
        ] + $v['backFilters'])) ?>">所管の点検率と未点検一覧</a>
      <?php endif ?>
      <?php if (!empty($v['workRole'])): ?>
        <a data-register href="/?page=work-summary<?= html(ledgerSuffix([
          'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
        ] + $v['backFilters'])) ?>">所管の作業日誌集計</a>
      <?php endif ?>
      <a href="/?page=history&amp;<?= html(http_build_query([
        'domain' => $domain, 'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
      ] + $v['backFilters'], '', '&', PHP_QUERY_RFC3986)) ?>">年度別登録履歴</a>
      <?php if (!empty($v['utilityAvailable'])): ?>
        <?php $utilityScope = ledgerSuffix([
          'domain' => $domain, 'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
        ] + $v['backFilters']); ?>
        <?php if (!empty($v['utilityBatch'])): ?>
          <a data-register href="/?page=utility-batch<?= html($utilityScope) ?>">光熱費の月次一括入力</a>
        <?php endif ?>
        <a data-register href="/?page=utility-summary<?= html($utilityScope) ?>">光熱費の年度集計・前年同月比較</a>
      <?php endif ?>
      <?php if (!empty($v['reportAvailable']) && !$error): ?>
        <a data-register href="/?page=<?= $domain ?>-report<?= html(ledgerSuffix([
          'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $v['q'],
        ] + $v['backFilters'])) ?>">帳票用CSVを出力</a>
      <?php endif ?>
      <?php if (!empty($v['importAvailable'])): ?>
        <a data-register href="/?page=<?= $domain ?>-csv&amp;create=1<?= html(ledgerSuffix([
          'layout' => $v['importLayout'] ?: null,
          'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
        ] + $v['backFilters'])) ?>"><?= html($labelDomain) ?>をCSVで新規登録</a>
      <?php endif ?>
      <?php if ($v['csvAvailable']): ?>
        <a data-register href="/?page=park-csv<?= html(ledgerSuffix([
          'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
        ] + $v['backFilters'])) ?>">追加項目をCSVで更新</a>
      <?php endif ?>
      <?php if (!empty($v['repairRole'])): ?>
        <a data-register href="/?page=repairs&amp;recent=summary<?= html(ledgerSuffix([
          'domain' => $domain, 'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
        ] + $v['backFilters'])) ?>">最近の修繕</a>
      <?php endif ?>
      <?php if (!empty($v['repairAvailable'])): ?>
        <a data-register href="/?page=repairs&amp;<?= html(http_build_query([
          'domain' => $domain, 'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
        ] + $v['backFilters'], '', '&', PHP_QUERY_RFC3986)) ?>">修繕履歴を横断検索</a>
      <?php endif ?>
      <a href="<?= html($baseUrl) ?>"><?= html($labelDomain) ?>一覧</a>
      <?php if ($v['canCreate']): ?><a data-register href="<?= html($newLink) ?>"><?= html($labelDomain) ?>の登録</a><?php endif ?>
      <?php if ($selected): ?><a href="#detail">選択中の<?= html($labelDomain) ?>へ</a><?php endif ?>
    </details>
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
  </nav>
  <details class="results" open>
    <summary id="results"><?= html($labelDomain) ?>一覧<?php if (!$error): ?>（<?= count($v['parks']) ?>件）<?php endif ?></summary>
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
            <a id="park-<?= html($park['id']) ?>" href="<?= html($listUrl . '&id=' . $park['id']) ?>#detail"<?= $current ? ' aria-current="true"' : '' ?>>
              <strong><?= html($park['name']) ?><?php if ($park['status'] !== 'active'): ?>（<?= html(LEDGER_STATUSES[$park['status']]) ?>）<?php endif ?></strong>
              <?php if ($current): ?><span class="selected">選択中</span><?php endif ?>
              <small><code>台帳ID <?= html($park['id']) ?></code> ／ <?= html($park['department']) ?>
                ／ 管理番号 <?= html(($park['management_no'] ?? '') === '' ? '未設定' : $park['management_no']) ?>
                ／ <?= html(($park['address'] ?? '') === '' ? ($park['area_master_id_name'] ?? '所在地未設定') : $park['address']) ?></small>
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
    <h2 id="detail-title"><?= html($labelDomain) ?>詳細</h2>
    <?php if ($selected): ?>
      <h3><?= html($selected['name']) ?></h3>
      <dl>
        <dt>台帳ID</dt><dd><code><?= html($selected['id']) ?></code></dd>
        <dt>版</dt><dd><?= html($selected['version']) ?></dd>
        <dt>所管部署</dt><dd><?= html($selected['department']) ?></dd>
        <dt>登録日時</dt><dd><time datetime="<?= html($selected['created_at']) ?>"><?= html((new DateTimeImmutable($selected['created_at']))->format('Y年n月j日 H:i:s')) ?></time></dd>
        <?php foreach (LEDGER_ATTRIBUTES as $key => $label):
          $value = match ($key) {
            'status' => LEDGER_STATUSES[$selected['status']],
            'daily' => $selected['daily'] ? '対象' : '対象外',
            default => $selected[$key] === '' ? '未設定' : $selected[$key],
          };
          ?>
          <dt><?= html($label) ?></dt><dd class="attribute"><?= html($value) ?></dd>
        <?php endforeach ?>
        <?php foreach ($classifications as [$key, $label]): ?>
          <?php if (isset($selected[$key])): ?>
            <dt><?= html($label) ?></dt>
            <dd><?= html($selected[$key . '_name']) ?>（ID <?= html($selected[$key]) ?>）</dd>
          <?php endif ?>
        <?php endforeach ?>
        <?php $entity = 'facility'; $row = $selected; require __DIR__ . '/fields-detail.php' ?>
      </dl>
      <?php $inspectionScope = '&department_id=' . $v['departmentId'] . '&id=' . $selected['id'] . '&q=' . rawurlencode($v['q']) . $v['filterSuffix'] ?>
      <div class="actions">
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
        <?php if (!empty($v['workRole'])): ?>
          <a class="button secondary" href="<?= html('/?page=work-history' . $inspectionScope) ?>">作業履歴・集計</a>
        <?php endif ?>
        <?php if (($v['workRole'] ?? null) === 'staff' && $selected['status'] !== 'retired'): ?>
          <a class="button" href="<?= html('/?page=work-log' . $inspectionScope) ?>">日誌を登録</a>
        <?php endif ?>
        <?php if (!empty($v['attachmentsAvailable'])): ?>
          <a class="button secondary" href="<?= html('/?page=attachments' . $inspectionScope) ?>">写真・図面</a>
        <?php endif ?>
        <?php if (!empty($v['utilityAvailable'])): ?>
          <a class="button secondary" href="<?= html('/?page=utility&domain=' . $domain . $inspectionScope) ?>">光熱費の契約</a>
        <?php endif ?>
        <?php if (!empty($v['repairRole'])):
          $repairUrl = '/?page=repairs&domain=' . $domain . '&facility_id=' . $selected['id']
            . '&department_id=' . $v['departmentId'] . '&q=' . rawurlencode($v['q']) . $v['filterSuffix'];
          ?>
          <a class="button secondary" href="<?= html($repairUrl) ?>">修繕履歴</a>
          <?php if ($v['repairRole'] === 'staff' && $selected['status'] !== 'retired'): ?>
            <a class="button" href="<?= html($repairUrl . '&new=1') ?>">修繕を登録</a>
          <?php endif ?>
        <?php endif ?>
        <?php if (!empty($v['inspectionRole'])): ?>
          <a class="button secondary" href="<?= html('/?page=inspection-history' . $inspectionScope) ?>">点検履歴</a>
        <?php endif ?>
        <?php if (($v['inspectionRole'] ?? null) === 'staff'): ?>
          <a class="button" href="<?= html('/?page=inspections' . $inspectionScope) ?>">点検を登録</a>
        <?php endif ?>
        <?php if ($v['canCreate'] && $selected['status'] !== 'retired'): ?>
          <a class="button" href="<?= html('/?page=' . $editPage . $inspectionScope) ?>"><?= html($labelDomain) ?>名・属性を編集</a>
          <?php if ($domain === 'park'): ?>
          <a class="button secondary" href="<?= html('/?page=fields' . $inspectionScope) ?>">分類と追加項目を編集</a>
          <?php endif ?>
        <?php endif ?>
        <?php if ($inResults): ?>
          <a href="#park-<?= html($selected['id']) ?>">一覧の選択行へ</a>
        <?php else: ?>
          <span>選択中の<?= html($labelDomain) ?>は検索条件に一致しません。</span>
        <?php endif ?>
        <a href="<?= html($listUrl) ?>#results">選択を解除</a>
      </div>
      <?php if (isset($v['equipmentRows'])) require __DIR__ . '/equipment-list.php' ?>
    <?php else: ?>
      <p class="empty"><?= html($labelDomain) ?>一覧で名称を選ぶと、詳細を表示します。</p>
    <?php endif ?>
  </section>
</div>
