<?php
declare(strict_types=1);

$edit = $v['edit'];
$latest = $error?->latest;
$invalid = $error?->field === 'name';
$target = $v['original'] ?? $edit;
?>
<p class="form-target">
  <strong><?= html($target['name']) ?></strong>
  台帳ID <?= html($edit['id']) ?>
  <?php if (isset($target['version'])): ?> ／ 版 <?= html($target['version']) ?><?php endif ?>
  <?php if (isset($target['version']) && (string) $target['version'] !== (string) $edit['expected_version']): ?>
    （入力時の版 <?= html($edit['expected_version']) ?>）
  <?php endif ?>
  <?php if (isset($v['department'])): ?> ／ <?= html($v['department']) ?><?php endif ?>
</p>
<?php if ($latest): ?>
  <?php
  $labels = ['name' => $labelDomain . '名'] + LEDGER_ATTRIBUTES;
  if ($domain === 'facility') {
    $labels += ['type_master_id' => '施設種別', 'area_master_id' => '地域', 'management_category_id' => '管理区分'];
  }
  ?>
  <section class="comparison" aria-label="現在の版と入力の比較">
    <table>
      <thead><tr><th scope="col">項目</th><th scope="col">保存済み（版 <?= html($latest['version']) ?>）</th><th scope="col">あなたの入力</th></tr></thead>
      <tbody>
        <?php foreach ($labels as $key => $label): ?>
          <?php if ($key !== 'name' && (string) ($latest[$key] ?? '') === (string) ($edit[$key] ?? '')) continue ?>
          <tr>
            <th scope="row"><a href="#<?= html($key) ?>"><?= html($label) ?></a></th>
            <?php foreach ([$latest, $edit] as $record):
              $value = (string) ($record[$key] ?? '');
              if ($key === 'status') $value = LEDGER_STATUSES[$value] ?? $value;
              if ($key === 'area_sqm') $value = groupDigits($value);
              if ($key === 'daily') $value = ['対象外', '対象'][$value] ?? $value;
              if (isset(PARK_CLASSIFICATIONS[$key]) && $value !== '') {
                $value = ($v['fieldForm']['choices'][$key][$value] ?? '利用できません') . '（ID ' . $value . '）';
              }
              ?>
              <td><?= html($value === '' ? '未入力' : $value) ?></td>
            <?php endforeach ?>
          </tr>
        <?php endforeach ?>
      </tbody>
    </table>
  </section>
  <p>名称と内容が異なる項目を表示しています。先に保存された内容を確認してから、入力を修正してください。</p>
<?php endif ?>
<div class="alert" role="alert" tabindex="-1" hidden id="unknown">
  <p>応答が届かず、保存結果がわかりません。先に<?= html($labelDomain) ?>詳細を確認してください。</p>
  <a href="/?page=<?= html($v['detail']) ?>#detail" target="_blank" rel="noopener">別のタブで保存結果を確認</a>
  <p>反映されていない場合に限り、24時間以内に同じ内容で再送してください。</p>
</div>
<form class="fields" method="post" action="/?page=<?= html($editPage) ?>">
  <?php csrfInput() ?>
  <?php foreach (['id', 'department_id', 'expected_version', 'key'] as $field): ?>
    <input type="hidden" name="<?= html($field) ?>" value="<?= html($edit[$field]) ?>">
  <?php endforeach ?>
  <input type="hidden" name="q" value="<?= html($v['q']) ?>">
  <input type="hidden" name="layout" value="<?= html($v['layout']) ?>">
  <?php foreach ($v['backFilters'] as $param => $value): ?>
    <input type="hidden" name="<?= html($param) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <h2>基本情報</h2>
  <div class="field attribute-name">
    <label for="name"><?= html($labelDomain) ?>名<span class="required">必須</span></label>
    <input type="text" id="name" name="name" value="<?= html($edit['name']) ?>" required
      aria-describedby="hint-name<?= $invalid ? ' error-name' : '' ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?>>
    <small id="hint-name">100文字以内</small>
    <?php if ($invalid): ?><strong class="invalid" id="error-name"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </div>
  <?php $input = $edit; require __DIR__ . '/ledger-attributes.php' ?>
  <?php if (isset($v['fieldForm'])): ?>
    <?php $fieldForm = $v['fieldForm']; require __DIR__ . '/fields-form.php' ?>
  <?php endif ?>
  <?php if ($latest): ?>
    <div class="choice">
      <input type="checkbox" id="reviewed" required>
      <label for="reviewed">版 <?= html($latest['version']) ?> の内容を確認し、入力した内容で置き換えます</label>
    </div>
  <?php endif ?>
  <div class="actions">
    <details class="discard">
      <summary><?= html($labelDomain) ?>詳細に戻る</summary>
      <p>名称・属性の変更を破棄し、元の検索条件で台帳ID <?= html($edit['id']) ?> に戻ります。</p>
      <a href="/?page=<?= html($v['detail']) ?>#detail">変更を破棄して最新の詳細を開く</a>
    </details>
    <?php if ($error?->reason !== 'DELETED_CONFLICT'): ?>
      <button><?= $error?->status === 503 ? '再試行' : $labelDomain . 'の変更を保存' ?></button>
    <?php endif ?>
  </div>
</form>
