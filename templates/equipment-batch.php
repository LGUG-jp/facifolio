<?php
declare(strict_types=1);

$equipment = $v['equipment'];
$park = $equipment['park'];
$types = $equipment['types'];
$detail = '/?page=' . $v['detail'] . '#detail';
$scope = ['department_id' => $park['department_id'], 'id' => $park['id'], 'q' => $v['q'], 'layout' => $v['layout']] + $v['backFilters'];
$columns = [
  'name' => ['label' => '設備名', 'required' => true],
  'type_master_id' => ['label' => '設備種別', 'required' => true, 'options' => array_column($types, 'name', 'id')],
  'quantity' => ['label' => '数量', 'required' => true, 'hint' => '1以上の整数'],
  'installed_on' => ['label' => '当初設置日', 'hint' => '例 2026-04-01'],
  'management_no' => ['label' => '管理番号'],
  'note' => ['label' => '備考'],
];
foreach ($equipment['fieldForm']['definitions'] as $id => $d) {
  $target = $d['target_type_id'];
  $label = $d['label'] . '（項目ID ' . $id . ($target ? ' ／ ' . $types[$target]['name'] . '用' : '') . '）';
  if ($d['value_state_mode'] === 'extended') {
    $columns["state_$id"] = ['label' => $label . 'の状態', 'target' => $target,
      'options' => ['entered' => '値を入力', 'unknown' => '不明', 'none' => 'なし']];
  }
  $column = ['label' => $label, 'target' => $target, 'required' => $d['is_required'],
    'revision' => $d['version'], 'datatype' => $d['data_type'], 'unit' => $d['unit']];
  $column['hint'] = match ($d['data_type']) {
    'integer' => '整数', 'number' => '数値（例 12.5）', 'text' => '500文字以内',
    'date' => '例 2026-04-01', 'time' => '例 08:30', default => '',
  };
  if ($d['data_type'] === 'boolean') $column['options'] = ['true' => 'はい', 'false' => 'いいえ'];
  if ($d['data_type'] === 'select') {
    $column['options'] = [];
    foreach ($d['options'] as $optionId => $option) {
      if ($option['active']) $column['options'][$optionId] = $option['label'];
    }
  }
  $columns["field_$id"] = $column;
}
?>
<p class="batch-destination"><span id="destination-label">新設先</span>
  <strong id="park-name"><?= html($park['name']) ?></strong>
  <span>台帳ID <?= html($park['id']) ?> ／ <span id="department-name"><?= html($park['department']) ?></span></span>
</p>
<?php if (!$types): ?>
  <p class="alert">選べる設備種別がありません。管理者に登録を依頼してください。</p>
  <a href="<?= html($detail) ?>">公園詳細に戻る</a>
