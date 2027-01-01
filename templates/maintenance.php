<?php
declare(strict_types=1);

$project = isset($v['projects']);
$s = $project ? $v['projects'] : $v['maintenance'];
$page = $project ? 'projects' : 'maintenance';
$year = $s['year'];
$facility = $s['domain'] === 'park' ? '公園' : '施設';
$query = $s['base'] + array_intersect_key($s, array_flip(['year', 'kind', 'facility_id', 'on']));
$selected = $s['contracts'][$s['selected']] ?? null;
$restoreRepairs = $project && $selected && projectCanRestoreRepairs($s, $selected['id']);
$resettle = $selected && $selected['status'] === 'cancelled' && ($restoreRepairs
  || array_any($selected['years'], static fn($row) => $row['unpaid'] !== '0'));
$methods = ['direct' => '直営', 'outsourced' => '委託', 'community' => '地域管理'];
$states = ['direct' => '契約なし', 'planned' => '未発注', 'ordered' => '契約済み', 'cancelled' => '取消済み'];
$columns = ['planned' => '未発注予定額', 'ordered' => '契約額', 'paid' => '執行済額', 'unpaid' => '未払額'];
if ($project) {
  $columns['ordered'] = '発注額';
  $columns['paid'] = '実績';
  $states['ordered'] = '発注済み';
  $states['cancelled'] = '中止';
}
$totals = array_fill_keys(array_keys($columns), '0');
$unknown = 0;
$accounts = [];
$terms = [];
$kinds = ['' => '全体'];
foreach ($s['facilities'] as $row) {
  if ($row['type_id'] !== null) $kinds[$row['type_id']] = $row['type_name'];
}
$kinds += ['mixed' => '複数種別', 'unknown' => '種別不明'];
foreach ($s['contracts'] as $id => $record) {
  $kinds[$record['kind']] ??= $record['kind_name'];
  if ($s['facility_id'] !== '' && !in_array((int) $s['facility_id'], array_column($record['targets'], 'facility_id'), true)) continue;
  foreach ($project ? [] : $record['terms'] as $term) {
    if ($s['on'] !== '' && ($s['on'] < $term['from'] || ($term['until'] !== '' && $s['on'] >= $term['until']))) continue;
    $terms[] = [$id, $term];
  }
  if (!isset($record['years'][$year]) || ($s['kind'] !== '' && $s['kind'] !== $record['kind'])) continue;
  $accounts[$id] = $record['years'][$year];
  foreach ($totals as $key => $value) {
    if ($accounts[$id][$key] === null) $unknown++;
    else $totals[$key] = utilityAdd($value, $accounts[$id][$key]);
  }
}
$moneyHead = static function () use ($columns): void {
  foreach ($columns as $label): ?>
    <th scope="col" class="mn-number"><?= html($label) ?></th>
  <?php endforeach;
};
$moneyCells = static function (array $row, int $missing = 0) use ($columns): void {
  foreach ($columns as $key => $label): ?>
    <td class="mn-number"><?= $row[$key] === null ? '不明' : html(groupDigits($row[$key])) ?><?php if ($key === 'planned' && $missing): ?><br>ほか不明 <?= groupDigits($missing) ?>件<?php endif ?></td>
  <?php endforeach;
};
$recordLink = static function (array $record) use ($query, $selected): void {
  $url = '/?' . http_build_query($query + ['selected' => $record['id']]) . '#maintenance-detail'; ?>
  <a href="<?= html($url) ?>"<?= $selected && $selected['id'] === $record['id'] ? ' aria-current="true"' : '' ?>>#<?= $record['id'] ?> <?= html($record['service']) ?></a>
  <div><?= html(implode('、', array_column($record['targets'], 'name'))) ?></div>
<?php };
$json = static fn(array $data): string => html(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
?>
<div class="maintenance<?= $project ? ' projects' : '' ?>">
  <div id="maintenance-view">
    <div class="mn-bar">
      <h2><?= html($s['department']) ?> ／ <?= $facility ?>の<?= $project ? '工事案件' : '維持管理' ?></h2>
      <a href="/?page=<?= html($s['detail']) ?>">台帳に戻る・所管を変更</a>
      <?php if ($s['staff']): ?><button type="button" data-action="create"><?= $project ? '工事案件を登録' : '業務を登録' ?></button><?php else: ?><span>閲覧のみ</span><?php endif ?>
    </div>
    <form method="get" action="/" class="search" role="search" id="maintenance-search">
      <?php foreach ($s['base'] as $name => $value): ?>
        <input type="hidden" name="<?= html($name) ?>" value="<?= html($value) ?>">
      <?php endforeach ?>
      <label class="field">対象年度（必須）<input type="number" name="year" min="1000" max="9998" required value="<?= $year ?>"></label>
      <label class="field"><?= $facility ?>種別<select name="kind">
        <?php foreach ($kinds as $id => $name): ?><option value="<?= html($id) ?>"<?= (string) $id === $s['kind'] ? ' selected' : '' ?>><?= html($name) ?></option><?php endforeach ?>
      </select></label>
      <label class="field"><?= $facility ?><select name="facility_id">
        <option value="">すべて</option>
        <?php foreach ($s['facilities'] as $id => $row): ?><option value="<?= $id ?>"<?= (string) $id === $s['facility_id'] ? ' selected' : '' ?>><?= html($row['name']) ?> #<?= $id ?></option><?php endforeach ?>
      </select></label>
      <?php if (!$project): ?><label class="field">担当先の照会日<input type="date" name="on" value="<?= html($s['on']) ?>"></label><?php endif ?>
      <button class="secondary">表示</button>
    </form>
    <h3><?= $year ?>年度 ／ <?= html($kinds[$s['kind']] ?? '該当なし') ?>（円）</h3>
    <?php if ($s['facility_id'] !== ''): ?><p>複数の対象をまとめた契約は、配分せず全額を表示します。</p><?php endif ?>
    <div class="inspection-table" role="region" tabindex="0" aria-label="年度集計と契約明細">
      <table id="<?= $page ?>-accounts">
        <thead><tr><th scope="col"><?= $project ? '工事' : '業務' ?>・対象</th><th scope="col">種別</th><th scope="col">契約先・状態</th><?php $moneyHead() ?></tr></thead>
        <tbody>
          <tr id="<?= $page ?>-total"><th scope="row" colspan="3">合計 <?= groupDigits(count($accounts)) ?>件</th><?php $moneyCells($totals, $unknown) ?></tr>
          <?php foreach ($accounts as $id => $amounts): $record = $s['contracts'][$id]; ?>
            <tr data-contract-id="<?= $id ?>">
              <th scope="row"><?php $recordLink($record) ?>
                <?php if ($project): foreach ($orders[$id] as $case): ?>
                  <div><?= html($case['management_no']) ?>　<?= html($case['title']) ?> ／ <?= $caseStates[$case['status']] ?> ／ 優先度：<?= $priorities[$case['priority']] ?> ／ 期限：<?= html($case['due_on'] ?: '未定') ?></div>
                <?php endforeach; endif ?>
              </th><td><?= html($record['kind_name']) ?></td>
              <td><?= html($record['vendor']) ?> <?= $states[$record['status']] ?></td><?php $moneyCells($amounts) ?>
            </tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <?php if (!$accounts): ?><p>該当する予定・契約はありません。</p><?php endif ?>
    <?php if (!$project): ?>
    <h3>担当先 ／ <?= $s['on'] === '' ? '全期間' : html($s['on']) . ' 時点' ?>（年度・種別を問わず）</h3>
    <div class="inspection-table" role="region" tabindex="0" aria-label="担当履歴">
      <table id="maintenance-terms">
        <thead><tr><th scope="col">業務・対象</th><th scope="col">区分</th><th scope="col">担当先</th><th scope="col">開始日</th><th scope="col">終了日（当日を除く）</th><th scope="col">頻度</th><th scope="col">備考</th></tr></thead>
        <tbody>
          <?php foreach ($terms as [$id, $term]): ?>
            <tr data-contract-id="<?= $id ?>"><th scope="row"><?php $recordLink($s['contracts'][$id]) ?></th>
              <td><?= $methods[$term['method']] ?></td><td><?= html($term['provider']) ?></td><td><?= html($term['from']) ?></td>
              <td><?= html($term['until'] ?: '期限なし') ?></td><td><?= html($term['frequency']) ?></td><td><?= html($term['note']) ?></td></tr>
          <?php endforeach ?>
        </tbody>
      </table>
    </div>
    <?php if (!$terms): ?><p>該当する担当先はありません。</p><?php endif ?>
    <?php endif ?>
    <?php if ($selected): ?>
      <section id="maintenance-detail" tabindex="-1">
        <p id="maintenance-saved" role="status" hidden>保存しました。</p>
        <div class="mn-bar"><h3>#<?= $selected['id'] ?> <?= html($selected['service']) ?></h3><a href="#maintenance-search">検索条件に戻る</a></div>
        <p><?= html(implode('、', array_column($selected['targets'], 'name'))) ?> ／ <?= html($selected['kind_name']) ?></p>
        <p><?= $states[$selected['status']] ?> <?= html($selected['vendor']) ?> <?= html($selected['ordered_on']) ?></p>
        <?php foreach ($project ? [] : $selected['terms'] as $term): ?>
          <p><?= html($term['from']) ?> 〜 <?= $term['until'] ? html($term['until']) . 'の前日' : '期限なし' ?> ／ <?= $methods[$term['method']] ?> <?= html($term['provider']) ?>　<?= html($term['frequency']) ?> <?= html($term['note']) ?></p>
        <?php endforeach ?>
        <?php if ($selected['years']): ?>
          <div class="inspection-table" role="region" aria-label="年度別内訳（円）" tabindex="0">
            <table><thead><tr><th scope="col">年度</th><th scope="col">費目</th><?php $moneyHead() ?></tr></thead><tbody>
              <?php foreach ($selected['years'] as $fy => $amounts): ?>
                <tr><th scope="row"><?= $fy ?></th><td>
                  <?= $project ? '修繕費' : (isset($s['itemNames'][$fy][$amounts['item']]) ? '「' . html($s['itemNames'][$fy][$amounts['item']]) . '」' : ($s['budget'] ? '未対応' : '—')) ?>
                  <?php if ($s['change'] && $s['budget'] && ($amounts['item'] !== '' || !empty($s['items'][$fy]))): ?>
                    <button class="secondary" type="button" data-action="classify" data-year="<?= $fy ?>" aria-label="<?= $fy ?>年度の費目を変更">費目を変更</button>
                  <?php endif ?>
                </td><?php $moneyCells($amounts) ?></tr>
              <?php endforeach ?>
            </tbody></table>
          </div>
        <?php endif ?>
        <?php if ($s['staff']): ?>
          <div class="mn-bar">
            <?php if ($s['change'] && $resettle): ?>
              <button type="button" class="danger" data-action="cancel"><?= $restoreRepairs ? '単独修繕に戻す' : '精算額を減額訂正' ?></button>
            <?php elseif ($s['change'] && in_array($selected['status'], ['planned', 'ordered'], true)): ?>
              <button type="button" class="danger" data-action="cancel"><?= $selected['status'] === 'planned' ? '予定を中止' : '契約を中止・精算' ?></button>
            <?php endif ?>
            <?php if (!$project): ?><button type="button" class="secondary" data-action="term">担当交代</button><?php endif ?>
            <?php if (contractCanOrder($selected) && (!$project || !in_array(true, array_column($orders[$selected['id']], 'inspection_unavailable'), true))): ?>
              <button type="button" data-action="order"><?= $project ? '発注を確定' : '契約を確定' ?></button>
            <?php endif ?>
            <?php if ($selected['status'] === 'ordered' && $s['change']): ?><button type="button" class="secondary" data-action="change">契約額を変更</button><?php endif ?>
            <?php if ($selected['ordered_on'] !== '' && array_any($selected['years'], static fn($row) => contractCanPay($selected['status'], $row))): ?><button type="button" data-action="pay">支払を追加</button><?php endif ?>
          </div>
        <?php endif ?>
        <?php if ($project) $projectDetails($selected) ?>
        <?php if ($selected['payments']): ?>
          <h4>支払明細</h4>
          <div class="inspection-table" role="region" aria-label="支払明細" tabindex="0">
            <table><thead><tr><th scope="col">支払番号</th><th scope="col">年度</th><th scope="col">支払日</th><th scope="col" class="mn-number">金額（円）</th><th scope="col">状態・操作</th></tr></thead><tbody>
              <?php foreach ($selected['payments'] as $payment): ?>
                <tr data-payment-id="<?= $payment['id'] ?>" data-payment="<?= $json($payment) ?>">
                  <th scope="row">#<?= $payment['id'] ?></th><td><?= $payment['year'] ?></td><td><?= html($payment['date']) ?></td><td class="mn-number"><?= html(groupDigits($payment['amount'])) ?></td>
                  <td><?php if ($payment['status'] === 'cancelled'): ?>取消済み<?php elseif ($s['staff'] && $s['change']): ?>
                    <button type="button" class="danger" data-action="void">支払取消</button>
                    <button type="button" class="secondary" data-action="correct">支払訂正</button>
                  <?php else: ?>執行済み<?php endif ?></td>
                </tr>
              <?php endforeach ?>
            </tbody></table>
          </div>
        <?php endif ?>
        <h4>変更履歴</h4>
        <ol><?php foreach ($selected['history'] as $event): ?>
          <li><?= html($event['at']) ?>　<?= html($event['action']) ?>　<?= html($event['description']) ?></li>
        <?php endforeach ?></ol>
      </section>
    <?php endif ?>
  </div>
  <?php if ($s['staff']): ?>
    <form id="maintenance-form" method="post" action="/?page=<?= $page ?>&amp;domain=<?= html($s['domain']) ?>" hidden
      data-status="<?= html($selected['status'] ?? '') ?>"
      data-user="<?= $s['user'] ?>" data-items="<?= $json($project ? [] : $s['items']) ?>" data-years="<?= $json($selected['years'] ?? []) ?>" data-year="<?= $year ?>" data-facility="<?= html($s['facility_id']) ?>">
      <?php csrfInput() ?>
      <input type="hidden" name="key" value="<?= html($s['key']) ?>">
      <input type="hidden" name="revision" value="<?= html($s['revision']) ?>">
      <input type="hidden" name="department_id" value="<?= $s['unit'] ?>">
      <input type="hidden" name="action">
      <input type="hidden" name="contract_id" value="<?= html($s['selected'] ?? '') ?>">
      <input type="hidden" name="payment_id">
      <h2 id="maintenance-title" tabindex="-1"></h2>
      <p><?= html($s['department']) ?> ／ <?= $facility ?> <span id="maintenance-context"></span></p>
      <div id="maintenance-message" tabindex="-1" role="alert" hidden></div>
      <fieldset data-for="create">
        <legend><?= $project ? '工事と対象' : '業務と対象' ?></legend>
        <label class="field"><?= $project ? '契約の表題' : '業務名' ?>（必須）<input name="service" required maxlength="200"></label>
        <?php if ($project): ?>
          <?php guideButton('project-target-guide', '工事の対象', "1{$facility}につき1案件です。指摘を選ぶと、対応する設備も対象になります。") ?>
          <label class="field">登録方法<select id="maintenance-mode"><option value="planned">未発注の予定</option><option value="ordered">同時に発注</option></select></label>
        <?php endif ?>
        <div id="maintenance-targets"></div>
        <button type="button" id="maintenance-add-target" class="secondary"><?= $project ? '別の' . $facility . 'の案件を追加' : '対象を追加' ?></button>
      </fieldset>
      <?php if (!$project): ?>
      <fieldset data-for="create term">
        <legend>担当期間</legend>
        <p data-for="term">交代日に前任の担当を終了します。契約先と支払は変わりません。</p>
        <div class="mn-fields">
          <label class="field">開始日（必須）<input type="date" name="from" required></label>
          <label class="field">終了日（当日を除く）<input type="date" name="until"></label>
          <label class="field">区分（必須）<select name="method" required><?php foreach ($methods as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach ?></select></label>
          <label class="field">頻度<input name="frequency" maxlength="200"></label>
        </div>
        <label class="field">備考<textarea name="note" rows="2" maxlength="1000"></textarea></label>
      </fieldset>
      <?php endif ?>
      <fieldset data-for="create term order" id="maintenance-provider">
        <legend><?= $project ? '発注' : '担当先・契約先' ?></legend>
        <div class="mn-fields">
          <label class="field"><span id="maintenance-vendor-label">委託先</span><select name="vendor_id"><option value="">選択してください</option><?php foreach ($s['vendors'] as $id => $name): ?><option value="<?= $id ?>"><?= html($name) ?> #<?= $id ?></option><?php endforeach ?></select></label>
          <?php if (!$project): ?><label class="field">担当先（必須）<input name="provider" maxlength="200" required></label><?php endif ?>
          <label class="field"><?= $project ? '発注日' : '契約日' ?>（必須）<input type="date" name="ordered_on" required></label>
        </div>
        <?php if ($selected && $selected['kind_changed']): ?>
          <label data-for="order"><input type="checkbox" name="confirm_kind" value="1" required>種別の変更（<?= html(implode('、', $selected['kind_changed'])) ?>）を確認しました（必須）</label>
        <?php endif ?>
      </fieldset>
      <fieldset data-for="create order">
        <legend>年度別内訳<?= $project ? '（契約全体の修繕費）' : '' ?></legend>
        <?php if ($project): ?>
          <?php guideButton('project-amount-guide', '年度別の金額',
            '複数案件をまとめて発注するときも、契約全体の金額を年度別に入力します。案件欄の金額は自動加算されません。',
            '予定には採用した見積額を使います。見積額がなければ概算額を使います。') ?>
          <p data-for="order">すべての予定を発注額に切り替えます。</p>
        <?php else: ?>
          <label data-for="create" class="field">契約の状態<select id="maintenance-mode"><option value="direct">契約なし</option><option value="planned">未発注の予定</option><option value="ordered">契約済み（委託のみ）</option></select></label>
          <p data-for="order">予定の内訳をすべて契約に切り替えます。担当先は変わりません。</p>
        <?php endif ?>
        <div id="maintenance-years"></div>
        <button type="button" class="secondary" id="maintenance-add-year">年度を追加</button>
      </fieldset>
      <?php if ((($selected['status'] ?? '') === 'ordered' || $resettle) && $s['change']): ?>
        <fieldset data-for="cancel" id="maintenance-settlements">
          <legend>中止後の精算額（支払済みを含む）</legend>
          <?php if ($project): ?><p>全年度の精算額を0円にすると、未完了の案件に関連付けた修繕は単独修繕に戻り、修繕日に実績を計上します。</p><?php endif ?>
          <?php foreach ($selected['years'] as $fy => $row): ?>
            <label class="field"><?= $fy ?>年度（必須） <?= groupDigits($row['paid']) ?> ～ <?= groupDigits($row['ordered']) ?>円
              <input data-settlement="<?= $fy ?>" inputmode="numeric" pattern="[0-9]{1,12}" required>
            </label>
          <?php endforeach ?>
        </fieldset>
      <?php endif ?>
      <?php if ($project) $projectFields() ?>
      <fieldset data-for="pay change cancel correct void">
        <legend>処理内容</legend>
        <div class="mn-fields">
          <label class="field" data-for="pay change correct">年度（必須）<select name="year" required>
            <?php foreach ($selected['years'] ?? [] as $fy => $amounts): ?><option value="<?= $fy ?>"<?= $year === $fy ? ' selected' : '' ?>><?= $fy ?>年度 ／ 未払 <?= html(groupDigits($amounts['unpaid'])) ?>円</option><?php endforeach ?>
          </select></label>
          <label class="field" data-for="pay change cancel correct"><span id="maintenance-date-label"></span><input type="date" name="date" required></label>
          <label class="field" data-for="pay change correct"><span id="maintenance-amount-label"></span><input name="amount" inputmode="numeric" pattern="[0-9]{1,12}" required></label>
        </div>
      </fieldset>
      <?php if ($s['budget'] && $s['change']): ?>
        <fieldset data-for="classify">
          <legend id="maintenance-item-title"></legend>
          <label class="field">変更先の予算費目<select name="item"></select></label>
        </fieldset>
      <?php endif ?>
      <fieldset data-for="change cancel correct void revise link classify" id="maintenance-reason">
        <legend>理由（必須）</legend>
        <label class="field">変更・訂正の理由<textarea name="reason" rows="3" maxlength="1000" required></textarea></label>
      </fieldset>
      <div class="mn-bar actions"><button type="button" class="secondary" id="maintenance-close">キャンセル</button><button type="submit" id="maintenance-submit">保存</button></div>
    </form>
    <?php if ($project): $projectTemplates($facility); else: ?>
    <template id="maintenance-target">
      <div class="mn-fields">
        <label class="field"><?= $facility ?>（必須）<select data-field="facility_id" required><option value="">選択してください</option>
          <?php foreach ($s['facilities'] as $id => $row): if ($row['status'] !== 'active') continue; ?><option value="<?= $id ?>"><?= html($row['name']) ?> #<?= $id ?></option><?php endforeach ?>
        </select></label>
        <label class="field">設備<select data-field="equipment_id"></select></label>
        <button type="button" class="secondary">対象を外す</button>
      </div>
    </template>
    <template id="maintenance-equipment">
      <select><?php foreach ($s['equipment'] as $id => $row): if ($row['status'] !== 'active') continue; ?><option value="<?= $id ?>" data-facility="<?= $row['facility_id'] ?>"><?= html($row['name']) ?> #<?= $id ?></option><?php endforeach ?></select>
    </template>
    <?php endif ?>
    <template id="maintenance-year">
      <div class="mn-fields">
        <label class="field">年度（必須）<input type="number" data-field="year" min="1000" max="9998" required></label>
        <label class="field"><span></span><input data-field="amount" inputmode="numeric" pattern="[0-9]{1,12}"></label>
        <?php if ($project): ?><input type="hidden" data-field="item" value="repair"><?php else: ?><label class="field">費目<select data-field="item"></select></label><?php endif ?>
        <button type="button" class="secondary">年度を外す</button>
      </div>
    </template>
  <?php endif ?>
</div>
