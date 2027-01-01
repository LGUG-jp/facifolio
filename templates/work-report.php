<?php
declare(strict_types=1);

$isSummary = $page === 'work-summary';
$labels = ['year' => '年度（西暦）', 'from' => '開始日', 'to' => '終了日', 'facility_id' => '公園',
  'work_type_id' => '作業種別', 'person_id' => '作業員', 'status' => '作業状態', 'content' => '作業内容（部分一致）'];
$active = array_filter($filters, static fn($value) => $value !== '');
?>
<details id="work-search" class="filters"<?= $error || ($input['closed'] ?? '') !== '1' ? ' open' : '' ?>>
  <summary>検索条件（年度は4月から翌年3月まで）</summary>
  <form method="get" role="search" class="search" action="/">
    <?php foreach ($base as $field => $value): ?>
      <input type="hidden" name="<?= html($field) ?>" value="<?= html($value) ?>">
    <?php endforeach ?>
    <?php foreach ($labels as $field => $label): ?>
      <div class="field">
        <label for="<?= $field ?>"><?= $label ?></label>
        <?php if (isset($report['choices'][$field])): ?>
          <select name="<?= $field ?>" id="<?= $field ?>"<?= $error?->field === $field ? ' aria-invalid="true" aria-describedby="work-error"' : '' ?>>
            <option value="">すべて</option>
            <?php foreach ($report['choices'][$field] as $key => $name): ?>
              <option value="<?= html($key) ?>"<?= (string) $key === $filters[$field] ? ' selected' : '' ?>><?= html($name) ?></option>
            <?php endforeach ?>
          </select>
        <?php else: ?>
          <input name="<?= $field ?>" id="<?= $field ?>" value="<?= html($filters[$field]) ?>"
            <?php if ($field === 'year'): ?>type="number" min="1000" max="9998"
            <?php elseif ($field === 'content'): ?>type="search" maxlength="100"
            <?php else: ?>type="date"<?php endif ?>
            <?= $error?->field === $field ? 'aria-invalid="true" aria-describedby="work-error"' : '' ?>>
        <?php endif ?>
      </div>
    <?php endforeach ?>
    <div class="search">
      <a href="/?<?= html(http_build_query($base)) ?>">条件を解除</a>
      <button><?= $isSummary ? '集計する' : '検索' ?></button>
    </div>
    <?php if (isset($labels[$error?->field])): ?><strong id="work-error" class="invalid"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </form>
</details>
<?php if ($error) return; ?>
<section id="work-totals" tabindex="-1" aria-label="集計結果">
  <div class="work-applied">
    <strong>適用中</strong>
    <?php if ($filters['facility_id'] === ''): ?><span>所管の全公園</span><?php endif ?>
    <?php foreach ($active as $field => $value): ?>
      <span><?= $labels[$field] ?>：<?= html($report['choices'][$field][$value] ?? $value) ?></span>
    <?php endforeach ?>
  </div>
  <div class="work-metrics">
    <strong>作業<?= html(groupDigits(count($report['rows']))) ?>件</strong>
    <strong>延べ<?= html(groupDigits($report['minutes'])) ?>分</strong>
    <strong>時間未入力<?= html(groupDigits($report['missing'])) ?>件</strong>
    <?php if ($isSummary): ?>
      <a id="open-detail" class="button" href="<?= html($detailLink()) ?>#work-totals">同じ条件で明細を開く</a>
    <?php elseif ($report['rows']): ?>
      <a href="#work-rows">明細へ</a>
    <?php endif ?>
    <?php guideButton('work-total-guide', '延べ時間と集計範囲',
      $filters['person_id'] === '' ? '延べ時間は一人当たりの分数と人数の積を合計します。' : '延べ時間は選んだ作業員一人の分数を合計します。',
      '時間未入力の作業は件数だけに含めます。取消済みと旧版は集計・CSVの対象外です。') ?>
  </div>
</section>
<?php if (!$report['rows']): ?>
  <p class="empty">条件に合う有効な日誌はありません。</p>
<?php else: ?>
  <div class="inspection-table work-groups" role="region" tabindex="0" aria-label="作業種別ごとの集計">
    <table>
      <thead><tr><th scope="col">作業種別（同じIDは直近の作業時の名称）</th><th scope="col">作業件数</th><th scope="col">延べ時間（人・分）</th><th scope="col">時間未入力件数</th></tr></thead>
      <tbody>
        <?php foreach ($report['groups'] as $id => $group):
          $count = html(groupDigits($group['count']));
          $target = !$isSummary && $filters['work_type_id'] !== '' ? '#work-rows'
            : $detailLink(['work_type_id' => (string) $id]) . '#work-totals'; ?>
          <tr>
            <th scope="row"><?= html($group['name']) ?>（ID <?= $id ?>）</th>
            <td><a id="work-type-<?= $id ?>" href="<?= html($target) ?>" aria-label="<?= html($group['name']) ?>（ID <?= $id ?>）の<?= $count ?>件の明細を開く"><?= $count ?>件の明細を開く</a></td>
            <td><?= html(groupDigits($group['minutes'])) ?></td><td><?= html(groupDigits($group['missing'])) ?></td>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </div>
<?php endif ?>
