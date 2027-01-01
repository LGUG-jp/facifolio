<?php
declare(strict_types=1);

$batch = $v['batch'];
$params = $batch['params'];
$unit = $params['utility_type'] === 'electricity' ? 'kWh' : 'm³';
$context = $batch['department'] . ' ／ ' . $params['billing_ym'] . ' ／ ' . UTILITY_TYPES[$params['utility_type']];
$describe = static fn(array $snapshot): string => ($snapshot['department_name_at_event'] ?? '所管不明') . ' ／ '
  . ($snapshot['type_unset_at_event'] ? '種別未設定' : ($snapshot['type_name_at_event'] ?? '種別不明'));
$stateOptions = static function (): void { ?>
  <option value="">選択</option>
  <?php foreach (UTILITY_STATES as $code => $label): ?>
    <option value="<?= html($code) ?>"><?= html($label) ?></option>
  <?php endforeach;
};
?>
<form method="get" action="/" class="search">
  <?php foreach (array_diff_key($params, ['billing_ym' => true, 'utility_type' => true]) as $name => $value): ?>
    <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <label class="field">対象年月（必須）<input type="month" name="billing_ym" value="<?= html($params['billing_ym']) ?>" required></label>
  <label class="field">料金種別<select name="utility_type">
    <?php foreach (UTILITY_TYPES as $code => $label): ?>
      <option value="<?= html($code) ?>"<?= $params['utility_type'] === $code ? ' selected' : '' ?>><?= html($label) ?></option>
    <?php endforeach ?>
  </select></label>
  <button class="secondary">再検索</button>
  <a href="<?= html($batch['back']) ?>">台帳に戻る・所管を変更</a>
</form>
<h2 class="batch-destination"><?= html($context) ?>（<?= html($unit) ?>・円）</h2>
<?php if (!$batch['rows']): ?>
  <p class="empty">この条件の契約はありません。</p>
