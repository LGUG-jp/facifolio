<?php
declare(strict_types=1);

$recent = $v['repairs']['recent'];
$summary = ($recent['mode'] ?? '') === 'summary';
$facilities = $v['repairs']['facilities'];
$editable = array_filter($facilities, fn($item) => $item['role'] === 'staff');
$canAdd = array_filter($editable, fn($item) => $item['status'] !== 'retired');
?>
<div class="heading">
  <?php if ($recent && !$summary): ?>
    <a id="back" href="/?page=<?= html($v['recentReturn']) ?>">最近の修繕に戻る</a>
  <?php else: ?>
    <a id="back" href="/?page=<?= html($v['detail']) ?>#<?= $v['historyAnchor'] ?? 'detail' ?>"><?= html($labelDomain) ?>台帳に戻る</a>
  <?php endif ?>
  <?php if ($canAdd && !$recent): ?><button id="create" hidden>修繕を登録</button><?php endif ?>
</div>
<noscript>修繕履歴の表示と登録には JavaScript を有効にしてください。</noscript>
<p class="success" id="saved" tabindex="-1" role="status" hidden></p>
<section class="fields" id="history" aria-label="修繕の検索と集計"
  data-repairs="<?= html(json_encode($v['repairs'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
  <?php if (array_any($v['repairs']['records'], fn($row) => !empty($row['project']))): ?>
    <div class="heading"><strong>費用合計は単独修繕のみ</strong>
      <?php guideButton('repair-total-guide', '修繕の件数と費用', '件数には工事の修繕も含みます。工事の実績は支払で確認してください。') ?>
    </div>
  <?php endif ?>
  <?php if ($summary): ?>
    <h2>最近の修繕（<?= html($recent['name']) ?>）</h2>
    <p>修繕日　<?= html($recent['from']) ?> ～ <?= html($recent['to']) ?>（30日間）</p>
    <div class="repair-summary">
      <strong id="total"></strong>
      <a class="button" id="all-repairs">同じ条件で明細を開く</a>
    </div>
    <h3 id="recent-count"></h3>
    <ol id="recent-list" class="fields"></ol>
  <?php else: ?>
  <form id="filters" class="repair-grid" role="search">
    <div id="filter-errors" class="alert full" role="alert" tabindex="-1" hidden></div>
    <label class="field wide"><?= html($labelDomain) ?>（<?= html($recent['name'] ?? '閲覧できる全所管') ?>）
      <select name="facility_id"></select>
    </label>
    <label class="field">修繕時の<?= html($labelDomain) ?>種別<select name="type"></select></label>
    <label class="field" id="equipment-filter">設備<select name="equipment_id"></select></label>
    <label class="field">修繕日<input type="date" name="repaired_on" id="filter-repaired-on"></label>
    <label class="field">年度（4月始まり）<input type="text" inputmode="numeric" name="year" id="filter-year" placeholder="西暦4桁" pattern="[0-9]{4}"></label>
    <label class="field">開始日<input type="date" name="from" id="filter-from"></label>
    <label class="field">終了日<input type="date" name="to" id="filter-to"></label>
    <label class="field wide">語句（対象・理由・内容・業者など）<input type="search" name="q"></label>
    <div class="search wide"><button>検索</button><button class="secondary" type="reset">条件を解除</button></div>
  </form>
  <div class="repair-summary" role="status" tabindex="-1" id="total">
    <span id="range"></span>
    <h2 id="amount"></h2>
  </div>
  <div class="inspection-table" id="results" role="region" aria-label="有効な修繕明細" tabindex="0">
    <table aria-label="有効な修繕明細">
      <thead><tr>
        <th scope="col">修繕日</th><th scope="col"><?= html($labelDomain) ?>・当時の所管</th>
        <th scope="col">設備・対象名称</th><th scope="col">修繕内容・理由</th>
        <th scope="col">業者</th><th scope="col" class="yen">費用（円）</th><th scope="col">操作</th>
      </tr></thead>
      <tbody id="records"></tbody>
    </table>
  </div>
  <details id="cancelled" hidden><summary>取消済み（集計対象外）</summary><ul></ul></details>
  <?php endif ?>
