<?php
declare(strict_types=1);

$park = $v['park'];
$log = $v['log'];
$draft = $v['draft'] ?? null;
$catalog = $v['catalog'];
$scope = ['department_id' => $park['department_id'], 'id' => $park['id'], 'q' => $v['q'], 'layout' => $v['layout']] + $v['backFilters'];
$workers = $log['workers'] ?? [];
$people = array_column($catalog['people'], 'name', 'id');
$types = array_column($catalog['types'], 'name', 'id');
if ($log) $types[$log['work_type_id']] = $log['work_type_name'];
$batch = !$log && $catalog['batch'];
$back = '/?page=' . $v['detail'] . '#detail';
$filters = $v['historyFilters'] ?? null;
if ($filters !== null) {
  $origin = $filters['origin_id'] ?? null;
  $returnScope = isset($filters['summary']) ? workReturnParams($scope, 'q') : $scope;
  if (is_string($origin) && preg_match('/\A[1-9][0-9]{0,18}\z/', $origin)) {
    $returnScope['id'] = $origin;
  } elseif ($origin === '' && isset($filters['summary']) && is_string($filters['summary'])) {
    unset($returnScope['id']);
  }
  $keys = ['year', 'from', 'to', 'facility_id', 'work_type_id', 'person_id', 'status', 'content', 'scroll', 'closed', 'summary'];
  $back = '/?page=work-history&' . workReturnQuery($returnScope + array_intersect_key($filters, array_flip($keys)));
}
$equipmentEnabled = $catalog['equipmentEnabled'];
$columns = ['facility_id' => '公園'];
if ($equipmentEnabled) $columns['equipment_id'] = '設備';
$columns += ['work_type_id' => '作業種別', 'duration_minutes' => '作業時間（分／人・任意）', 'content' => '作業内容', 'status' => '作業状態'];
?>
<div class="heading work-context">
  <h2>所管：<?= html($park['department']) ?> ／ <?= $log
    ? '日誌ID ' . html($log['id']) . '　' . html($log['work_on']) . '　' . html($log['facility_name']) . '（台帳ID ' . html($park['id']) . '）'
    : ($batch ? '1日分の表入力（最大50行）' : '1件ずつ登録') ?></h2>
  <a id="lookup" href="/?page=work-history&amp;<?= html(http_build_query($scope)) ?>" target="_blank" rel="noopener">別のタブで作業履歴を確認</a>
