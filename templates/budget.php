<?php
declare(strict_types=1);

$budget = $v['budget'];
$config = $budget['admin'];
$year = $budget['year'];
$multiple = !$config && $budget['batch'];
$context = $year . '年度 ／ ' . ($budget['domain'] === 'park' ? '公園' : '施設') . ' ／ ' . $budget['department'];
$modes = ['' => '方式未設定'] + BUDGET_MODES;
$actions = ['initial' => '当初', 'adjust' => '増減', 'cancel' => '取消', 'mode' => '方式変更', 'item' => '費目設定'];
$money = static fn(string|int|null $amount): string => $amount === null ? '—' : html(preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', (string)$amount));
$latest = '/?' . http_build_query($budget['base'] + ['year' => $year]);
?>
<div class="budget">
  <form method="get" action="/" class="search" role="search">
    <?php foreach ($budget['base'] as $name => $value): ?>
      <?php if ($config && $name === 'department_id'): ?>
        <label class="field">部署<select name="department_id" required>
          <?php foreach ($budget['departments'] as $id => $department): ?>
            <option value="<?= html($id) ?>"<?= $id === $budget['unit'] ? ' selected' : '' ?>><?= html($department) ?></option>
          <?php endforeach ?>
        </select></label>
      <?php else: ?>
        <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
      <?php endif ?>
    <?php endforeach ?>
    <label class="field">対象年度（必須）<input type="number" name="year" min="1000" max="9998" value="<?= $year ?>" required></label>
    <button class="secondary">表示</button>
    <a href="<?= html('/?page=' . $budget['detail']) ?>"><?= $config ? '管理設定に戻る' : '台帳に戻る・所管を変更' ?></a>
    <?php if ($budget['staff']): ?><a href="#budget-editor">予算を入力</a><?php endif ?>
  </form>
  <h2 id="budget-context"><?= html($context) ?></h2>
  <p id="budget-saved" class="success" role="status" tabindex="-1" hidden>保存しました。</p>
  <div id="budget-overview">
  <?php if ($config): ?>
    <p>費目名・有効状態はこの年度の全領域・全部署に適用します。管理方式は表示中の領域・部署だけに適用します。</p>
    <div class="inspection-table" role="region" aria-label="予算設定" tabindex="0">
      <table><thead><tr><th>費目</th><th>実績の集計元</th><th>状態</th><th>管理方式</th></tr></thead><tbody>
        <?php foreach ($budget['items'] as $code => $item): ?>
          <tr data-budget-item="<?= html($code) ?>"><th scope="row"><?= html($item['name']) ?></th>
            <td><?= html(BUDGET_ITEMS[$code] ?? '自動集計なし') ?></td>
            <td><?= $item['active'] ? '有効' : '無効' ?></td><td><?= $modes[$item['mode']] ?></td></tr>
        <?php endforeach ?>
      </tbody></table>
    </div>
  <?php else: ?>
    <p>実績残 ＝ 変更後予算額 − 閲覧できる有効明細の実績額（単位：円）。「—」は算出対象外です。</p>
    <div class="inspection-table" role="region" aria-label="費目別の執行状況" tabindex="0">
      <table class="budget-totals">
        <thead><tr><th>費目・対象</th><th>変更後予算額</th><th>実績額</th><th>実績残</th><th>執行率</th><th>警告</th><th>金額未入力</th></tr></thead>
        <?php foreach ($budget['summary'] as $code => $summary): $item = $budget['items'][$code]; ?>
          <tbody data-budget-item="<?= html($code) ?>">
          <?php foreach ($summary['rows'] as $row): ?>
            <tr data-budget-row="<?= html($code . ':' . $row['type']) ?>">
              <th scope="row">
                <?php if ($row['type'] === 0): ?>
                  <?= html($item['name']) ?><?= $item['active'] ? '' : '（無効）' ?>
                  <small><?= $modes[$item['mode']] ?><?= $item['mode'] === 'by_type' ? '・全体' : '' ?></small>
                <?php else: ?>
                  <?= html($row['label']) ?>
                <?php endif ?>
              </th>
              <td><?= $row['budget'] === null ? '未設定' : $money($row['budget']) ?></td>
              <td><?= $money($row['actual']) ?></td><td><?= $money($row['balance']) ?></td>
              <td><?= $row['rate'] === null ? '—' : html($row['rate']) . '%' ?></td>
              <td><?php if ($row['warning'] !== ''): ?><strong class="<?= $row['warning'] === '注意' ? 'caution' : 'over' ?>"><?= html($row['warning']) ?></strong><?php endif ?></td>
              <td><?= $row['actual'] === null && !$row['missing'] ? '—' : html($row['missing']) . '件' ?></td>
            </tr>
          <?php endforeach ?>
          </tbody>
        <?php endforeach ?>
      </table>
    </div>
    <?php foreach ($budget['summary'] as $code => $summary): $item = $budget['items'][$code]; ?>
      <?php if ($summary['note'] !== ''): ?><p><?= html($item['name']) ?>：<?= html($summary['note']) ?></p><?php endif ?>
    <?php endforeach ?>
    <p>丸め前の執行率で光熱費は 60% 超で注意、全費目は 100% 超で超過です。0 円予算では率を出さず、実績が正なら超過です。</p>
    <?php foreach ($budget['summary'] as $code => $summary): $item = $budget['items'][$code]; ?>
        <?php if ($summary['details']): ?>
          <details><summary><?= html($item['name']) ?>の実績明細（<?= count($summary['details']) ?>件）</summary>
            <div class="inspection-table" role="region" aria-label="実績明細" tabindex="0">
              <table><thead><tr><th>対象日・月</th><th>台帳</th><th>当時の種別</th><th>実績額（円）</th><th>備考</th></tr></thead><tbody>
                <?php foreach ($summary['details'] as $line): ?>
                  <tr><td><?= html($line['date']) ?></td><td><?= html($line['name']) ?></td><td><?= html($line['type_name']) ?></td>
                    <td class="budget-number"><?= $money($line['amount']) ?></td><td><?= html($line['note']) ?></td></tr>
                <?php endforeach ?>
              </tbody></table>
            </div>
          </details>
        <?php endif ?>
    <?php endforeach ?>
    <details><summary>予算の変更履歴（<?= count($budget['history']) ?>件）</summary>
      <div class="inspection-table" role="region" aria-label="予算の変更履歴" tabindex="0">
        <table><thead><tr><th>適用日</th><th>費目</th><th>対象</th><th>操作</th><th>金額（円）</th><th>理由</th><th>登録者</th></tr></thead><tbody>
          <?php foreach ($budget['history'] as $entry): ?>
            <tr><td><?= html($entry['date']) ?></td><td><?= html($budget['items'][$entry['item']]['name']) ?></td>
              <td><?= html($entry['type_name']) ?><?= $entry['type'] ? '（ID ' . html($entry['type']) . '）' : '' ?></td>
              <td><?= $actions[$entry['action']] ?></td><td class="budget-number"><?= $money($entry['amount']) ?></td>
              <td><?= html($entry['reason']) ?></td><td><?= html($entry['user']) ?></td></tr>
          <?php endforeach ?>
        </tbody></table>
      </div>
    </details>
  <?php endif ?>
  </div>
  <?php if ($config || $budget['staff']): ?>
    <h2 id="budget-editor" tabindex="-1"><?= $config ? '設定を変更' : '予算を入力' ?></h2>
    <?php if ($config): ?>
      <p>新しい費目は「費目設定」で追加し、保存後に管理方式を選びます。方式変更には登録済み予算の全取消が必要です。入力できる欄はすべて必須です。</p>
    <?php else: ?>
      <p>管理方式の設定後に入力できます。当初は年度初日付、増減額は増額なら正、減額なら負の整数です。増減<?= $budget['cancel'] ? '・取消' : '' ?>には年度内の適用日と理由が必要です。入力できる欄はすべて必須です。</p>
      <p>Tab・Shift+Tab で前後、Enter で次の欄へ移動します。表の列順でタブ区切りの値を貼り付けられます。選択欄には表示名、日付には YYYY-MM-DD を使います。<?= $multiple ? '改行で次の行に進み、全行をまとめて保存します。' : '一度に保存できるのは 1 行です。' ?></p>
    <?php endif ?>
    <noscript>入力には JavaScript が必要です。</noscript>
    <div id="budget-notice" class="alert" role="alert" tabindex="-1" hidden></div>
    <form id="budget-form" method="post" action="/?page=<?= $config ? 'budget-config' : 'budget' ?>&amp;domain=<?= html($budget['domain']) ?>"
        data-actor="<?= html($v['user']['id']) ?>" data-latest="<?= html($latest) ?>" autocomplete="off" novalidate>
      <?php csrfInput() ?>
      <input type="hidden" name="key" value="<?= html($budget['key']) ?>">
      <input type="hidden" name="revision" value="<?= html($budget['revision']) ?>">
      <input type="hidden" name="department_id" value="<?= html($budget['unit']) ?>">
      <input type="hidden" name="year" value="<?= $year ?>">
      <template id="budget-template">
        <tr>
          <th scope="row"></th>
          <td><select data-field="action">
            <?php foreach ($config ? ['mode', 'item'] : ($budget['cancel'] ? ['initial', 'adjust', 'cancel'] : ['initial', 'adjust']) as $action): ?>
              <option value="<?= $action ?>"><?= $actions[$action] ?></option>
            <?php endforeach ?>
          </select></td>
          <td><select data-field="item"><option value="">選択</option>
            <?php foreach ($budget['items'] as $code => $item): ?>
              <option value="<?= html($code) ?>" data-active="<?= (int)$item['active'] ?>" data-mode="<?= html($item['mode']) ?>"
                <?php if (!$config): ?>data-amounts="<?= html(json_encode($item['amounts'], JSON_THROW_ON_ERROR)) ?>"
                  data-ids="<?= html(json_encode($budget['budgetIds'][$code] ?? [], JSON_THROW_ON_ERROR)) ?>"
                  data-retired="<?= html(json_encode(array_intersect_key($budget['retiredTypes'], $item['amounts']), JSON_THROW_ON_ERROR)) ?>"<?php endif ?>><?= html($item['name']) ?></option>
            <?php endforeach ?>
          </select></td>
          <?php if ($config): ?>
            <td><select data-field="mode"><?php foreach ($modes as $mode => $label): ?><option value="<?= $mode ?>"><?= $label ?></option><?php endforeach ?></select></td>
            <td><input data-field="name"></td>
            <td><select data-field="active"><option value="1">有効</option><option value="0">無効</option></select></td>
          <?php else: ?>
            <td><select data-field="type"><option value="">選択</option><option value="0">部署一括</option>
              <?php foreach ($budget['types'] as $id => $name): ?><option value="<?= html($id) ?>"><?= html($name) ?></option><?php endforeach ?>
            </select></td>
            <td><input data-field="amount" size="16"></td>
            <td><input data-field="date" type="date" min="<?= $year ?>-04-01" max="<?= $year + 1 ?>-03-31"></td>
            <td><input data-field="reason" size="20"></td>
            <?php if ($multiple): ?><td><button class="secondary" type="button" data-copy>複製</button><button class="secondary" type="button" data-remove>除く</button></td><?php endif ?>
          <?php endif ?>
        </tr>
      </template>
      <?php if (!$config): ?>
        <label class="field">操作列から貼り付け（<?= $multiple ? '末尾に追加・最大50行' : '入力行を置換' ?>）
          <input id="budget-paste" placeholder="ここで Ctrl+V">
        </label>
      <?php endif ?>
      <div class="inspection-table" role="region" aria-label="入力表" tabindex="0">
        <table id="budget-grid"><thead><tr><th>行</th><th>操作</th><th>費目</th>
          <?php if ($config): ?><th>管理方式</th><th>費目名</th><th>状態</th>
          <?php else: ?><th>対象</th><th>当初額・増減額（円）</th><th>適用日</th><th>理由</th><?php if ($multiple): ?><th>入力行</th><?php endif ?><?php endif ?>
        </tr></thead><tbody></tbody></table>
      </div>
      <div class="actions">
        <?php if ($multiple): ?><button type="button" class="secondary" id="budget-add">行を追加</button><?php endif ?>
        <button id="budget-check" disabled>入力内容を確認</button>
      </div>
    </form>
    <dialog class="sheet" id="budget-review" aria-labelledby="budget-title">
      <h2 id="budget-title">保存内容の確認</h2><p><?= html($context) ?></p>
      <ol></ol><div class="actions"><button class="secondary" autofocus>入力に戻る</button><button id="budget-submit">保存する</button></div>
    </dialog>
  <?php else: ?><p>閲覧のみです。予算の入力には担当権限が必要です。</p><?php endif ?>
</div>
