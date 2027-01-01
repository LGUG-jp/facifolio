<?php
declare(strict_types=1);

$park = $v['park'];
$catalog = $v['catalog'];
$scope = ['department_id' => $park['department_id'], 'id' => $park['id'], 'q' => $v['q'], 'layout' => $v['layout']] + $v['backFilters'];
$equipmentEnabled = $catalog['equipmentEnabled'];
$groups = $equipmentEnabled ? ['play' => '遊具', 'park' => '公園全体', 'other' => 'その他の設備'] : ['park' => '公園全体'];
$options = static function (array $items, string $selected = ''): void {
  foreach ($items as $value => $label) {
    ?>
    <option value="<?= html($value) ?>"<?= (string) $value === $selected ? ' selected' : '' ?>><?= html($label) ?></option>
    <?php
  }
};
$people = [];
foreach (($page === 'inspections' ? $catalog['candidates'] : $catalog['people']) as $id => $name) {
  $people[$id] = $name . '（ID ' . $id . '）';
}
?>
<div class="heading inspection-park">
  <h2><?= html($park['name']) ?><?php if ($page === 'inspections' && ($park['management_no'] ?? '') !== ''): ?> ／ <?= html($park['management_no']) ?><?php endif ?>（台帳ID <?= html($park['id']) ?> ／ <?= html($park['department']) ?>）</h2>
  <a id="back" href="/?page=<?= html($v['detail']) ?>#<?= html($v['historyAnchor'] ?? 'detail') ?>">公園詳細に戻る</a>
