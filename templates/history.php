<?php
declare(strict_types=1);

$history = $v['history'];
$year = $history['year'];
$groups = $history['groups'];
$total = array_sum(array_map('count', $groups));
?>
<div class="history-tools">
  <form method="get" action="/" class="search" role="search">
    <input type="hidden" name="page" value="history">
    <?php foreach ($v['back'] + $v['backFilters'] as $param => $value): ?>
      <input type="hidden" name="<?= html($param) ?>" value="<?= html($value) ?>">
    <?php endforeach ?>
    <input type="hidden" name="domain" value="<?= html($domain) ?>">
    <div class="field">
      <label for="year">登録年度（西暦）<span class="required">必須</span></label>
      <input type="number" name="year" id="year" min="1000" max="<?= html($history['current']) ?>" required value="<?= html($year) ?>">
    </div>
    <button class="find">集計する</button>
  </form>
  <a class="button secondary" href="/?page=<?= html($listPage . ledgerSuffix($v['back'] + $v['filters'])) ?><?= isset($v['back']['id']) ? '#detail' : '' ?>"><?= html($labelDomain) ?>台帳に戻る</a>
</div>
<div class="history-scope">
  <div>対象年度<strong><?= html($year) ?>年度</strong><?= html($year) ?>年4月〜<?= html((int) $year + 1) ?>年3月</div>
  <div>現在の所管<strong><?= html($v['department']) ?></strong></div>
  <div>登録記録<strong><?= html(groupDigits($total)) ?>件</strong>登録時の部署 <?= html(groupDigits(count($groups))) ?>件</div>
</div>
<?php if (!$groups): ?>
  <p class="info">該当する登録記録はありません。別の年度を指定してください。</p>
<?php else: ?>
  <div class="history-body">
    <nav aria-label="登録時の部署別件数" id="units" tabindex="-1">
      <h2>登録時の部署別件数</h2>
      <?php foreach ($groups as $unit => $rows):
        $names = array_unique(array_column($rows, 'department'));
        $label = count($names) === 1 ? ($names[0] ?? '当時の部署名不明') : '登録時の部署名は明細に表示';
        ?>
        <a href="#unit-<?= html($unit) ?>"><?= html($label) ?>（部署ID <?= html($unit) ?>） <?= html(groupDigits(count($rows))) ?>件</a>
      <?php endforeach ?>
    </nav>
    <div>
      <?php foreach ($groups as $unit => $rows): ?>
        <section id="unit-<?= html($unit) ?>" tabindex="-1">
          <div class="heading">
            <h2>部署ID <?= html($unit) ?> の登録明細（<?= html(groupDigits(count($rows))) ?>件）</h2>
            <a href="#units">部署別件数に戻る</a>
          </div>
          <table aria-label="部署ID <?= html($unit) ?> の登録明細">
            <thead><tr><th scope="col">登録日</th><th scope="col">登録時の部署</th><th scope="col">台帳ID</th><th scope="col">登録時の<?= html($labelDomain) ?>名</th></tr></thead>
            <tbody>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?= html($row['registered_on']) ?></td>
                  <td><?= html($row['department'] ?? '当時の部署名不明') ?></td>
                  <td><code><?= html($row['facility_id']) ?></code></td>
                  <td><?= html($row['name']) ?></td>
                </tr>
              <?php endforeach ?>
            </tbody>
          </table>
        </section>
      <?php endforeach ?>
    </div>
  </div>
<?php endif ?>
