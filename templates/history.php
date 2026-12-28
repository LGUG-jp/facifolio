<?php
declare(strict_types=1);

$history = $v['history'];
?>
<p><?= html($v['department']) ?> ／ <?= html($labelDomain) ?>管理</p>
<form method="get" action="/" class="search">
  <input type="hidden" name="page" value="history">
  <?php foreach ($v['back'] as $param => $value): ?>
    <input type="hidden" name="<?= html($param) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <input type="hidden" name="domain" value="<?= html($domain) ?>">
  <label for="year">登録年度（西暦）</label>
  <input type="number" name="year" id="year" min="1000" max="<?= html($history['current']) ?>" required value="<?= html($history['year']) ?>">
  <button>集計する</button>
</form>
<p>現在の所管にある台帳のうち、登録時の記録があるものを当時の部署別に集計します。年度は4月から翌年3月までです。</p>
<?php if (!$history['groups']): ?><p>該当する登録記録はありません。</p><?php endif ?>
<?php foreach ($history['groups'] as $unit => $rows): ?>
  <?php $names = array_unique(array_column($rows, 'department')) ?>
  <h2><?= count($names) === 1 ? html($names[0] ?? '当時の部署名不明') : '登録時の部署名は明細に表示' ?>（部署ID <?= html($unit) ?>） <?= count($rows) ?>件</h2>
  <ul>
    <?php foreach ($rows as $row): ?>
      <li><?= html($row['registered_on']) ?>　<?= html($row['department'] ?? '当時の部署名不明') ?>　台帳ID <?= html($row['facility_id']) ?>　<?= html($row['name']) ?></li>
    <?php endforeach ?>
  </ul>
<?php endforeach ?>
<a href="/?page=<?= html($listPage . '&' . http_build_query($v['back'], '', '&', PHP_QUERY_RFC3986)) ?>">台帳に戻る</a>