</div>
<?php if ($page === 'inspection-history'):
  $records = $v['records'] ?? null;
  $conditions = [];
  if (($input['from'] ?? '') !== '' || ($input['to'] ?? '') !== '') {
    $conditions[] = ($input['from'] ?? '') . ' ～ ' . ($input['to'] ?? '');
  }
  ?>
  <form class="search defaults history-filters" role="search" method="get" action="/">
    <input type="hidden" name="page" value="inspection-history">
    <?php foreach ($scope as $field => $value): ?>
      <input type="hidden" name="<?= $field ?>" value="<?= html($value) ?>">
    <?php endforeach ?>
    <?php foreach ([
      'group' => ['区分', $groups],
      'target' => ['対象', array_map(fn($t) => $t['label'], $catalog['targets'])],
      'playground' => ['遊具種別', array_column($catalog['playgrounds'], 'name', 'id')],
      'type' => ['点検種別', array_column($catalog['types'], 'name', 'id')],
      'person' => ['点検者', $people],
      'status' => ['台帳の状態', ['active' => '稼働中のみ', 'retired' => '撤去済みのみ']],
    ] as $field => [$label, $items]):
      if (!$equipmentEnabled && in_array($field, ['group', 'target', 'playground', 'status'], true)) continue;
      $value = $input[$field] ?? '';
      if (isset($items[$value])) $conditions[] = $label . '：' . $items[$value];
      ?>
      <label class="field"><?= $label ?><select name="<?= $field ?>">
        <option value="<?= $field === 'group' ? 'all' : '' ?>">すべて</option>
        <?php $options($items, $input[$field] ?? '') ?>
      </select></label>
    <?php endforeach ?>
    <?php foreach (['from' => '開始日', 'to' => '終了日'] as $key => $label): ?>
      <label class="field"><?= $label ?><input type="date" id="<?= $key ?>" name="<?= $key ?>" value="<?= html($input[$key] ?? '') ?>"
        <?= $error?->field === $key ? 'aria-invalid="true" aria-describedby="period-error"' : '' ?>>
        <?php if ($error?->field === $key): ?><small id="period-error" class="invalid">エラー：<?= html($error->getMessage()) ?></small><?php endif ?>
      </label>
    <?php endforeach ?>
    <button class="find">検索</button>
    <a href="/?page=inspection-history&amp;<?= html(http_build_query($scope)) ?>">条件を解除</a>
  </form>
  <?php if ($records === null) return; ?>
  <?php $targets = $records['targets']; $latest = $records['latest']; ?>
  <h2>検索条件に合う最新結果と点検率</h2>
  <p class="inspection-context">
    <strong><?= $conditions ? '絞り込み中' : 'すべての対象' ?></strong>
    <?php if (empty($input['from']) && empty($input['to'])): ?>全期間<?php endif ?>
    <?= html(implode(' ／ ', $conditions)) ?>
  </p>
  <div class="search inspection-rates">
    <span>点検済み / 対象</span>
    <?php foreach ($groups as $key => $name):
      $set = array_filter($targets, fn($t) => $t['group'] === $key);
      $count = count(array_intersect_key($latest, $set));
      ?>
      <strong><?= $name ?>　<?= !$set ? '対象なし' : html(groupDigits($count)) . ' / ' . html(groupDigits(count($set))) . '件（' . round(100 * $count / count($set), 1) . '%）' ?></strong>
    <?php endforeach ?>
    <?php if ($equipmentEnabled) guideButton('inspection-count-guide', '点検対象の数え方', '設備は台帳の1行を1件と数えます。台帳の状態が「すべて」なら撤去済みも含めます。') ?>
  </div>
  <?php if (!$targets): ?>
    <p class="empty">条件に合う対象はありません。</p>
  <?php else: ?>
    <div class="inspection-table" tabindex="0" role="region" aria-label="最新結果">
      <table>
        <thead><tr><th scope="col">対象</th><th scope="col">種別</th><th scope="col">点検日</th><th scope="col">点検種別</th><th scope="col">最新結果</th></tr></thead>
        <tbody>
          <?php foreach ($targets as $id => $target): ?>
            <tr><th scope="row"><?= html($target['label']) ?><?= $target['status'] === 'retired' ? '（撤去済み）' : '' ?></th>
              <td><?= html($catalog['playgrounds'][$target['playground_type_id']]['name'] ?? $target['type_name'] ?? '—') ?></td>
              <?php if (isset($latest[$id])): ?>
                <td><?= html($latest[$id]['inspected_on']) ?></td><td><?= html($latest[$id]['inspection_type_name']) ?></td>
                <td><?= INSPECTION_RESULTS[$latest[$id]['result_code']] ?></td>
              <?php else: ?><td colspan="3">未点検（条件に合う記録なし）</td><?php endif ?>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
  <?php if ($records['cancelled']): ?>
    <details>
      <summary>取消済み点検の写真・図面（<?= html(groupDigits(count($records['cancelled']))) ?>件・閲覧のみ）</summary>
      <ul>
        <?php foreach ($records['cancelled'] as $item): ?>
          <li><a href="/?page=attachments<?= html(ledgerSuffix($scope + ['target_type' => 'inspection', 'target_id' => $item['id']])) ?>">
            <?= html($item['inspected_on']) ?> ／ <?= html($targets[$item['equipment_id'] ?? 0]['label']) ?> ／ 点検ID <?= html($item['id']) ?>
          </a></li>
        <?php endforeach ?>
      </ul>
    </details>
  <?php endif ?>
  <h2>点検履歴（<?= html(groupDigits(count($records['history']))) ?>件）</h2>
  <?php if (!$records['history']): ?><p class="empty">条件に合う点検履歴はありません。</p><?php else: ?>
    <div class="inspection-table" tabindex="0" role="region" aria-label="点検履歴">
      <table>
        <thead><tr><th scope="col">点検日</th><th scope="col">対象</th><th scope="col">当時の所管・種別</th><th scope="col">点検種別</th><th scope="col">点検者</th><th scope="col">時間（分）</th><th scope="col">結果</th><th scope="col">指摘</th><th scope="col">対応</th></tr></thead>
        <tbody>
          <?php foreach ($records['history'] as $item): ?>
            <tr>
              <td><?= html($item['inspected_on']) ?>
                <?php if ($v['canViewAttachments']): ?>
                  <br><a href="/?page=attachments<?= html(ledgerSuffix($scope + ['domain' => 'park', 'target_type' => 'inspection', 'target_id' => $item['id']])) ?>">点検ID <?= html($item['id']) ?>の写真・図面</a>
                <?php endif ?>
              </td><th scope="row"><?= html($targets[$item['equipment_id'] ?? 0]['label']) ?></th>
              <td><?= html($item['department_name_at_event'] ?? '不明') ?> ／ <?= html($item['type_name_at_event'] ?? '—') ?>
                （<?= ['confirmed' => '確認済み', 'unknown' => '当時情報不明', 'estimated' => '推定', 'historical' => '履歴あり'][$item['snapshot_source']] ?>）
                <?php if ($item['snapshot_source'] === 'confirmed'): ?>
                  <br>参照番号 <?= html($item['confirmation_reference']) ?> ／ 確認者ID <?= html($item['confirmed_by']) ?>
                <?php endif ?>
              </td>
              <td><?= html($item['inspection_type_name']) ?></td><td><?= html($item['inspector_name']) ?></td>
              <td><?= html(groupDigits($item['duration_minutes'] ?? '未入力')) ?></td><td><?= INSPECTION_RESULTS[$item['result_code']] ?></td>
              <td><?= html($item['finding']) ?></td><td><?= html($item['action_taken']) ?></td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
  <?php endif ?>