</section>
<?php if ($editable): ?>
  <div class="ff-progress" id="progress" role="status"></div>
  <form id="editor" class="fields" method="post" action="/?page=repairs&amp;domain=<?= html($domain) ?>" data-user="<?= $v['user']['id'] ?>" hidden novalidate>
    <?php csrfInput() ?>
    <?php if ($recent): ?><input type="hidden" name="recent_department" value="<?= $recent['department'] ?>"><?php endif ?>
    <input type="hidden" name="key" value="<?= html($v['key']) ?>">
    <h2 id="operation" tabindex="-1"></h2>
    <div id="errors" class="alert" role="alert" tabindex="-1" hidden></div>
    <section id="conflict" class="fields" hidden>
      <h2>保存された最新値と入力値を比較してください</h2>
      <table aria-label="先行更新との比較">
        <thead><tr><th scope="col">項目</th><th scope="col" id="latest"></th><th scope="col">入力値</th></tr></thead>
        <tbody id="differences"></tbody>
      </table>
      <div class="search">
        <button type="button" id="rebase">最新の版を基に入力値を再編集</button>
        <button type="button" class="secondary" id="discard">入力を破棄して最新の記録を表示</button>
      </div>
    </section>
    <fieldset id="inputs" class="repair-grid">
      <label class="field" id="narrow"><?= html($labelDomain) ?>候補の絞り込み<input type="search" id="keyword" autocomplete="off"></label>
      <label class="field wide"><span><?= html($labelDomain) ?><span class="required">必須</span></span>
        <select name="facility_id" id="facility_id" required></select>
      </label>
      <label class="field"><span>修繕日<span class="required">必須</span></span><input type="date" name="repaired_on" id="repaired_on" required></label>
      <p id="selection" class="full"></p>
      <label class="field wide" id="equipment-choice">設備（任意）<select name="equipment_id" id="equipment_id"></select></label>
      <label class="field wide"><span>対象名称<span class="required">必須</span></span><input name="target_name" id="target_name" maxlength="100" required placeholder="例　北側の園路"></label>
      <label class="field wide"><span>理由<span class="required">必須</span></span><textarea name="reason" id="reason" rows="3" maxlength="500" required></textarea></label>
      <label class="field wide"><span>修繕内容<span class="required">必須</span></span><textarea name="content" id="content" rows="3" maxlength="1000" required></textarea></label>
      <label class="field wide">業者（任意）<select name="vendor_id" id="vendor_id"></select></label>
      <label class="field wide"><span>費用（半角整数）<span class="required">必須</span></span><span class="repair-cost"><input name="amount_yen" id="amount_yen" inputmode="numeric" required>円</span></label>
      <fieldset class="full fields" id="source" tabindex="-1">
        <legend>修繕当時の所管・種別の根拠</legend>
        <div class="search">
          <label><input type="radio" name="source" value="auto" id="auto" checked> 履歴を適用し、履歴がない項目は不明とする</label>
          <label><input type="radio" name="source" value="estimated" id="estimated"> 不明な項目を最古の履歴から推定する</label>
          <label id="confirm-option" hidden><input type="radio" name="source" value="confirmed" id="confirmed"> 原資料で確認する</label>
        </div>
        <p>同じ修繕日のまま訂正する場合は、登録時の根拠を引き継げます。適用結果は保存前に確認してください。</p>
        <fieldset class="repair-grid" id="evidence" disabled hidden>
          <legend class="full">原資料で確認した名称（当時の履歴がない項目に限り適用）</legend>
          <label class="field"><span>参照番号<span class="required">必須</span></span><input name="confirmation_reference" id="confirmation_reference"></label>
          <label class="field">当時の所管名<input name="department_name_at_event" id="department_name_at_event"></label>
          <label class="field">当時の<?= html($labelDomain) ?>種別名<input name="type_name_at_event" id="type_name_at_event"></label>
          <label class="field" id="equipment-evidence">当時の設備種別名<input name="equipment_type_name_at_event" id="equipment_type_name_at_event"></label>
        </fieldset>
      </fieldset>
    </fieldset>
    <label class="field" id="change"><span>訂正・取消の理由<span class="required">必須</span></span>
      <textarea id="change_reason" name="change_reason" rows="2" maxlength="500"></textarea>
    </label>
    <div class="actions">
      <button type="button" class="secondary" id="close">入力をやめる</button>
      <button type="button" id="retry" hidden>同じ内容で再試行</button>
      <button id="preview">内容を確認</button>
    </div>
  </form>
  <dialog class="sheet" id="review" aria-labelledby="review-title">
    <h2 id="review-title"></h2>
    <dl id="summary"></dl>
    <div class="actions">
      <button class="repair-danger" id="void-save" hidden>取消を確定</button>
      <button class="secondary" id="revise" autofocus>入力に戻る</button>
      <button class="secondary" id="again">保存して続けて登録</button>
      <button id="save">保存</button>
    </div>
  </dialog>
<?php endif ?>
