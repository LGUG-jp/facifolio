import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { createHash, randomBytes } from 'node:crypto'
import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { client, fixture, hidden } from './fixture.mjs'

const app = fixture()
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
const cli = 'scripts/demo/generate.php'
const clean = { ...app.env }
delete clean.FACIFOLIO_CONFIG_PATH
function generate(path, size, env = clean) {
  return spawnSync('php', [cli, path, '--size=' + size], { env, encoding: 'utf8' })
}
const root = join(app.root, '..', 'demo')
const repeat = join(app.root, '..', 'repeat')
function select(path) {
  app.env.FACIFOLIO_CONFIG_PATH = join(path, 'config', 'config.json')
}
function sample() {
  return ['facilities', 'equipments', 'inspections', 'repairs', 'work_logs', 'utility_records',
    'budgets', 'budget_modes', 'budget_revisions'].map(table =>
    app.php('-r', `require 'src/bootstrap.php'; $db=connectDb(loadConfig());
      $rows=$db->query("SELECT * FROM ${table} ORDER BY id")->fetchAll();
      foreach ($rows as &$row) unset($row['created_at'], $row['updated_at']);
      echo hash('sha256',serialize($rows));`))
}
try {
  check(generate(root, 'invalid').status === 2 && !existsSync(root), '規模の誤指定')
  check(generate(root, 'small', app.env).status === 2 && !existsSync(root), '既存の設定を拒否')
  check(generate(root, 'small', { ...clean, FACIFOLIO_DB_PATH_FILE: '' }).status === 2 && !existsSync(root), '空の上書き設定も拒否')
  check(generate('relative', 'small').status === 1, '相対パスを拒否')
  check(generate(process.cwd(), 'small').status === 1, 'アプリ内を拒否')
  const result = generate(root, 'small')
  check(result.status === 0 && !result.stderr && !/[a-f0-9]{32}/.test(result.stdout), '認証情報を出力せず生成')
  select(root)
  const sql = app.sql
  check(sql("SELECT count(*) FROM plan_markers p JOIN equipments e ON e.id=p.equipment_id WHERE e.name='すべり台' AND e.facility_id=1") === '2', '同名の遊具2台を配置')
  check(sql("SELECT count(*) FROM work_drafts d JOIN users u ON d.user_id=u.id WHERE u.login='demo-staff' AND d.facility_id=1 AND json_extract(d.payload,'$.rows[0].duration_minutes')=''") === '1', '職員本人の分数未入力の下書き1件')
  const before = sample()
  const original = readFileSync(join(root, 'db', 'facifolio.sqlite'))
  check(generate(root, 'large').status === 1 && original.equals(readFileSync(join(root, 'db', 'facifolio.sqlite'))), '再実行で DB を変更しない')
  const secretHash = () => createHash('sha256').update(JSON.parse(readFileSync(app.env.FACIFOLIO_CONFIG_PATH)).app_secret).digest('hex')
  const secret = secretHash()
  check(generate(root, 'small').status === 1 && (secret === secretHash()), '既存の設定を保持')
  assert.deepEqual(sample(), before)
  check(generate(repeat, 'small').status === 0, '別領域で再生成')
  select(repeat)
  check(secret !== secretHash(), '別の設定を作成')
  assert.deepEqual(sample(), before)
  select(root)
  check(sql('PRAGMA integrity_check') === 'ok' && !sql('PRAGMA foreign_key_check'), 'DB 整合性')
  for (const [table, count] of Object.entries({ facilities: 4, equipments: 30, inspections: 108, repairs: 21, work_logs: 51, utility_records: 280 })) {
    check(Number(sql('SELECT count(*) FROM ' + table)) === count, table)
  }
  check(sql('SELECT count(*) FROM equipments e WHERE NOT EXISTS (SELECT 1 FROM inspections i WHERE i.equipment_id=e.id)') === '3', '未点検')
  check(sql("SELECT count(*) FROM utility_records WHERE amount_yen=0 AND billing_ym='2025-05'") === '8', '実測 0')
  check(sql("SELECT count(*) FROM utility_records WHERE billing_ym='2025-06'") === '0', '欠測')
  const host = await app.serve()
  const actor = client()
  const login = 'demo-staff'
  const password = randomBytes(18).toString('hex')
  const token = app.php('bin/console.php', 'activate', login)
  for (const page of ['activate', 'login']) {
    const csrf = hidden((await actor(host, page)).body, 'csrf')
    const response = await actor(host, page, { login, password, csrf, ...(page === 'activate' && { token }) })
    check(response.status === 303, page)
  }
  for (const [page, label] of [
    ['parks&department_id=1&q=みどり', 'P-0002'],
    ['facilities&department_id=1', '星見第1公民館'],
    ['inspection-history&department_id=1&id=1', '手すりのぐらつき'],
    ['repairs&domain=park', '舗装のひび割れ'],
    ['work-history&department_id=1&id=1&year=2025', '園路の落ち葉清掃'],
    ['utility-summary&domain=park&department_id=1&year=2025', 'data-ym="2025-08" data-metric="amount_yen">81,000<'],
  ]) {
    const response = await actor(host, page)
    check(response.status === 200 && response.body.includes(label), page)
  }
  const maintenance = 'maintenance&domain=park&department_id=1&year=2026&facility_id=1'
  for (const [day, provider, frequency, excluded] of [
    ['2026-03-31', '青空市公園班', '月1回', '月2回'],
    ['2026-04-01', '青空造園（架空）', '月2回', '月1回'],
  ]) {
    const { status, body } = await actor(host, `${maintenance}&on=${day}`)
    check(status === 200 && body.includes('園路の除草') && body.includes(provider)
      && body.includes(frequency) && !body.includes(excluded), `${day} の担当先と除草頻度`)
    check(['1,000,000', '400,000', '600,000'].every(amount => body.includes(amount)), `${day} の照会でも年度額を維持`)
  }
  const contract = await actor(host, `${maintenance}&selected=1`)
  check(contract.status === 200 && contract.body.includes('2026-08-31') && contract.body.includes('400,000'),
    '除草の契約明細に支払日と支払額を表示')
  const project = await actor(host, 'projects&domain=park&department_id=1&year=2026&facility_id=1&selected=2')
  check(project.status === 200 && ['K-2026-001', '未完了', '工事完了を登録', '2026-05-29', '300,000', '120,000', '180,000']
    .every(text => project.body.includes(text)), '未完了の工事に発注額と部分払い、未払額を表示')
  const findings = project.body.match(/<p>点検指摘 #[^<]+<\/p>/g) ?? []
  check(findings.length === 2 && ['手すりのぐらつき', '踏み板の亀裂'].every(text => findings.some(row => row.includes(text))),
    'すべり台2台の点検指摘を同じ工事に表示')
  check(sql(`SELECT count(DISTINCT i.equipment_id) FROM work_order_inspections w
    JOIN inspections i ON i.id=w.inspection_id JOIN work_order_equipment e
    ON e.work_order_id=w.work_order_id AND e.equipment_id=i.equipment_id
    JOIN work_orders o ON o.id=w.work_order_id WHERE o.management_no='K-2026-001' AND i.facility_id=1`) === '2',
    '工事の対象設備と点検指摘が2台とも一致')
  const forecastScope = { domain: 'park', department_id: '1', year: '2026' }
  for (const [item, name, amounts, page, selected] of [
    ['repair', '修繕費', ['1,120,000', '120,000', '1,000,000', '180,000', '820,000', '200,000', '620,000'], 'projects', '2'],
    [sql("SELECT item_code FROM budget_items WHERE fiscal_year=2026 AND name='除草委託費'"), '除草委託費',
      ['1,250,000', '400,000', '850,000', '600,000', '250,000'], 'maintenance', '1'],
  ]) {
    const { status, body } = await actor(host, `budget&domain=park&department_id=1&year=2026&item=${item}&target=0`)
    const detail = body.split('id="budget-actuals"')[1] ?? ''
    const displayed = new Set(body.match(/\d{1,3}(?:,\d{3})+/g))
    check(status === 200 && amounts.every(amount => displayed.has(amount)) && detail.includes(name),
      `${name}の予算・実績・発注考慮残・執行見込残`)
    const source = await actor(host, destination(detail, page, { ...forecastScope, selected }))
    check(source.status === 200 && source.body.includes(item === 'repair' ? 'K-2026-001' : '園路の除草'),
      `${name}の支払元を確認`)
    if (item === 'repair') {
      const plan = await actor(host, destination(detail, 'projects', { ...forecastScope, selected: '3' }))
      check(plan.status === 200 && ['園路の舗装補修', 'K-2026-002', '200,000'].every(text => plan.body.includes(text)),
        '修繕費の見込から未発注の舗装補修を確認')
    }
  }
  const budget = await actor(host, 'budget&domain=park&department_id=1&year=2025')
  const row = item => budget.body.split(`data-budget-row="${item}:0"`)[1]?.split('</tr>')[0] ?? ''
  check(budget.status === 200 && budget.body.includes('夏季の追加配分') && row('electricity').includes('220,000')
    && row('electricity').includes('注意'), '電気料金の補正と注意')
  check(row('water').includes('超過') && row('repair').includes('未設定'), '水道のゼロ円超過と修繕の未設定を区別')
  const comparisonPage = 'budget&domain=park&department_id=1&year=2025&compare=1'
  const comparison = await actor(host, comparisonPage)
  const electricity = comparison.body.split('data-comparison="electricity:0"')[1]?.split('</tbody>')[0] ?? ''
  const [current, prior, difference] = electricity.split('</tr>')
  check(comparison.status === 200 && /220,000.*168,930.*51,070/s.test(current)
    && /180,000.*116,100.*63,900/s.test(prior) && /40,000.*52,830.*-12,830/s.test(difference),
    '電気料金の補正後予算と実績が増え、実績残は前年より減る')
  async function comparisonCsv(body) {
    const form = body.match(/<form\b[^>]*id="budget-export"[^>]*>.*?<\/form>/s)?.[0]
    const action = form?.match(/action="\/\?page=([^"]+)"/)?.[1]
    assert.ok(action && form.includes('method="post"'), '年度比較の CSV 出力フォーム')
    const fields = new URLSearchParams()
    for (const [, name, value] of form.matchAll(/<input\b[^>]*name="([^"]+)"[^>]*value="([^"]*)"/g)) {
      fields.append(name, value)
    }
    const csv = await actor(host, action.replaceAll('&amp;', '&'), fields)
    check(csv.status === 200 && csv.rawCsv && csv.body.endsWith('\r\n'), '年度比較の CSV を取得')
    return JSON.parse(app.php('-r', `
      $file=fopen("php://memory","w+");
      fwrite($file,$argv[1]);
      rewind($file);
      $header=fgetcsv($file,escape:"");
      $rows=[];
      while ($row=fgetcsv($file,escape:"")) $rows[]=array_combine($header,$row);
      echo json_encode($rows,JSON_THROW_ON_ERROR);
    `, '--', csv.body))
  }
  const rows = await comparisonCsv(comparison.body)
  const power = rows.find(entry => entry.費目コード === 'electricity' && entry.対象ID === '0')
  check(power?.年度 === '2025' && power.前年度 === '2024' && power.警告 === '注意'
    && power['実績残（円）'] === '51070' && power['前年度実績残（円）'] === '63900'
    && power['実績残差（円）'] === '-12830', '比較表と CSV で電気料金の両年度の実績残と前年差が一致')
  check(rows.some(entry => entry.費目コード === 'water' && entry['予算額（円）'] === '0' && entry.警告 === '超過')
    && rows.some(entry => entry.費目コード === 'repair' && entry['予算額（円）'] === '' && entry.状態.includes('未設定')),
    '比較 CSV で水道の 0 円予算と修繕の未設定を区別')
  const watch = await actor(host, comparisonPage + '&alert=watch')
  assert.deepEqual([...watch.body.matchAll(/data-comparison="([^"]+)"/g)].map(match => match[1]), ['electricity:0'])
  assert.deepEqual(await comparisonCsv(watch.body), [power], '注意に絞ると比較表と CSV は電気料金だけ')
  const priorActual = await actor(host, destination(electricity, 'budget', {
    domain: 'park', department_id: '1', year: '2025', compare: '1', item: 'electricity', target: '0', prior: '1',
  }, '#budget-actuals'))
  check(priorActual.status === 200 && priorActual.body.includes('対象明細 36件'), '前年度の電気料金は全公園の12か月分')
  const dashboard = 'dashboard&domain=park&department_id=1&year=2025&id=1&q=みどり&layout=10-42&dash_type=water&dash_metric=usage_amount'
  const overview = await actor(host, dashboard)
  check(overview.status === 200 && overview.body.includes('予算超過') && overview.body.includes('光熱費予算の注意')
    && overview.body.includes('遊具の未点検') && overview.body.includes('要修繕'), '所管全体の予算と年度内の未点検・最新の判定')
  function destination(body, page, filters = {}, anchor = '') {
    for (const [, href] of body.matchAll(/href="(\/\?[^"]+)"/g)) {
      const url = new URL(href.replaceAll('&amp;', '&'), host)
      if (url.searchParams.get('page') === page && (!anchor || url.hash === anchor)
          && Object.entries(filters).every(([key, value]) => url.searchParams.get(key) === value)) {
        return url.search.slice('?page='.length)
      }
    }
    assert.fail(`遷移先なし：${page} ${anchor}`)
  }
  const scope = { year: '2025', domain: 'park', department_id: '1', id: '1', q: 'みどり', layout: '10-42' }
  const over = await actor(host, destination(overview.body, 'budget', { ...scope, alert: 'over' }))
  check(over.status === 200 && over.body.includes('data-budget-row="water:0"')
    && !over.body.includes('data-budget-row="electricity:0"'), '超過と注意を混ぜない')
  const actual = await actor(host, destination(over.body, 'budget', { ...scope, item: 'water', target: '0', alert: 'over' }, '#budget-actuals'))
  check(actual.status === 200 && actual.body.includes('対象明細 33件') && actual.body.includes('契約ID'), '水道の年度明細は未入力月を除く')
  const june = await actor(host, destination(overview.body, 'utility-summary', { ...scope, utility_type: 'water', month: '6' }, '#details'))
  check(june.status === 200 && june.body.includes('2025年6月・明細未入力 3件')
    && !june.body.split('id="details"')[1].includes('2024-06'), '未入力だけを当年から抽出')
  check(overview.body.includes('66.7%（6 / 9）'), '点検率と実数の分母・分子を併記')
  check(overview.body.includes('延べ1,440分') && overview.body.includes('-84,465'), '延べ時間と予算超過の符号付き残額を3桁区切りで表示')
  check(/最近の修繕（\d{4}-\d{2}-\d{2} ～ \d{4}-\d{2}-\d{2}）/.test(overview.body), '修繕期間は年を区切らず開始日と終了日を表示')
  const returnTo = destination(june.body, 'dashboard', { ...scope, dash_type: 'water', dash_metric: 'usage_amount' }, '#energy')
  check((await actor(host, returnTo)).body.includes('data-type="water" data-metric="usage_amount"'), '台帳と比較条件を復元')
  for (const target of ['inspection-coverage', 'work-summary', 'repairs']) {
    const route = destination(overview.body, target, target === 'work-summary' ? { year: '2025' }
      : target === 'repairs' ? { recent: 'summary' } : { group: 'play', show: 'missing', from: '2025-04-01', to: '2026-03-31' })
    check((await actor(host, route)).status === 200, `同じ範囲の業務集計へ：${target}`)
  }
  const facilities = await actor(host, 'dashboard&domain=facility&department_id=1&year=2025')
  check(facilities.status === 200 && facilities.body.includes('光熱費の推移')
    && !/遊具の未点検|予算の執行状況|年度の作業日誌/.test(facilities.body), '施設で公園専用集計と停止中の予算を非表示')
  check((await actor(host, 'dashboard&domain=park&department_id=999')).status === 404, '所管外の集計を拒否')
  sql("UPDATE utility_records SET amount_yen=0 WHERE utility_type='water' AND billing_ym BETWEEN '2025-04' AND '2026-03'")
  const corrected = await actor(host, returnTo)
  check(corrected.status === 200 && !corrected.body.includes('予算超過') && corrected.body.includes('光熱費予算の注意'),
    '訂正後は水道だけ超過が解消し、電気の注意を保つ')
  sql("INSERT INTO feature_limits VALUES ('park','utility',1), ('park','budget',1)")
  const limited = await actor(host, dashboard)
  check(limited.status === 200 && !/光熱費の推移|予算の執行状況|明細未入力|光熱費予算の注意/.test(limited.body), '停止中は集計と警告を出さない')
  sql("UPDATE memberships SET active=0 WHERE user_id=(SELECT id FROM users WHERE login='demo-staff')")
  const expired = await actor(host, dashboard)
  check(expired.status === 404 && !expired.body.includes('要修繕'), '復帰時に権限が失効した所管の情報を出さない')
  check((await actor(host, 'staff-accounts')).status === 403, '台帳担当者には職員管理を許可しない')
  const admin = client()
  const credentials = { login: 'demo-admin', password: randomBytes(18).toString('hex') }
  const initial = app.php('bin/console.php', 'activate', credentials.login)
  for (const page of ['activate', 'login']) {
    const csrf = hidden((await admin(host, page)).body, 'csrf')
    assert.equal((await admin(host, page, { ...credentials, csrf, ...(page === 'activate' && { token: initial }) })).status, 303)
  }
  const stopped = await admin(host, 'staff-accounts&q=demo-inactive')
  check(stopped.status === 200 && stopped.body.includes('停止中') && !stopped.body.includes('demo-staff'), '職員管理で停止中の職員を絞り込む')
  const id = sql("SELECT id FROM users WHERE login='demo-inactive'")
  const detail = await admin(host, `staff-accounts&user_id=${id}`)
  check(detail.status === 200 && detail.body.includes('再有効化') && !detail.body.includes('初回設定用の再発行'), '停止中は再有効化前に初回情報を発行できない')
  console.log(`demo: ${checks} 件検証`)
} finally {
  await app.dispose()
}