<?php else: ?>
  <noscript>一括登録には JavaScript が必要です。公園詳細から「設備を新設」で1件ずつ登録できます。</noscript>
  <div id="notice" class="alert" role="alert" tabindex="-1" hidden>
    <p id="problem"></p>
    <a id="jump" hidden></a>
    <button type="button" class="secondary" id="errors" hidden>エラー行のみ表示</button>
    <a id="lookup" href="/?page=<?= html($v['equipmentResult']) ?>#detail" target="_blank" rel="noopener" hidden>別のタブで公園詳細を確認</a>
    <button id="retry" type="button" hidden>同じ内容を再送</button>
    <div id="reauth" hidden>
      <a href="/?page=login" target="_blank" rel="noopener">別のタブで同じ職員としてログイン</a>
      <button id="resume" type="button">ログイン後に権限を確認して再開</button>
    </div>
    <p id="conflict" hidden>現在の表で修正できない場合は、最新の種別・項目の型・単位を確認し、必要な入力を転記してください。
      <a href="/?page=equipment-batch&amp;<?= html(http_build_query($scope)) ?>" target="_blank" rel="noopener">別のタブで最新の一括登録を開く</a>
    </p>
    <button id="reload" type="button" class="secondary" hidden>入力を破棄して最新の設定を読み込む</button>
  </div>
  <p id="progress" class="ff-progress" role="status"></p>
  <form id="equipment-batch" method="post" action="/?page=equipment-batch" class="fields" autocomplete="off" novalidate
    data-actor="<?= html($v['user']['id']) ?>">
    <?php csrfInput() ?>
    <input type="hidden" name="key" value="<?= html($v['key']) ?>">
    <?php foreach ($scope as $key => $value): ?>
      <input type="hidden" name="<?= html($key) ?>" value="<?= html($value) ?>">
    <?php endforeach ?>
    <?php if ($equipment['csvAllowed']): ?>
      <button type="button" id="switch-csv" class="secondary" aria-controls="csv-mode">CSVで複数公園に新設</button>
      <div id="csv-mode" class="fields" hidden>
        <h2>設備のCSV新規登録（最大50件）</h2>
        <p>登録先は上の公園に限らず、同じ所管の行ごとの公園IDです。公園IDと管理番号の組み合わせを重複させないでください。1行につき1つの設備IDを発行します。数量分の行には分けません。</p>
        <p>設備種別ごとに分け、次の見出しを使用してください。当初設置日と備考は列を省略できます。管理番号は先頭のゼロを保つため文字列にしてください。</p>
        <code><?= html(implode(',', EQUIPMENT_CSV_KEYS)) ?></code>
        <details class="batch-help"><summary>登録先の設備種別IDと追加項目の列</summary>
          <ul>
            <?php foreach ($types as $type): ?>
              <li><?= html($type['id']) ?>　<?= html($type['name']) ?></li>
            <?php endforeach ?>
          </ul>
          <p>追加項目は登録先の項目IDを使い、選択肢はIDで指定します。状態を扱う列では「不明」「なし」を指定できます。</p>
          <ul>
            <?php foreach ($columns as $key => $column): ?>
              <?php if (!str_starts_with($key, 'field_')) continue ?>
              <li><?= html($key) ?>　<?= html($column['label']) ?><?= $column['required'] ? ' 必須' : '' ?>
                <?php foreach ($column['options'] ?? [] as $option => $label): ?>
                  <?= html($option) ?>（<?= html($label) ?>）
                <?php endforeach ?>
              </li>
            <?php endforeach ?>
          </ul>
        </details>
        <label for="csv">見出しを含むCSV（UTF-8、256 KiBまで）</label>
        <textarea id="csv" rows="8" spellcheck="false" disabled></textarea>
      </div>
    <?php endif ?>
    <div class="heading" id="batch-heading">
      <h2>新設する設備（最大50件）</h2>
      <p>Tab・Enter で次へ、Shift を押しながらで前へ。複製時は管理番号を引き継ぎません。</p>
      <button type="button" class="secondary add" id="add">行を追加</button>
    </div>
    <details class="batch-help"><summary>Excel からの貼り付けと入力方法</summary>
      <p>見出しを除き、左上の入力欄に貼り付けます。選択欄には表示名を使い、種別の対象外の列は空欄にしてください。足りない行は追加します。セル内の改行・タブは使えません。</p>
      <p>設備名・管理番号・備考は各100文字以内。当初設置日が不明なら空欄にします。追加項目で状態を「不明」「なし」にしたときは値を空にします。種別を変更して対象外になった欄は送信しません。</p>
    </details>
    <div class="inspection-table batch-table batch-grid" role="region" aria-label="設備の入力表" tabindex="0">
      <table>
        <thead><tr><th scope="col">行</th>
          <?php foreach ($columns as $key => $column): ?>
            <?php
              $label = $column['label'];
              if (!empty($column['required'])) $label .= ' 必須';
              if (!empty($column['unit'])) $label .= '（' . $column['unit'] . '）';
            ?>
            <th scope="col" data-label="<?= html($label) ?>"><?= html($column['label']) ?>
              <?php if (!empty($column['required'])): ?><span class="required">必須</span><?php endif ?>
              <?php if (!empty($column['unit'])): ?>（<?= html($column['unit']) ?>）<?php endif ?>
              <?php if (!empty($column['hint'])): ?><br><small><?= html($column['hint']) ?></small><?php endif ?>
            </th>
          <?php endforeach ?>
          <th scope="col" colspan="2">行の操作</th>
        </tr></thead>
        <tbody id="rows"></tbody>
      </table>
    </div>
    <template id="new-row">
      <tr><th scope="row"></th>
        <?php foreach ($columns as $key => $column): ?>
          <td data-target="<?= html($column['target'] ?? '') ?>">
            <?php if (isset($column['options'])): ?>
              <select data-key="<?= html($key) ?>">
                <?php if (!str_starts_with($key, 'state_')): ?><option value="">未入力</option><?php endif ?>
                <?php foreach ($column['options'] as $value => $label): ?>
                  <option value="<?= html($value) ?>"<?php if ($key === 'type_master_id'): ?> data-version="<?= html($types[$value]['version']) ?>"<?php endif ?>><?= html($label) ?></option>
                <?php endforeach ?>
              </select>
            <?php else: ?>
              <input type="text" data-key="<?= html($key) ?>"<?= $key === 'quantity' ? ' inputmode="numeric" value="1"' : '' ?>>
            <?php endif ?>
            <?php if (isset($column['revision'])): ?>
              <input type="hidden" data-key="<?= html(str_replace('field_', 'revision_', $key)) ?>" value="<?= html($column['revision']) ?>">
              <input type="hidden" data-key="<?= html(str_replace('field_', 'datatype_', $key)) ?>" value="<?= html($column['datatype']) ?>">
            <?php endif ?>
          </td>
        <?php endforeach ?>
        <td><button type="button" class="secondary copy">複製</button></td>
        <td><button type="button" class="secondary remove">削除</button></td>
      </tr>
    </template>
    <div class="ff-selection-bar" role="group" aria-label="新設する設備の一括操作">
      <div><strong id="count" role="status"></strong></div>
      <a href="<?= html($detail) ?>">公園詳細に戻る</a>
      <button type="submit" id="preview" disabled>全件の登録内容を確認</button>
    </div>
  </form>
  <section id="review" class="fields" hidden>
    <h2 id="summary" tabindex="-1"></h2>
    <div class="inspection-table batch-table batch-grid" role="region" aria-label="登録内容" tabindex="0"><table id="confirmed"></table></div>
    <div class="ff-selection-bar" id="registration" role="group" aria-label="一括登録の確定">
      <div>1件でもエラーがあれば全件を取り消します。</div>
      <button type="button" class="secondary" id="revise">入力に戻って修正</button>
      <button type="button" id="save">全件を登録</button>
    </div>
  </section>
<?php endif ?>
