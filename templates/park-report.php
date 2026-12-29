<?php
declare(strict_types=1);

$input = $v['input'];
$selectedOnly = ($input['scope'] ?? '') === 'selected';
$report = $v['report'];
$columns = $report['columns'];
$labels = $report['labels'];
?>
<a href="/?page=<?= html($report['detail']) ?>"><?= html($report['department']['name']) ?>の<?= html($labelDomain) ?>台帳に戻る</a>
<?php if (!empty($v['reportSaved'])): ?><p role="status" class="success">この所管で使う列設定を保存しました。</p><?php endif ?>
<form class="fields" action="/?page=<?= $domain ?>-report" method="post">
  <?php csrfInput() ?>
  <?php foreach ($report['back'] as $key => $value): ?>
    <input type="hidden" name="<?= html($key) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <input type="hidden" name="revision" value="<?= html($input ? ($input['revision'] ?? 'invalid') : $report['revision']) ?>">
  <fieldset class="fields" id="report-scope">
    <legend>出力範囲</legend>
    <label class="choice"><input type="radio" name="scope" value="all"<?= !$selectedOnly ? ' checked' : '' ?>>一覧の絞り込み結果すべて（<?= count($report['parks']) ?>件）</label>
    <label class="choice"><input type="radio" name="scope" value="selected"<?= $selectedOnly ? ' checked' : '' ?>>下で選んだ<?= html($labelDomain) ?>のみ</label>
    <details<?= $input ? ' open' : '' ?>>
      <summary>対象を確認・選択する</summary>
      <?php foreach ($report['parks'] as $park): ?>
        <label class="choice"><input type="checkbox" name="row_<?= $park['id'] ?>" value="1"<?= isset($input['row_' . $park['id']]) ? ' checked' : '' ?>>
          <?= html($park['management_no'] ?? '') ?>　<?= html($park['name']) ?>（台帳ID <?= $park['id'] ?>）</label>
      <?php endforeach ?>
    </details>
  </fieldset>
  <h2>列と見出し</h2>
  <p>出力する項目に列順を入力します。小さい順に左から並び、空欄の列は出力しません。保存した列順と列名は次回この画面を開くと反映されます。</p>
  <?php if (array_diff_key($columns, $labels)): ?>
    <p role="alert">利用できない列があります。設定を保存し直すと、その列が設定から外れます。</p>
  <?php endif ?>
  <?php $position = 0; foreach (array_intersect_key($columns, $labels) + $labels as $key => $heading):
    $field = $report['definitions'][$key] ?? null; ?>
    <fieldset class="search">
      <legend><?= html($labels[$key]) ?><?= $field ? '（項目ID ' . $field['id'] . ($field['is_active'] ? '' : '・無効') . '）' : '' ?></legend>
      <label>列順<input type="number" min="1" max="999999" name="order_<?= html($key) ?>" value="<?= html($input['order_' . $key] ?? (isset($columns[$key]) ? ++$position : '')) ?>"></label>
      <label>出力列名<input id="heading_<?= html($key) ?>" name="heading_<?= html($key) ?>" maxlength="100" value="<?= html($input['heading_' . $key] ?? $heading) ?>"></label>
    </fieldset>
  <?php endforeach ?>
  <?php if (($v['error']->status ?? null) === 409): ?>
    <p>送信した列設定を表示しています。必要な内容を控えてから、<a href="/?page=<?= $domain ?>-report<?= html(ledgerSuffix($report['back'])) ?>">現在の設定を開いてください</a>。</p>
  <?php else: ?>
    <button type="submit" name="action" value="save" formnovalidate>自分の列設定を保存</button>
  <?php endif ?>
  <h2>帳票用CSVを出力</h2>
  <p>帳票の差し込み元にこのCSVを指定してください。UTF-8（BOMなし）、改行はCRLFです。先頭のゼロを残すには、表計算ソフトの取込時に管理番号を文字列に指定してください。式に見える文字列や予約語などには先頭に「'」を付けます。</p>
  <p>選択項目は「名称（選択肢ID 番号）」で出力します。<?php if ($domain === 'park'): ?>公園のCSV更新に使う場合は、名称ではなく選択肢IDの番号だけを指定してください。<?php endif ?></p>
  <label>出力目的（必須）<input id="purpose" name="purpose" value="<?= html($input['purpose'] ?? '') ?>" maxlength="100" required aria-describedby="purpose-note"></label>
  <p id="purpose-note">目的は監査記録に残ります。個人名や秘密情報は記入しないでください。</p>
  <button type="submit" name="action" value="export">この列順でCSVをダウンロード</button>
</form>
