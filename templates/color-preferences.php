<?php
declare(strict_types=1);

$labels = ['base' => '基本テーマ'];
foreach ($v['domains'] as $area => $_) $labels[$area] = DOMAIN_NAMES[$area] . '管理';
?>
<dialog class="sheet" id="color-options" aria-labelledby="color-heading">
  <h2 id="color-heading">配色設定</h2>
  <form class="fields" action="/?page=color-preferences" method="post" autocomplete="off"
        data-scope="<?= html($v['colorScope']) ?>" data-version="<?= (int) $v['colors']['version'] ?>">
    <?php csrfInput() ?>
    <?php foreach ($labels as $scopeName => $caption): ?>
      <label>
        <span class="color-sample" data-theme="<?= html($v['colors'][$scopeName] ?: $v['colors']['base']) ?>"><?= html($caption) ?></span>
        <select name="<?= html($scopeName) ?>">
          <?php if ($scopeName !== 'base'): ?><option value=""<?= $v['colors'][$scopeName] === '' ? ' selected' : '' ?>>基本に従う</option><?php endif ?>
          <?php foreach (COLOR_THEMES as $key => $name): ?>
            <option value="<?= html($key) ?>"<?= $v['colors'][$scopeName] === $key ? ' selected' : '' ?>><?= html($name) ?></option>
          <?php endforeach ?>
        </select>
      </label>
    <?php endforeach ?>
    <div role="status" hidden></div>
    <div class="actions">
      <button class="secondary" type="button" data-defaults>初期設定に戻す</button>
      <button class="secondary" type="button" data-cancel>キャンセル</button>
      <button type="submit">保存</button>
    </div>
  </form>
</dialog>
