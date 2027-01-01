<?php
declare(strict_types=1);

function dashboardWork(PDO $db, array $user, string $domain, int $unit, int $year, array $back): array
{
  $actions = $links = [];
  $scope = ['department_id' => (string) $unit] + $back;
  [$from, $to] = workPeriod(['year' => (string) $year]);
  if ($domain === 'park' && isset(inspectionAccess($db, $user['id'])[$unit])) {
    $coverage = ['user' => $user];
    $period = compact('from', 'to');
    inspectionCoverage($db, $coverage, $period + ['department_id' => (string) $unit]);
    foreach ($coverage['groups'] as $group => $name) {
      $total = $coverage['totals'][$group];
      $done = $coverage['done'][$group];
      $missing = $total - $done;
      $rate = $total ? round(100 * $done / $total, 1) . '%（' . groupDigits($done) . ' / ' . groupDigits($total) . '）' : '対象なし';
      $url = '/?page=inspection-coverage' . ledgerSuffix($period + compact('group') + $scope);
      $links[] = ['label' => "{$name}の年度点検率", 'value' => $rate, 'url' => $url . '&show=all'];
      if ($missing) {
        $actions[] = ['priority' => 50, 'label' => "{$name}の未点検", 'value' => groupDigits($missing) . '件',
          'url' => $url . '&show=missing#targets'];
      }
    }
    if ($coverage['equipment']) {
      // 台帳の判定は年度によらず稼働中の設備ごとの最新有効記録。元の検索条件では絞らない。
      $counts = ['prohibited' => 0, 'repair_needed' => 0];
      foreach (ledgerInspectionProgress($db, $unit) as $row) {
        $counts['prohibited'] += $row['prohibited'];
        $counts['repair_needed'] += $row['repair_needed'];
      }
      foreach (['prohibited' => 10, 'repair_needed' => 30] as $judgement => $priority) {
        if (!$counts[$judgement]) continue;
        $actions[] = ['priority' => $priority, 'label' => INSPECTION_RESULTS[$judgement],
          'value' => groupDigits($counts[$judgement]) . '設備',
          'url' => '/?page=parks' . ledgerSuffix(['department_id' => $unit, 'judgement' => $judgement])];
      }
    }
  }
  if ($domain === 'park' && isset(domainAccess($db, $user['id'], 'park', 'work_log')[$unit])) {
    $totals = workAnnualTotals($db, $unit, $from, $to);
    $links[] = ['label' => '年度の作業日誌',
      'value' => groupDigits($totals['jobs']) . '件・延べ' . groupDigits($totals['minutes']) . '分・時間未入力' . groupDigits($totals['missing']) . '件',
      'url' => '/?page=work-summary' . ledgerSuffix(compact('year') + workReturnParams($scope, 'q'))];
  }
  if (isset(domainAccess($db, $user['id'], $domain, 'repair')[$unit])) {
    $until = substr(nowJst(), 0, 10);
    $start = recentRepairStart($until);
    $query = $db->prepare('SELECT CASE WHEN r.work_order_id IS NULL THEN CAST(r.amount_yen AS TEXT) END'
      . recentRepairScope(featureEnabled($db, $unit, $domain, 'equipment')));
    $query->execute([$domain, $unit, $start, $until]);
    $count = 0;
    $amount = '0';
    $includesProject = false;
    while (($yen = $query->fetchColumn()) !== false) {
      ++$count;
      if ($yen === null) $includesProject = true;
      else $amount = utilityAdd($amount, $yen);
    }
    $links[] = ['label' => "最近の修繕（{$start} ～ {$until}）",
      'value' => groupDigits($count) . '件・' . ($includesProject ? '単独修繕 ' : '') . groupDigits($amount) . '円',
      'url' => '/?page=repairs&recent=summary' . ledgerSuffix(compact('domain', 'until') + $scope)];
  }
  if (isset(domainAccess($db, $user['id'], $domain, 'projects')[$unit])) {
    $visible = contractVisibility($db, $domain, $unit, 'project');
    $query = $db->prepare("SELECT o.status,count(*) FROM contracts c JOIN work_orders o ON o.contract_id=c.id
      JOIN contract_years y ON y.contract_id=c.id WHERE c.domain=? AND c.department_id=? AND c.category='project'
      AND y.year=? AND $visible GROUP BY o.status");
    $query->execute([$domain, $unit, $year]);
    $counts = $query->fetchAll(PDO::FETCH_KEY_PAIR);
    $progress = [];
    foreach (['open' => '未完了', 'completed' => '完了', 'cancelled' => '中止'] as $status => $label) {
      if (isset($counts[$status])) $progress[] = $label . ' ' . groupDigits($counts[$status]) . '件';
    }
    $links[] = ['label' => '工事案件', 'value' => $progress ? implode(' ／ ', $progress) : '0件',
      'url' => '/?page=projects' . ledgerSuffix(compact('domain', 'year') + $scope)];
  }
  return compact('actions', 'links');
}