</div>
<noscript>日誌の入力と保存には JavaScript が必要です。</noscript>
<div id="notice" class="alert" role="alert" tabindex="-1" hidden></div>
<div id="progress" role="status"></div>
<form id="work-log" class="fields" method="post" action="/?page=work-log" autocomplete="off" novalidate
  data-actor="<?= html($v['user']['id']) ?>"
  data-catalog="<?= html(json_encode(['parks' => $catalog['parks'], 'equipment' => $catalog['equipment'], 'log' => $log, 'draft' => $draft], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
  <?php csrfInput() ?>
  <input type="hidden" name="key" value="<?= html($v['key']) ?>">
  <input type="hidden" name="department_id" value="<?= html($park['department_id']) ?>">
  <input type="hidden" name="id" value="<?= html($park['id']) ?>">
  <input type="hidden" name="log_id" value="<?= html($log['id'] ?? '') ?>">
  <input type="hidden" name="version" value="<?= html($log['version'] ?? '') ?>">
  <?php if (!$log):
    $otherDrafts = array_filter($v['drafts'], static fn($d) => $d['id'] !== ($draft['id'] ?? null));
    $draftScope = $filters === null ? $scope : $scope + ['history' => workReturnQuery($filters)];
  ?>
    <div class="work-tools">
      <strong id="draft-title"><?= $draft ? '下書き ' . html($draft['id']) . ' を編集中' : '新規入力' ?></strong>
      <?php if ($otherDrafts): ?>
        <details id="draft-list" class="filters">
          <summary>この公園で始めた自分の下書き（<span><?= count($otherDrafts) ?></span>件）</summary>
          <ul>
            <?php foreach ($otherDrafts as $item): ?>
              <li><a href="/?page=work-log<?= html(ledgerSuffix($draftScope + ['draft_id' => $item['id']])) ?>">
                下書き <?= html($item['id']) ?> を再開（<?= html(str_replace('T', ' ', substr($item['updated_at'], 0, 16))) ?> 更新）</a>
                <button type="button" class="secondary danger" data-draft-id="<?= html($item['id']) ?>" data-draft-version="<?= html($item['version']) ?>"
                  aria-label="下書き <?= html($item['id']) ?> を破棄">破棄</button>
              </li>
            <?php endforeach ?>
          </ul>
        </details>
      <?php endif ?>
      <small>下書きは最終保存から30日間、本人だけが再開できます。登録を確定すると下書きは消えます。</small>
    </div>
    <p id="draft-warning" class="alert"<?= empty($draft['warning']) ? ' hidden' : '' ?>><?= html($draft['warning'] ?? '') ?></p>
  <?php endif ?>
  <section class="work-common">
    <div class="heading">
      <h2><?= $batch ? '全行に共通の条件' : '作業日と作業員' ?></h2>
      <strong id="work-count" role="status"></strong>
    </div>
    <div class="search">
    <label class="field" for="work_on">作業日（必須）<input type="date" id="work_on" name="work_on" required value="<?= html($log['work_on'] ?? $draft['work_on'] ?? substr(nowJst(), 0, 10)) ?>"></label>
    <fieldset id="workers" tabindex="-1">
      <legend>作業員（必須・複数選択可）</legend>
      <div class="search">
        <?php foreach ($workers + $people as $id => $name): ?>
          <label><input type="checkbox" value="<?= html($id) ?>"<?= isset($workers[$id]) || in_array((string) $id, $draft['workers'] ?? [], true) ? ' checked' : '' ?>>
            <?= html($name) ?>（人物ID <?= html($id) ?><?= !isset($people[$id]) ? '・過去の作業員' : ($catalog['people'][$id]['kind'] === 'internal' ? '・内部職員' : '・外部作業者') ?>）</label>
        <?php endforeach ?>
      </div>
      <?php if (!$workers && !$people): ?><p class="alert">作業員を選べません。管理者に登録を依頼してください。</p><?php endif ?>
    </fieldset>
    </div>
  </section>
  <?php if (!$types): ?><p class="alert">作業種別を選べません。管理者に登録を依頼してください。</p><?php endif ?>
  <div class="heading work-detail">
    <h2><?= $log ? '訂正する内容' : ($batch ? '行ごとの作業' : '作業内容') ?></h2>
    <?php if (!$log && $equipmentEnabled) guideButton('work-equipment-guide', '公園を変更したときの設備', '公園を変えると、その行の設備は「指定なし」に戻ります。') ?>
    <?php if ($batch): ?><button type="button" class="secondary add" id="add">行を追加</button><?php endif ?>
  </div>
  <?php if ($log): ?>
    <p>公園と年度は変更できません。</p>
  <?php endif ?>
  <div class="work-tools">
  <?php if (!$log): ?>
  <details class="filters">
    <summary>公園候補を絞り込む</summary>
    <div class="search" id="park-filters">
      <label>表示 <select id="show"><option value="">すべて</option><option value="favorite">お気に入り</option><option value="recent">最近使用</option></select></label>
      <?php foreach (['area_name' => '地域', 'type_name' => '種別', 'management_name' => '管理区分'] as $field => $title):
        $names = array_unique(array_filter(array_column($catalog['parks'], $field), static fn($name) => $name !== null && $name !== ''));
        if (!$names) continue; ?>
        <label><?= $title ?> <select data-field="<?= $field ?>"><option value="">すべて</option>
          <?php foreach ($names as $name): ?><option><?= html($name) ?></option><?php endforeach ?>
        </select></label>
      <?php endforeach ?>
      <label><input type="checkbox" id="daily"> 日常管理対象のみ</label>
      <button type="button" id="clear-filter" class="secondary">絞り込みを解除</button>
    </div>
  </details>
  <?php endif ?>
  <details class="filters"><summary>キー操作<?= $batch ? 'と Excel からの貼り付け' : '' ?></summary>
    <p>Tab または Enter で次の欄へ、Shift を押しながらで前の欄へ移動します。内容欄は Ctrl＋Enter で改行できます。</p>
    <?php if ($batch): ?>
    <p>見出しを除いて左上の欄に貼り付けます。公園<?= $equipmentEnabled ? '・設備' : '' ?>・作業種別は名称または「#」に続けてID、作業状態は表示名を使います。同名の場合はIDを指定してください。セル内の改行・タブ・先頭の引用符は使えません。</p>
    <p>複製時に作業状態は引き継ぎません。</p><?php endif ?>
  </details>
  </div>
  <div class="inspection-table batch-table" tabindex="0" role="region" aria-label="作業の入力表">
    <table>
      <thead><tr><th scope="col">行</th>
        <?php foreach ($columns as $key => $label): ?>
          <th scope="col" data-key="<?= $key ?>"><?= $label ?><?php if (!in_array($key, ['duration_minutes', 'equipment_id'], true)): ?><span class="required">必須</span><?php endif ?></th>
        <?php endforeach ?>
        <?php if ($batch): ?><th scope="col">行の操作</th><?php endif ?>
      </tr></thead>
      <tbody id="rows"></tbody>
    </table>
  </div>
  <template id="new-row">
    <tr><th scope="row"></th>
      <td><input data-key="facility_id" type="search" placeholder="公園名・よみ・別名・管理番号" role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="suggestions" required><small></small></td>
      <?php if ($equipmentEnabled): ?><td><select data-key="equipment_id"></select></td><?php endif ?>
      <td><select data-key="work_type_id" required><option value="">選択</option>
        <?php foreach ($types as $id => $name): ?><option value="<?= html($id) ?>" data-name="<?= html($name) ?>"><?= html($name) ?>（ID <?= html($id) ?>）</option><?php endforeach ?>
      </select></td>
      <td><div class="field-value"><input data-key="duration_minutes" inputmode="numeric" size="5">分</div></td>
      <td>
        <textarea data-key="content" rows="2" required></textarea>
        <details class="evidence">
          <summary>当時の所管<?= $equipmentEnabled ? '・設備種別' : '' ?></summary>
          <small>作業日の履歴を優先します。履歴がなければ根拠を選び、確認画面で適用値を確認してください。作業日・公園・設備を変えると根拠の入力は消去されます。</small>
          <label class="field">根拠
            <select data-evidence="source">
              <?php if ($log): ?><option value="">変更なし（日付・設備変更時は自動判定）</option><?php endif ?>
              <option value="unknown">当時情報不明</option>
              <option value="estimated">最古の履歴から推定</option>
              <?php if (!empty($catalog['confirmation'])): ?><option value="confirmed">原資料で確認</option><?php endif ?>
            </select>
          </label>
          <?php if (!empty($catalog['confirmation'])): ?>
            <label class="field" hidden>原資料の参照番号（必須）<input data-evidence="confirmation_reference" maxlength="100"></label>
            <label class="field" hidden>当時の所管名（履歴がなければ必須）<input data-evidence="department_name_at_event" maxlength="100"></label>
            <?php if ($equipmentEnabled): ?>
              <label class="field" hidden>当時の設備種別名（履歴がなければ必須）<input data-evidence="type_name_at_event" maxlength="100"></label>
            <?php endif ?>
          <?php endif ?>
        </details>
      </td>
      <td><select data-key="status" required><option value="">選択</option>
        <?php foreach (WORK_STATUSES as $key => $name): ?><option value="<?= html($key) ?>"><?= html($name) ?></option><?php endforeach ?>
      </select></td>
      <?php if ($batch): ?><td><div class="row-actions"><button type="button" class="secondary copy">複製</button><button type="button" class="secondary remove">削除</button></div></td><?php endif ?>
    </tr>
  </template>
  <?php if ($log): ?>
    <div class="work-reason">
      <label class="field" for="reason">訂正・取消の理由（必須・100文字以内）<input id="reason" name="reason" required></label>
      <p>取消では訂正中の値を保存せず、元の日誌を集計対象から外します。</p>
    </div>
  <?php endif ?>
  <div class="actions">
    <?php if ($log): ?><button type="button" class="secondary danger" id="cancel">取消対象を確認</button><?php endif ?>
    <?php if (!$log): ?>
      <button type="button" class="secondary danger" id="draft-discard"<?= $draft ? '' : ' hidden' ?>>下書きを破棄</button>
      <button type="button" class="secondary" id="draft-save"><?= $draft ? '下書きを更新' : '下書き保存' ?></button>
    <?php endif ?>
    <a id="return" href="<?= html($back) ?>"><?= $filters !== null ? '作業履歴に戻る' : '公園詳細に戻る' ?></a>
    <button id="preview" disabled><?= $log ? '訂正内容を確認' : '登録内容を確認' ?></button>
  </div>
</form>
<div id="park-picker" class="popup" hidden><p role="status"></p><ul id="suggestions" role="listbox" aria-label="公園候補"></ul></div>
<section id="review" class="fields" hidden>
  <h2 id="summary" tabindex="-1"></h2>
  <p id="participants"></p>
  <?php if ($log): ?><p class="alert" id="cancel-impact" hidden>この日誌を集計対象から外します。訂正中の値は保存されません。</p><?php endif ?>
  <div class="inspection-table batch-table" tabindex="0" role="region" aria-label="確定する作業"><table id="confirmed"></table></div>
  <div class="actions">
    <button type="button" class="secondary" id="revise">入力に戻る</button>
    <?php if (!$log): ?><button type="button" class="secondary" id="again">保存して続けて登録</button><?php endif ?>
    <button type="button" id="save">保存</button>
  </div>
</section>