<?php else:
  $active = fn($items) => array_column(array_filter($items, fn($item) => $item['active']), 'name', 'id');
  ?>
  <noscript>点検の入力と保存には JavaScript を有効にしてください。</noscript>
  <div id="progress" class="ff-progress" role="status"></div>
  <form id="inspection" class="fields" data-actor="<?= html($v['user']['id']) ?>" data-density="<?= html($v['density']) ?>" method="post" action="/?page=inspections" autocomplete="off">
    <?php csrfInput() ?>
    <input type="hidden" name="key" value="<?= newKey() ?>">
    <?php foreach ($scope as $field => $value): ?>
      <input type="hidden" name="<?= $field ?>" value="<?= html($value) ?>">
    <?php endforeach ?>
    <div id="input-errors" hidden role="alert" tabindex="-1" class="alert"></div>
    <div id="notice" hidden role="alert" tabindex="-1" class="alert"></div>
    <div class="search defaults" role="group" aria-labelledby="common-title">
      <h2 id="common-title">選択行の共通項目</h2>
      <label class="field">点検日（必須）<input type="date" id="inspected_on" name="inspected_on" required></label>
      <label class="field">点検種別（必須）<select id="type" name="type" required>
        <option value="">選択</option><?php $options($active($catalog['types'])) ?>
      </select></label>
      <label class="field">点検者（必須）<select name="person" id="person" required>
        <option value="">選択</option><?php $options($people) ?>
      </select></label>
      <?php if (!$people): ?><p>選択できる点検者がありません。管理者に登録を依頼してください。</p><?php endif ?>
    </div>
    <div class="search">
      <h2 class="target-title">対象ごとの入力</h2>
      <label>表示 <select id="filter"><?php $options($groups) ?><option value="">すべて</option></select></label>
      <label>絞り込み <input type="search" id="narrow" placeholder="<?= $equipmentEnabled ? '名称・管理番号・遊具種別' : '名称' ?>"></label>
      <button type="button" class="secondary" id="errors" hidden>エラー行のみ</button>
      <button type="button" class="secondary" id="show">全行を表示</button>
      <button type="button" class="secondary" id="all">表示行を選択</button>
      <button type="button" class="secondary" id="help" popovertarget="guide" aria-haspopup="dialog">入力のヒント</button>
      <dialog id="guide" class="ff-guide" popover aria-labelledby="guide-title">
        <div class="heading">
          <h2 id="guide-title">点検表の入力</h2>
          <button type="button" class="secondary" id="dismiss" autofocus>閉じる</button>
        </div>
        <p>実施した行を選びます。一括設定と初回の登録は、表示中の選択行が対象です。隠れた行も含める場合は、操作のたびに対象を確認してください。</p>
        <p>全件が未保存になった場合は、エラー行だけを表示して修正しても、元の登録対象を全件再表示して確認します。</p>
        <p>時間から対応までの列に表を貼り付けられます。結果は表示名で入力してください。<?php if ($equipmentEnabled): ?>「時間↓」は次の表示行に時間だけを複製します。<?php endif ?></p>
        <p>「前回結果」から指摘と対応を確認できます。</p>
        <p>点検当時の所管<?= $equipmentEnabled ? '・設備種別' : '' ?>は履歴から自動適用します。履歴がない場合は各行で根拠を選択してください。推定には履歴のない項目の最古の値を使います。</p>
        <?php if ($equipmentEnabled): ?><p>遊具種別を指定すると未設定の台帳にも反映します。</p><?php endif ?>
      </dialog>
      <a href="/?page=inspection-history&amp;<?= html(http_build_query($scope)) ?>" target="_blank" rel="noopener">別のタブで履歴を確認</a>
    </div>
    <p id="no-targets" class="empty" hidden>条件に合う対象はありません。「全行を表示」で絞り込みを解除できます。</p>
    <div id="targets" tabindex="0" role="region" aria-label="点検表" class="inspection-table"
         data-departments="<?= html(json_encode($catalog['departments'], JSON_THROW_ON_ERROR)) ?>">
      <table>
        <colgroup>
          <col class="target"><col class="kind"><col class="previous"><col class="minutes"><col class="result">
          <col span="2"><col class="duplicate"><col class="snapshot">
        </colgroup>
        <thead>
          <tr class="print-context">
            <td colspan="9"><b>
              <?= html($park['name']) ?>（台帳ID <?= html($park['id']) ?> ／ <?= html($park['department']) ?>）
              ／ 管理番号：<?= ($park['management_no'] ?? '') !== '' ? html($park['management_no']) : '未登録' ?>
              ／ 点検日：<span id="print-inspected-on"></span>
            </b></td>
          </tr>
          <tr><th scope="col">実施した対象</th><th scope="col">種別</th><th scope="col">前回結果</th><th scope="col">分</th><th scope="col">今回の結果<span class="required">必須</span></th><th scope="col">指摘</th><th scope="col">対応</th><th scope="col">複製</th><th scope="col">当時の所管<?= $equipmentEnabled ? '・種別' : '' ?></th></tr>
        </thead>
        <tbody>
          <?php foreach ($catalog['targets'] as $id => $target):
            if ($target['status'] !== 'active') continue;
            $type = $catalog['playgrounds'][$target['playground_type_id']]['name'] ?? $target['type_name'] ?? '公園全体';
            $previous = $v['previous'][$id] ?? null;
            ?>
            <tr data-target="<?= $id ?>" data-group="<?= $target['group'] ?>" data-revision="<?= html($target['revision']) ?>" data-label="<?= html($target['label']) ?>" data-type="<?= html($type) ?>">
              <th scope="row"><label title="<?= html($target['label']) ?>"><input id="select-<?= $id ?>" type="checkbox" aria-label="<?= html($target['label']) ?>"><?php if ($id): ?><b>ID <?= $id ?></b><?php endif ?><span><?= html($target['name'] ?? '公園全体') ?></span></label></th>
              <td>
                <?php if ($target['group'] === 'play' && !$target['playground_type_id']): ?>
                  <select aria-label="遊具種別 <?= html($target['label']) ?>" id="playground-<?= $id ?>">
                    <option value="">遊具・未設定</option><?php $options($active($catalog['playgrounds'])) ?>
                  </select>
                <?php else: ?><span class="target-kind"><?= html($type) ?></span><?php endif ?>
              </td>
              <td>
                <button type="button" class="secondary previous-result" id="previous-<?= $id ?>" aria-haspopup="dialog"
                  data-previous="<?= html(json_encode($previous, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>"
                  data-result="<?= html($previous['result_code'] ?? '') ?>" aria-label="<?= html($target['label']) ?>の前回結果：<?= html($previous['result'] ?? '未点検') ?>"><?= html($previous['result'] ?? '未点検') ?></button>
              </td>
              <td><input id="minutes-<?= $id ?>" aria-label="時間（分） <?= html($target['label']) ?>" size="5" inputmode="numeric"></td>
              <td><select id="result-<?= $id ?>" aria-label="結果 <?= html($target['label']) ?>"><option value="">選択</option><?php $options(INSPECTION_RESULTS) ?></select></td>
              <td><input id="finding-<?= $id ?>" aria-label="指摘 <?= html($target['label']) ?>" size="14" maxlength="1000"></td>
              <td><input id="action-<?= $id ?>" aria-label="対応 <?= html($target['label']) ?>" size="14" maxlength="1000"></td>
              <td><button type="button" class="secondary copy" aria-label="<?= html($target['label']) ?>の時間を次の行へ複製">時間↓</button></td>
              <td>
                <details class="source-details">
                  <summary id="source-label-<?= $id ?>">日付未入力</summary>
                  <div id="candidate-<?= $id ?>" data-history="<?= html(json_encode($target['history'] ?? [], JSON_THROW_ON_ERROR)) ?>">点検日を入力してください</div>
                  <fieldset id="evidence-<?= $id ?>" hidden>
                    <legend>根拠（必須）</legend>
                    <label><input type="radio" name="source-<?= $id ?>" id="unknown-<?= $id ?>" value="unknown"> 当時情報不明</label>
                    <label><input type="radio" name="source-<?= $id ?>" id="estimated-<?= $id ?>" value="estimated"> 候補から推定</label>
                    <?php if ($catalog['confirmation']): ?>
                      <label><input type="radio" name="source-<?= $id ?>" id="confirmed-<?= $id ?>" value="confirmed"> 原資料で確認</label>
                      <div id="reference-<?= $id ?>" hidden>
                        <label class="field">当時の所管名（必須）<input id="department_name_at_event-<?= $id ?>" maxlength="100"></label>
                        <?php if ($id): ?>
                          <label class="field">当時の設備種別名（必須）<input id="type_name_at_event-<?= $id ?>" maxlength="100"></label>
                        <?php endif ?>
                        <label class="field">原資料の参照番号（必須）<input id="confirmation_reference-<?= $id ?>" maxlength="100"></label>
                      </div>
                    <?php endif ?>
                  </fieldset>
                </details>
              </td>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <div class="ff-selection-bar" role="group" aria-label="点検の一括操作">
      <div>
        <strong role="status" id="counts"></strong>
        <label id="include-label" hidden><input type="checkbox" id="include"> <span id="include-text"></span></label>
      </div>
      <label>一括設定 <select id="bulk"><option value="">結果を選択</option><?php $options(INSPECTION_RESULTS) ?></select></label>
      <button type="button" id="apply" class="secondary">選択行に適用</button>
      <button type="submit" id="preview" disabled>登録内容を確認</button>
    </div>
  </form>
  <dialog class="sheet ff-confirm" id="previous-inspection" aria-labelledby="previous-title">
    <h2 id="previous-title">前回結果（参考）</h2>
    <div class="ff-details" tabindex="0">
      <strong id="previous-target"></strong>
      <dl id="previous-record"></dl>
      <p>点検日が最も新しい記録です。今回の入力には転記されません。</p>
    </div>
    <form method="dialog" class="actions"><button class="secondary" autofocus>閉じる</button></form>
  </dialog>
  <dialog class="sheet ff-confirm" id="confirm-selection" aria-labelledby="confirm-title">
    <h2 id="confirm-title"></h2>
    <div class="ff-details" id="confirm-details" tabindex="0"></div>
    <form method="dialog" class="actions">
      <button class="secondary" value="cancel" autofocus>キャンセル</button>
      <button id="proceed" value="proceed"></button>
    </form>
  </dialog>
  <dialog class="sheet ff-confirm" id="review" aria-labelledby="review-title">
    <h2 id="review-title">登録内容の確認</h2>
    <div id="summary" class="fields ff-details" tabindex="0" role="region" aria-label="登録対象と内訳"></div>
    <div class="actions">
      <button class="secondary" id="revise" autofocus>修正に戻る</button>
      <button class="secondary" id="again">保存して続けて登録</button>
      <button id="save">登録</button>
    </div>
  </dialog>
<?php endif ?>
