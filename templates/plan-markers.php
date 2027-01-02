<?php
declare(strict_types=1);

$plan = $v['plan'];
$drawing = $plan['drawing'];
$revision = $drawing['current_revision'];
$filters = ledgerFilters($_GET, 'back_');
$identity = ['plan' => $drawing['id'], 'revision' => $revision];
$planUrl = $url . ledgerSuffix($identity);
$photo = $url . ledgerSuffix(['attachment_id' => $drawing['id'], 'revision' => $revision, 'file' => 'original']);
?>
<section id="plan" aria-labelledby="plan-title">
  <div class="media-bar">
    <h2 id="plan-title"><?= html($facility['name']) ?>（台帳 ID <?= html($facility['id']) ?>） ／ <?= html($drawing['original_filename']) ?> （第<?= html($revision) ?>版）</h2>
    <a class="button secondary" href="<?= html($url . '#attachment-' . $drawing['id']) ?>">添付一覧に戻る</a>
  </div>
  <?php if ($plan['saved']): ?>
    <p class="success" role="status">設備 ID <?= html($plan['selected']) ?> の<?= html(['place' => '配置', 'move' => '移動', 'clear' => '配置解除'][$plan['saved']]) ?>を受け付けました。</p>
  <?php endif ?>
  <?php if ($revision > 1): ?><p>旧版の位置は引き継いでいません。この版の図面で位置を確認してください。</p><?php endif ?>
  <div class="plan-grid">
    <div>
      <div class="media-bar">
        <label>表示倍率 <select id="plan-zoom">
          <?php foreach ([50, 75, 100, 150, 200, 300] as $zoom): ?>
            <option <?= $zoom === 100 ? 'selected' : '' ?> value="<?= $zoom ?>"><?= $zoom ?>%</option>
          <?php endforeach ?>
        </select></label>
        <span>図面の番号を選ぶと設備詳細が開きます。</span>
      </div>
      <div class="plan-scroll" tabindex="0" role="region" aria-label="図面表示範囲">
        <div id="plan-image">
          <img src="<?= html($photo) ?>" alt="<?= html($facility['name']) ?>の配置図">
          <span id="plan-preview" hidden>＋</span>
        </div>
      </div>
      <p id="plan-load" role="status">図面を読み込んでいます。位置の操作には JavaScript が必要です。</p>
    </div>
    <div>
      <h3>設備の位置（対象 <?= count($plan['equipment']) ?> 件）</h3>
      <?php if (!$plan['equipment']): ?><p>配置できる稼働中の設備がありません。</p>
      <?php elseif (!$plan['edit']): ?><p>閲覧のみ</p>
      <?php else: ?>
        <form id="plan-form" action="<?= html($actionUrl) ?>" method="post" data-actor="<?= html($v['user']['id']) ?>" hidden>
          <?php csrfInput(); foreach ($state['back'] + $identity + ['version' => $drawing['version'], 'key' => newKey()] as $field => $value): ?>
            <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
          <?php endforeach ?>
          <strong id="plan-selection"></strong>
          <p>図面をクリックするか、左上を基準に位置を指定してください。</p>
          <div class="plan-coordinates">
            <label>左から（%）<input type="number" min="0" max="100" step="0.0001" required name="x"></label>
            <label>上から（%）<input type="number" min="0" max="100" step="0.0001" required name="y"></label>
          </div>
          <div class="actions">
            <button id="plan-save">配置する</button>
            <button type="button" class="secondary" id="plan-cancel">取消</button>
            <button type="button" class="danger" id="plan-clear">配置を解除</button>
          </div>
          <div class="alert" role="alert" tabindex="-1" hidden></div>
          <a href="/?page=login" target="_blank" rel="noopener" id="plan-login" hidden>別のタブで再ログイン</a>
          <button type="button" class="secondary" id="plan-review" hidden>最新の位置を確認して再編集</button>
          <a href="<?= html($planUrl) ?>" hidden id="plan-reload">変更を破棄して再読込</a>
        </form>
      <?php endif ?>
      <ol id="plan-list">
        <?php foreach ($plan['equipment'] as $equipment):
          $eid = $equipment['id'];
          $detailUrl = '/?page=' . LEDGERS[$facility['domain']] . ledgerSuffix($state['back'] + $filters + $identity + ['selected' => $eid]) . '#equipment-' . $eid;
          ?>
          <li data-equipment="<?= $eid ?>" data-version="<?= $equipment['equipment_version'] ?>" data-marker="<?= $equipment['marker_version'] ?>"
              data-x="<?= html((string)$equipment['x']) ?>" data-y="<?= html((string)$equipment['y']) ?>"
              <?= $eid === $plan['selected'] ? 'aria-current="true"' : '' ?>>
            <strong><?= html($equipment['name']) ?> ／ ID <?= $eid ?></strong>
            <div>管理番号 <?= html($equipment['management_no'] ?? '未登録') ?></div>
            <?php if ($equipment['x'] !== null): ?><a href="<?= html($detailUrl) ?>">設備詳細</a>
            <?php else: ?><span>未配置</span><?php endif ?>
            <?php if ($plan['edit']): ?><button type="button" class="secondary" disabled><?= $equipment['x'] === null ? '配置' : '移動・解除' ?></button><?php endif ?>
          </li>
        <?php endforeach ?>
      </ol>
    </div>
  </div>
</section>
