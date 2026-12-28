<?php
declare(strict_types=1);

$selected = $v['selected'];
$inResults = false;
$baseUrl = '/?page=' . $listPage . '&department_id=' . $v['departmentId'];
$listUrl = $baseUrl . ($v['q'] === '' ? '' : '&q=' . rawurlencode($v['q']));
?>
<?php if ($v['saved']): ?><p class="success" role="status"><?= html($labelDomain) ?>を登録しました。</p><?php endif ?>
<?php if ($v['updated']): ?><p class="success" role="status">変更を受け付けました。現在の<?= html($labelDomain) ?>詳細を表示しています。</p><?php endif ?>
<form class="search" role="search" method="get" action="/">
  <input type="hidden" name="page" value="<?= html($listPage) ?>">
  <input type="hidden" name="department_id" value="<?= html($v['departmentId']) ?>">
  <label for="q"><?= html($labelDomain) ?>名 <small>100文字以内</small></label>
  <input type="search" name="q" id="q" value="<?= html($v['q']) ?>"
    <?php if ($error?->field === 'q'): ?>aria-invalid="true" aria-describedby="error-q"<?php endif ?>>
  <button class="secondary">検索</button>
  <?php if ($v['q'] !== ''): ?><a href="<?= html($baseUrl) ?>">条件を解除</a><?php endif ?>
  <?php if ($error?->field === 'q'): ?><strong class="invalid" id="error-q"><?= html($error->getMessage()) ?></strong><?php endif ?>
</form>
<div class="panes">
  <nav aria-label="<?= html($labelDomain) ?>台帳の操作">
    <details>
      <summary>メニュー</summary>
      <a href="/?page=history&amp;<?= html(http_build_query([
        'domain' => $domain, 'department_id' => $v['departmentId'], 'id' => $selected['id'] ?? null, 'q' => $error ? '' : $v['q'],
      ], '', '&', PHP_QUERY_RFC3986)) ?>">年度別登録履歴</a>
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
      <p class="empty"><?= $v['q'] === '' ? '登録された' . $labelDomain . 'はありません。' : '該当する' . $labelDomain . 'がありません。検索条件を変更してください。' ?></p>
    <?php else: ?>
      <ul>
        <?php foreach ($v['parks'] as $park):
          $current = $selected && $park['id'] === $selected['id'];
          $inResults = $inResults || $current;
          ?>
          <li>
            <a id="park-<?= html($park['id']) ?>" href="<?= html($listUrl . '&id=' . $park['id']) ?>#detail"<?= $current ? ' aria-current="true"' : '' ?>>
              <strong><?= html($park['name']) ?></strong>
              <?php if ($current): ?><span class="selected">選択中</span><?php endif ?>
              <small><code>台帳ID <?= html($park['id']) ?></code> ／ <?= html($park['department']) ?></small>
            </a>
          </li>
        <?php endforeach ?>
      </ul>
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
        <?php if ($domain === 'park'): ?>
        <?php foreach (PARK_CLASSIFICATIONS as $key => [, $label]): ?>
          <?php if (isset($selected[$key])): ?>
            <dt><?= html($label) ?></dt>
            <dd><?= html($selected[$key . '_name']) ?>（ID <?= html($selected[$key]) ?>）</dd>
          <?php endif ?>
        <?php endforeach ?>
        <?php $entity = 'facility'; $row = $selected; require __DIR__ . '/fields-detail.php' ?>
        <?php endif ?>
      </dl>
      <?php $fieldsUrl = '/?page=fields&department_id=' . $v['departmentId'] . '&id=' . $selected['id'] . '&q=' . rawurlencode($v['q']); ?>
      <?php $inspectionScope = '&department_id=' . $v['departmentId'] . '&id=' . $selected['id'] . '&q=' . rawurlencode($v['q']) ?>
      <div class="actions">
        <?php if (!empty($v['inspectionRole'])): ?>
          <a class="button secondary" href="<?= html('/?page=inspection-history' . $inspectionScope) ?>">点検履歴</a>
        <?php endif ?>
        <?php if (($v['inspectionRole'] ?? null) === 'staff'): ?>
          <a class="button" href="<?= html('/?page=inspections' . $inspectionScope) ?>">点検を登録</a>
        <?php endif ?>
        <?php if ($v['canCreate']): ?>
          <a class="button" href="<?= html('/?page=' . $editPage . '&department_id=' . $v['departmentId'] . '&id=' . $selected['id'] . '&q=' . rawurlencode($v['q'])) ?>"><?= html($labelDomain) ?>名を編集</a>
          <?php if ($domain === 'park'): ?>
          <a class="button secondary" href="<?= html($fieldsUrl) ?>">分類と追加項目を編集</a>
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
