<?php
declare(strict_types=1);

$hints = [
  'management_no' => '100文字以内。同じ領域の他の台帳では使えません。',
  'reading' => '100文字以内', 'alias' => '100文字以内', 'address' => '200文字以内',
  'area_sqm' => '0以上の半角数字。小数点を含めて30文字以内。不明な場合は空欄',
  'installed_on' => '例：2026-04-01。不明な場合は空欄', 'note' => '500文字以内',
  'status' => '「廃止」で保存すると編集できなくなります。再開する場合は「休止」を選んでください。',
];
$selections = ['status' => LEDGER_STATUSES, 'daily' => ['0' => '対象外', '1' => '対象']];
foreach (LEDGER_ATTRIBUTES as $key => $label):
  $value = (string) ($input[$key] ?? LEDGER_DEFAULTS[$key]);
  $invalid = $error?->field === $key;
  $description = trim((isset($hints[$key]) ? "hint-$key" : '') . ($invalid ? " error-$key" : ''));
  ?>
  <div class="field">
    <label for="<?= $key ?>"><?= html($label) ?></label>
    <?php if (isset($selections[$key])): ?>
      <select id="<?= $key ?>" name="<?= $key ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?>
        <?= $description !== '' ? 'aria-describedby="' . $description . '"' : '' ?>>
        <?php if (!isset($selections[$key][$value])): ?><option value="" selected>選び直してください</option><?php endif ?>
        <?php foreach ($selections[$key] as $code => $title): ?>
          <option value="<?= html($code) ?>"<?= $value === (string) $code ? ' selected' : '' ?>><?= html($title) ?></option>
        <?php endforeach ?>
      </select>
    <?php else: ?>
      <input type="text" id="<?= $key ?>" name="<?= $key ?>" value="<?= html($value) ?>" autocomplete="off"
        aria-describedby="<?= $description ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?><?= $key === 'area_sqm' ? ' inputmode="decimal"' : '' ?>>
    <?php endif ?>
    <?php if (isset($hints[$key])): ?><small id="hint-<?= $key ?>"><?= html($hints[$key]) ?></small><?php endif ?>
    <?php if ($invalid): ?><strong class="invalid" id="error-<?= $key ?>"><?= html($error->getMessage()) ?></strong><?php endif ?>
  </div>
<?php endforeach ?>
