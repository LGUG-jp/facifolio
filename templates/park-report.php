<?php
declare(strict_types=1);

$input = $v['input'];
$selectedOnly = ($input['scope'] ?? '') === 'selected';
$report = $v['report'];
$columns = $report['columns'];
$labels = $report['labels'];
?>
<div class="heading">
  <p>検索語　<strong><?= html($report['q'] !== '' ? $report['q'] : '指定なし') ?></strong> ／ 絞り込み条件 <?= groupDigits(count($report['filters'])) ?>件</p>
  <a href="/?page=<?= html($report['detail']) ?>"><?= html($report['department']['name']) ?>の<?= html($labelDomain) ?>台帳に戻る</a>
</div>
<?php if (!empty($v['reportSaved'])): ?><p role="status" class="success">この所管で使う列設定を保存しました。</p><?php endif ?>
<form class="fields" id="report"<?= $error ? ' data-retained' : '' ?> action="/?page=<?= $domain ?>-report" method="post">
  <?php csrfInput() ?>
  <?php foreach ($report['back'] as $key => $value): ?>
    <input type="hidden" name="<?= html($key) ?>" value="<?= html($value) ?>">
  <?php endforeach ?>
  <input type="hidden" name="revision" value="<?= html($input ? ($input['revision'] ?? 'invalid') : $report['revision']) ?>">
  <div class="report-layout">
  <fieldset class="fields" id="report-scope" tabindex="-1" aria-describedby="report-count scope-error">
    <legend>出力範囲</legend>
    <label class="choice"><input type="radio" name="scope" value="all"<?= !$selectedOnly ? ' checked' : '' ?>>一覧の絞り込み結果すべて（<?= html(groupDigits(count($report['parks']))) ?>件）</label>
    <label class="choice"><input type="radio" name="scope" value="selected"<?= $selectedOnly ? ' checked' : '' ?>>下で選んだ<?= html($labelDomain) ?>のみ</label>
    <strong id="report-count" role="status"></strong>
    <strong id="scope-error" class="invalid" hidden></strong>
    <div class="report-rows" role="group" aria-label="台帳の選択">
      <?php if (!$report['parks']): ?><p>絞り込みに合う台帳はありません。</p><?php endif ?>
      <?php foreach ($report['parks'] as $park): ?>
        <label class="choice"><input type="checkbox" name="row_<?= $park['id'] ?>" value="1"<?= isset($input['row_' . $park['id']]) ? ' checked' : '' ?>>
          <span><?= html($park['name']) ?><br><small>台帳ID <?= $park['id'] ?> ／ 管理番号 <?= html($park['management_no'] ?? '未登録') ?></small></span></label>
      <?php endforeach ?>
    </div>
  </fieldset>
  <section class="fields report-settings">
  <h2>列と見出し</h2>
  <p>出力する項目に列順を入力します。小さい順に左から並び、空欄の列は出力しません。保存した列順と列名は次回この画面を開くと反映されます。</p>
  <?php if (array_diff_key($columns, $labels)): ?>
    <p class="info" role="status">注意：利用できない列があります。設定を保存し直すと、その列が設定から外れます。</p>
  <?php endif ?>
  <div class="report-columns" role="region" aria-label="出力列の設定" tabindex="0">
    <table>
      <thead><tr><th scope="col">台帳項目</th><th scope="col">列順</th><th scope="col">出力列名</th></tr></thead>
      <tbody>
  <?php $position = 0; foreach (array_intersect_key($columns, $labels) + $labels as $key => $heading):
    $field = $report['definitions'][$key] ?? null; ?>
    <tr>
      <th scope="row" id="column_<?= html($key) ?>"><?= html($labels[$key]) ?><?= $field ? '（項目ID ' . $field['id'] . ($field['is_active'] ? '' : '・無効') . '）' : '' ?></th>
      <?php foreach (['order' => '列順', 'heading' => '出力列名'] as $kind => $caption):
        $name = $kind . '_' . $key;
        $value = $input[$name] ?? ($kind === 'order' ? (isset($columns[$key]) ? ++$position : '') : $heading);
        $invalid = $error?->field === $name; ?>
        <td>
          <label for="<?= html($name) ?>" id="label_<?= html($name) ?>"><?= $caption ?></label>
          <input id="<?= html($name) ?>" aria-labelledby="column_<?= html($key) ?> label_<?= html($name) ?>"
            aria-describedby="error_<?= html($name) ?>"<?= $invalid ? ' aria-invalid="true"' : '' ?>
            <?php if ($kind === 'order'): ?>inputmode="numeric" placeholder="除外" pattern="[1-9][0-9]{0,5}"<?php endif ?>
            name="<?= html($name) ?>"<?= $kind === 'heading' ? ' maxlength="100"' : '' ?> value="<?= html($value) ?>">
          <small class="invalid" id="error_<?= html($name) ?>"><?= $invalid ? html($error->getMessage()) : '' ?></small>
        </td>
      <?php endforeach ?>
    </tr>
  <?php endforeach ?>
      </tbody>
    </table>
  </div>
  <div class="heading">
    <p id="report-order" tabindex="0"></p>
  <?php if (($v['error']->status ?? null) === 409): ?>
    <p>送信した列設定を表示しています。必要な内容を控えてから、<a href="/?page=<?= $domain ?>-report<?= html(ledgerSuffix($report['back'])) ?>">現在の設定を開いてください</a>。</p>
  <?php else: ?>
    <button class="secondary" type="submit" name="action" value="save" formnovalidate>自分の列設定を保存</button>
  <?php endif ?>
  </div>
  </section>
  </div>
  <section class="report-export">
  <h2>今回の出力</h2>
  <details><summary>ファイル形式と帳票での使い方</summary>
  <p>帳票の差し込み元にこのCSVを指定してください。UTF-8（BOMなし）、改行はCRLFです。先頭のゼロを残すには、表計算ソフトの取込時に管理番号を文字列に指定してください。式に見える文字列や予約語などには先頭に「'」を付けます。</p>
  <p>選択項目は「名称（選択肢ID 番号）」で出力します。<?php if ($domain === 'park'): ?>公園のCSV更新に使う場合は、名称ではなく選択肢IDの番号だけを指定してください。<?php endif ?></p>
  </details>
  <label class="field" for="purpose">出力目的（必須）<input id="purpose" name="purpose" value="<?= html($input['purpose'] ?? '') ?>" maxlength="100" required aria-describedby="purpose-note purpose-error"<?= $error?->field === 'purpose' ? ' aria-invalid="true"' : '' ?>></label>
  <p><strong id="purpose-error" class="invalid"><?= $error?->field === 'purpose' ? html($error->getMessage()) : '' ?></strong> <span id="purpose-note">目的は監査記録に残ります。個人名や秘密情報は記入しないでください。</span></p>
  <button type="submit" name="action" value="export">この列順でCSVをダウンロード</button>
  </section>
</form>
