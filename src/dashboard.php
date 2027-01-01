<?php
declare(strict_types=1);

// 復帰先は自画面で組み立てる。業務側の種別・費目と、元の比較条件を混ぜない。
function dashboardOrigin(array &$view, string $key, array $input): void
{
  if (($input['dash'] ?? '') !== '1') return;
  $screen = &$view[$key];
  $origin = ['dash' => '1'];
  foreach (['dash_type', 'dash_category', 'dash_metric'] as $field) {
    if (isset($input[$field])) $origin[$field] = textField($input, $field, '比較条件', 32, false);
  }
  $screen['base'] += $origin;
  $view['dashboardBack'] = '/?' . http_build_query(['page' => 'dashboard', 'year' => $screen['year']] + $screen['base'])
    . ($key === 'budget' ? '#finance' : '#energy');
}

function dashboardPage(PDO $db, array &$view, array $input): void
{
  $user = $view['user'];
  $domain = $view['domain'];
  $unit = positiveId($input['department_id'] ?? '');
  if (($input['domain'] ?? '') !== $domain || !isset($view['ledgerAccess'][$unit])) {
    throw new HttpError(404, '対象が見つかりません。');
  }
  $year = $input['year'] ?? (string) repairYear(nowJst());
  if (!is_string($year) || !preg_match('/\A[1-9][0-9]{3}\z/', $year) || $year === '9999') {
    throw new HttpError(422, '年度は1000から9998までの西暦4桁で指定してください。');
  }
  $year = (int) $year;
  $return = parkLedgerReturn($input, $unit, $domain);
  $back = $return['back'];
  if (isset($back['id'])) {
    $exists = $db->prepare('SELECT 1 FROM facilities WHERE id=? AND department_id=? AND domain=?');
    $exists->execute([$back['id'], $unit, $domain]);
    if (!$exists->fetchColumn()) {
      unset($input['id'], $back['id']);
      $return = parkLedgerReturn($input, $unit, $domain);
    }
  }
  $view['detail'] = $return['detail'];
  $work = dashboardWork($db, $user, $domain, $unit, $year, $back);
  $actions = $work['actions'];
  $base = ['domain' => $domain] + $back;
  $compare = [];
  $utilities = [];
  if (featureEnabled($db, $unit, $domain, 'utility')) {
    $type = $input['dash_type'] ?? 'electricity';
    $metric = $input['dash_metric'] ?? 'amount_yen';
    $category = $input['dash_category'] ?? 'all';
    if (!is_string($type) || !isset(UTILITY_TYPES[$type]) || !in_array($metric, ['amount_yen', 'usage_amount'], true)
        || !is_string($category)) throw new HttpError(422, '光熱費の比較条件を確認してください。');
    $compare = ['dash_type' => $type, 'dash_metric' => $metric, 'dash_category' => $category];
    foreach (UTILITY_TYPES as $code => $label) {
      // 上段の要確認は所管全体。種別指定は選択中の比較パネルだけに適用する。
      $scope = ['domain' => $domain, 'user' => $user];
      $query = ['year' => (string) $year, 'utility_type' => $code] + array_map('strval', $base);
      utilitySummary($db, $scope, $query);
      $summary = $scope['utilitySummary'];
      $url = '/?' . http_build_query(['page' => 'utility-summary', 'dash' => 1] + $query + $compare);
      foreach (UTILITY_FOLLOW_UP as $key => $reason) {
        $priority = ['missing' => 40, 'unread' => 45, 'amount' => 46][$key];
        $months = [];
        foreach ($summary['period']['months'] as $month) {
          $count = $summary['months'][$month]['current']['reasons'][$reason] ?? 0;
          if ($count) $months[] = ['month' => $month, 'count' => $count, 'url' => $url . '&month=' . $month . '&follow=' . $key . '#details'];
        }
        if ($months) $actions[] = ['priority' => $priority, 'label' => $label . '・' . $reason,
          'value' => array_sum(array_column($months, 'count')) . ($reason === '検針日未確認' ? '候補' : '件'),
          'months' => $months, 'url' => $months[0]['url']];
      }
      if ($code === $type) {
        if ($category !== 'all' && isset($summary['categories'][$category])) {
          utilitySummary($db, $scope, $query + ['category' => $category]);
        }
        $utilities = $scope['utilitySummary'] + ['metric' => $metric, 'invalid' => !isset($summary['categories'][$category])];
      }
    }
  }
  $links = ['dash' => 1, 'year' => $year] + $compare + $base;
  $budgets = [];
  if (featureEnabled($db, $unit, $domain, 'budget')) {
    $state = budgetState($db, $user, $domain, $unit, $year);
    $summary = budgetSummary($db, $user['id'], $state, false);
    $counts = [];
    foreach ($summary as $code => $item) {
      $name = $state['items'][$code]['name'];
      $mode = $state['items'][$code]['mode'];
      $budgets[$code] = ['name' => $name, 'row' => $item['rows'][0], 'note' => $item['note'], 'available' => $item['available']];
      foreach ($item['rows'] as $row) {
        foreach (['over', 'watch', 'unset'] as $alert) {
          if (!budgetAlertMatches($row, $alert, $mode)) continue;
          $group = $row['type'] === 0 ? '全体' : '種別';
          $counts[$alert][$group] = ($counts[$alert][$group] ?? 0) + 1;
        }
      }
    }
    foreach (['over' => [20, '予算超過'], 'watch' => [60, '光熱費予算の注意'], 'unset' => [70, '予算未設定']] as $alert => [$priority, $label]) {
      if (!isset($counts[$alert])) continue;
      $values = [];
      foreach ($counts[$alert] as $group => $count) $values[] = $group . ' ' . $count . '件';
      $actions[] = ['priority' => $priority, 'label' => $label, 'value' => implode(' ／ ', $values),
        'url' => '/?' . http_build_query(['page' => 'budget', 'alert' => $alert] + $links)];
    }
  }
  usort($actions, static fn($a, $b) => $a['priority'] <=> $b['priority']);
  $view['dashboard'] = compact('year', 'base', 'links', 'compare', 'utilities', 'budgets', 'actions', 'work');
}
