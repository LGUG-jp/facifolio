<?php
declare(strict_types=1);

function budgetCsvYear(array $item, array $summary, array $row): array
{
  $status = [];
  if (!$item['active']) $status[] = '費目無効';
  if (budgetAlertMatches($row, 'unset', $item['mode'])) {
    $status[] = $row['type'] === 0 ? '予算未設定' : '予算未設定・未配分';
  } elseif ($row['type'] !== 0 && $item['mode'] === 'lump_sum') {
    $status[] = '一括管理の内数';
  }
  if ($row['missing']) $status[] = '金額未入力あり';
  if ($row['actual'] === null && !$row['missing'] && $summary['available']) $status[] = '請求なし';
  if ((!$row['type'] || !$summary['available']) && $summary['note'] !== '') $status[] = $summary['note'];
  // 金額・率は集計済みの十進文字列。負の数を文字列用の引用符で保護しない。
  return [workCsvCell($item['name']), BUDGET_MODES[$item['mode']] ?? '方式未設定',
    $row['budget'], $row['actual'], $row['balance'], $row['rate'], $row['warning'],
    $row['actual'] === null && !$row['missing'] ? null : $row['missing'], implode('／', $status)];
}

function writeBudgetCsv($out, array $budget): int
{
  if (fwrite($out, "\xEF\xBB\xBF") !== 3) throw new RuntimeException('CSV を作成できません。');
  $fields = ['費目', '管理方式', '予算額（円）', '実績額（円）', '実績残（円）', '執行率（%）', '警告', '金額未入力（件）', '状態'];
  writeReportRow($out, ['領域', '部署ID', '部署', '年度', '前年度', '費目コード', $fields[0], '対象ID', '対象',
    ...array_slice($fields, 1), ...array_map(static fn($name) => '前年度' . $name, $fields),
    '予算額差（円）', '実績額差（円）', '実績残差（円）', '執行率差（ポイント）', '比較不可理由']);
  $previous = $budget['previous'];
  $scope = [DOMAIN_NAMES[$budget['domain']], $budget['unit'], workCsvCell($budget['department']), $budget['year'], $previous['year']];
  $count = 0;
  foreach ($budget['visible'] as $code => $_) {
    foreach (budgetComparisonRows($budget, $code) as [$row, $comparison]) {
      $current = budgetCsvYear($budget['items'][$code], $budget['summary'][$code], $row);
      $past = $comparison['previous'] === null ? array_fill(0, count($fields), null)
        : budgetCsvYear($previous['items'][$code], $previous['summary'][$code], $comparison['previous']);
      $diff = $comparison['difference'];
      writeReportRow($out, [...$scope, workCsvCell($code), $current[0], $row['type'], workCsvCell($row['label']),
        ...array_slice($current, 1), ...$past, $diff['budget'], $diff['actual'], $diff['balance'], $diff['rate'], $comparison['reason']]);
      ++$count;
    }
  }
  if (!fflush($out) || !rewind($out)) throw new RuntimeException('CSV を作成できません。');
  return $count;
}

function prepareBudgetCsv(PDO $db, $out, string $domain, array $input): void
{
  if (count($input) !== 5 || !isset($input['csrf'], $input['department_id'], $input['year'], $input['alert'], $input['kind'])
      || !isset(BUDGET_ALERTS[$input['alert']]) || !preg_match('/\A[1-9][0-9]{3}\z/', $input['year'])
      || $input['year'] === '1000' || $input['year'] === '9999') {
    throw new HttpError(422, '年度と絞り込み条件を確認してください。');
  }
  $unit = positiveId($input['department_id']);
  $year = (int) $input['year'];
  // 日誌集計と同じく業務の編集職員に限る。台帳帳票の閲覧者向け許可は流用しない。
  transaction($db, function () use ($db, $out, $domain, $unit, $year, $input) {
    $user = currentUser($db, true);
    $state = budgetState($db, $user, $domain, $unit, $year);
    if (!$state['staff']) throw new HttpError(403, 'この部署の予算を出力する権限がありません。');
    $budget = budgetOverview($db, $user, $state, true, $input['alert'], $input['kind']);
    if (!$budget['visible']) throw new HttpError(422, '対象がありません。比較表を表示し直してください。');
    $count = writeBudgetCsv($out, $budget);
    audit($db, $user['id'], 'budget.export', $unit, [
      'domain' => $domain, 'department_id' => $unit, 'year' => $year, 'previous_year' => $year - 1,
      'alert' => $input['alert'], 'kind' => $input['kind'], 'count' => $count, 'purpose' => '予算の年度比較',
    ]);
  });
}