<?php else: ?>
  <noscript>一括入力には JavaScript が必要です。契約のリンクから個別に登録できます。</noscript>
  <form id="utility-batch" method="post" action="/?page=utility-batch&amp;domain=<?= html($domain) ?>"
      data-actor="<?= html($v['user']['id']) ?>" data-unit="<?= html($unit) ?>">
    <?php csrfInput() ?>
    <input type="hidden" name="key" value="<?= html(newKey()) ?>">
    <input type="hidden" name="revision" value="<?= html($batch['revision']) ?>">
    <?php foreach (['department_id', 'billing_ym', 'utility_type'] as $name): ?>
      <input type="hidden" name="<?= html($name) ?>" value="<?= html($params[$name]) ?>">
    <?php endforeach ?>
  </form>
  <div id="operation-error" class="alert" tabindex="-1" role="alert" hidden></div>
  <div id="notice" tabindex="-1" role="alert" hidden></div>
  <div id="reauth" hidden>
    <a href="/?page=login" target="_blank" rel="noopener">別のタブで同じ職員としてログイン</a>
    <button id="resume" class="secondary">ログイン後に権限を確認して再開</button>
    <p role="status" id="resume-status"></p>
  </div>
  <section class="fields" id="editor" aria-label="契約別の明細">
    <div class="search">
      <label class="field">台帳名・ID・管理主体<input type="search" id="narrow"></label>
      <button class="secondary" id="show">すべて再表示</button>
      <button class="secondary" id="errors" hidden>エラー行のみ表示</button>
      <button class="secondary" id="reset-targets" hidden>対象の選択をやり直す</button>
      <button class="secondary" id="all">表示中を全選択</button>
      <button class="secondary" id="none">表示中の選択を解除</button>
    </div>
    <div class="search batch-tools">
      <label>一括設定（状態のみ）<select id="bulk"><?php $stateOptions() ?></select></label>
      <button id="apply" class="secondary">選択行に適用</button>
      <label><input type="checkbox" id="include"> 次の適用・複製・登録確認に<span id="include-label">非表示の選択も含める</span></label>
    </div>
    <details class="batch-help"><summary>入力条件・貼り付け・複製・キー操作</summary>
      <p>実測は 0 以上の整数・小数、料金は 0 円以上の整数です。使用量不明なら使用量を、請求なしなら両方を空欄にします。</p>
      <p>状態（実測・使用量不明・請求なし）、使用量、料金の順で、開始欄からタブ区切りで貼り付けます。表示中の連続した入力可能行に限ります。空欄は消去します。</p>
      <p>複製はこの 3 項目だけを他の選択行に写します。貼り付けても選択は変わりません。Tab と Shift+Tab で前後、数値欄では Enter と Shift+Enter で上下に移動できます。</p>
    </details>
    <div class="batch-counts">
      <strong role="status" id="counts"></strong>
      <span>適用・複製・貼り付けでは登録されません。</span>
    </div>
    <div class="inspection-table batch-table batch-grid" tabindex="0" role="region" aria-label="光熱費入力表">
      <table>
        <thead><tr>
          <th scope="col">選択<br>契約 ID</th><th scope="col"><?= html($labelDomain) ?>・契約（別タブ）／ 管理主体</th><th scope="col">検針日</th>
          <th scope="col">使用量の状態<br>（必須）</th><th scope="col">使用量（<?= html($unit) ?>）<br>実測時必須</th>
          <th scope="col">料金（円）<br>空欄は未入力</th><th scope="col">検針日当時の所管・種別</th><th scope="col">値の複製</th>
        </tr></thead>
        <tbody>
        <?php foreach ($batch['rows'] as $row):
          $id = $row['id'];
          $history = $row['history'] ?? null;
          $identity = $row['facility_name'] . '（台帳 ID ' . $row['facility_id'] . '）契約 ID ' . $id . ' ／ ' . $row['manager']; ?>
          <tr <?php if ($history): ?>data-contract-key="<?= html($id) ?>" data-estimate-revision="<?= html($history['revision']) ?>"
              data-facility-id="<?= html($row['facility_id']) ?>" data-facility-version="<?= html($row['facility_version']) ?>"
              data-version="<?= html($row['version']) ?>" data-grant="<?= html($row['grant'] ?? '') ?>"<?php endif ?>>
            <th scope="row">
              <?php if ($history): ?>
                <label class="choice"><input type="checkbox" aria-label="契約 ID <?= html($id) ?> を選択"><span><?= html($id) ?></span></label>
              <?php else: ?><?= $row['usage_state'] !== null ? '登録済み' : ($row['status'] === 'retired' ? '廃止' : '要確認') ?><?php endif ?>
            </th>
            <td data-target><a href="<?= html($row['url']) ?>" target="_blank" rel="noopener"><?= html($identity) ?></a></td>
            <td><span data-reading tabindex="-1"><?= html($row['reading_date'] ?? '検針日未確認') ?></span></td>
            <?php if ($history): ?>
              <td><select data-field="usage_state" aria-label="契約 ID <?= html($id) ?> 使用量の状態" required><?php $stateOptions() ?></select></td>
              <td><input inputmode="decimal" data-field="usage_amount" aria-label="契約 ID <?= html($id) ?> 使用量（<?= html($unit) ?>）"></td>
              <td><input inputmode="numeric" data-field="amount_yen" aria-label="契約 ID <?= html($id) ?> 料金（円）"></td>
              <td data-target>
                <span data-snapshot><?= html($describe($history['snapshot'])) ?></span>
                <?php if ($history['missing']): ?>
                  <label class="field">根拠（必須）<select data-field="source" required>
                    <option value="">選択</option><option value="unknown">当時情報不明</option>
                    <?php if ($history['estimate']): ?><option value="estimated">最古の履歴から推定</option><?php endif ?>
                    <?php if ($row['grant']): ?><option value="confirmed">原資料確認</option><?php endif ?>
                  </select></label>
                  <?php if ($history['estimate']): ?><p data-estimate>推定候補：<?= html($describe($history['estimate'] + $history['snapshot'])) ?></p><?php endif ?>
                  <?php if ($row['grant']): ?>
                    <div data-evidence hidden>
                      <label class="field">参照番号（必須）<input data-field="confirmation_reference"></label>
                      <?php foreach ($history['missing'] as $key => $label): ?>
                        <label class="field"><?= html($label) ?>（必須）<input data-field="<?= html($key) ?>_name_at_event"></label>
                      <?php endforeach ?>
                    </div>
                  <?php else: ?><small>原資料確認にはこの台帳・年度の資格が必要です。</small><?php endif ?>
                <?php endif ?>
              </td>
              <td><button class="secondary" aria-label="契約 ID <?= html($id) ?> の値を他の選択行に複製">複製</button></td>
            <?php elseif ($row['usage_state'] !== null): ?>
              <td><?= html(UTILITY_STATES[$row['usage_state']]) ?></td><td><?= html(groupDigits($row['usage_amount'] ?? '—')) ?></td>
              <td><?= $row['amount_yen'] !== null ? html(groupDigits($row['amount_yen'])) : ($row['usage_state'] === 'no_bill' ? '—' : '未入力') ?></td><td colspan="2">参照のみ</td>
            <?php else: ?><td colspan="5"><?= $row['status'] === 'retired' ? '廃止済み・参照のみ' : '契約画面で検針日を確認してください。' ?></td><?php endif ?>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <div class="ff-selection-bar">
      <div>
        <strong><?= html($context) ?>（<?= html($unit) ?>・円）</strong>
        <span>選択した未登録行のみ、1 回 50 件まで。次の画面で登録を確定します。</span>
      </div>
      <span id="selection-summary"></span>
      <button type="submit" id="preview">登録内容を確認</button>
    </div>
  </section>
  <div class="search">
    <a id="latest" href="<?= html('/?' . http_build_query($params)) ?>" target="_blank" rel="noopener">最新の登録状況を別のタブで確認</a>
    <a href="<?= html('/?' . http_build_query($params)) ?>">入力を破棄して再読込</a>
  </div>
  <dialog class="sheet" id="review" aria-labelledby="review-title">
    <h2 id="review-title"></h2>
    <p><?= html($context) ?></p>
    <p id="breakdown"></p>
    <ol id="summary" tabindex="0" aria-label="対象の契約と内容"></ol>
    <div class="actions"><button class="secondary" id="revise" autofocus>入力に戻る</button><button id="proceed"></button></div>
  </dialog>
<?php endif ?>
