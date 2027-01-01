import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 5)
const { sql, actors: [{ request }, { request: other }, { request: viewer }] } = app
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}

function decodeHtml(value) {
  return value.replaceAll('&amp;', '&').replaceAll('&quot;', '"').replaceAll('&#039;', "'")
}

function hrefById(body, id) {
  const match = body.match(new RegExp(`<a[^>]*id="${id}"[^>]*href="([^"]+)"|<a[^>]*href="([^"]+)"[^>]*id="${id}"`))
  return match ? decodeHtml(match[1] ?? match[2]) : null
}

function pageQuery(url) {
  const parsed = new URL(url, 'http://127.0.0.1')
  const page = parsed.searchParams.get('page')
  parsed.searchParams.delete('page')
  const rest = parsed.searchParams.toString()
  return page + (rest ? '&' + rest : '')
}

function seed() {
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql('UPDATE users SET is_admin=1 WHERE id=2')
  sql("INSERT INTO memberships(user_id,department_id,active) VALUES (2,2,1)")
  sql("INSERT INTO user_department_roles(user_id,domain,department_id,role) VALUES (1,'facility',1,'staff'),(2,'park',2,'staff')")
  sql("UPDATE facilities SET department_id=2,name='別課専用公園' WHERE id=5")
  sql(`INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',3,'fixture'),
    ('park',3,'2026-01-01','setup',3,'fixture'),('facility',1,'2026-01-01','setup',3,'fixture')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name,department_id,semantic_role) VALUES
    ('common','common.cut','work_type','草刈り',NULL,NULL),
    ('common','dept.clean','work_type','公園課清掃',1,NULL),
    ('common','dept.other','work_type','別課清掃',2,NULL),
    ('park','park.etype.playground','equipment_type','器具',NULL,'playground_target'),
    ('park','park.itype.daily','inspection_type','日常点検',NULL,NULL)`)
  sql(`INSERT INTO persons(id,name,kind,can_work,can_inspect) VALUES
    (11,'作業員A','internal',1,1),(12,'作業員B','external',1,0),(13,'別課作業員','internal',1,0)`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'すべり台1',4,1,'new',1,'2025-01-01')`)
  sql("UPDATE work_batch_grants SET allowed=1 WHERE (user_id=1 AND department_id=1) OR (user_id=2 AND department_id=2)")
  sql("UPDATE work_correction_grants SET allowed=1,facility_id=1,fiscal_year=2025 WHERE user_id=1 AND department_id=1")
}

async function saveWork(actor, departmentId, parkId, workOn, workers, items, extra = {}) {
  const query = `work-log&department_id=${departmentId}&id=${parkId}${extra.log_id ? '&log_id=' + extra.log_id : ''}`
  const form = await actor(query)
  check(form.status === 200, '日誌入力画面を開く ' + query)
  const payload = {
    department_id: String(departmentId), id: String(parkId), csrf: hidden(form.body, 'csrf'), key: hidden(form.body, 'key'),
    work_on: workOn, workers: JSON.stringify(workers), rows: JSON.stringify(items),
    mode: extra.mode ?? (extra.log_id ? 'edit' : 'create'), reason: extra.reason ?? '',
    log_id: extra.log_id ?? '', version: extra.version ?? '',
  }
  const pre = await actor('work-log', { ...payload, action: 'preview' })
  const saved = await actor('work-log', { ...payload, action: 'save' })
  check(pre.status === 200 && saved.status === 200, '日誌登録/更新 ' + workOn)
}

async function readCsv(actor, csrf, kind, extra = {}) {
  const res = await actor('work-history', { csrf, department_id: '1', summary: '', csv: kind, ...extra })
  check(res.status === 200 && res.body.endsWith('\r\n'), kind + ' CSV 出力')
  return JSON.parse(app.php('-r', `
    $file=fopen("php://memory","w+");
    fwrite($file,$argv[1]);
    rewind($file);
    $header=fgetcsv($file,escape:"");
    $rows=[];
    while ($row=fgetcsv($file,escape:"")) $rows[]=array_combine($header,$row);
    echo json_encode($rows,JSON_THROW_ON_ERROR);
  `, '--', res.body))
}

async function verifyConsistent(filters, jobs, minutes, missing, actor = request) {
  const qs = new URLSearchParams({ department_id: '1', ...filters }).toString()
  const summary = await actor('work-summary&' + qs)
  const labels = [`作業${jobs}件`, `延べ${minutes}分`, `時間未入力${missing}件`]
  check(summary.status === 200 && labels.every(l => summary.body.includes(l)), '集計画面一致 ' + labels.join('・'))
  const detailHref = hrefById(summary.body, 'open-detail')
  check(Boolean(detailHref), '明細へのリンクあり')
  const detail = await actor(pageQuery(detailHref))
  check(detail.status === 200 && labels.every(l => detail.body.includes(l)), '明細画面一致 ' + labels.join('・'))
  const backHref = hrefById(detail.body, 'back')
  check(Boolean(backHref), '集計画面への戻りリンクあり')
  const returned = await actor(pageQuery(backHref))
  check(returned.status === 200 && labels.every(l => returned.body.includes(l)), '戻った集計画面一致 ' + labels.join('・'))
  const backUrl = new URL(backHref, 'http://127.0.0.1')
  for (const [k, v] of Object.entries(filters)) {
    check(backUrl.searchParams.get(k) === v, `戻り先条件維持 ${k}=${v}`)
  }
  if (actor === request && jobs > 0) {
    const csrf = hidden(detail.body, 'csrf')
    const detailCsv = await readCsv(actor, csrf, 'detail', filters)
    const sumCsv = await readCsv(actor, csrf, 'summary', filters)
    const csvMinutes = detailCsv.reduce((acc, r) => acc + (r['延べ時間（人・分）'] === '' ? 0 : Number(r['延べ時間（人・分）'])), 0)
    const csvMissing = detailCsv.filter(r => r['一人当たり分数'] === '').length
    check(detailCsv.length === jobs && csvMinutes === minutes && csvMissing === missing, '明細CSV一致 ' + labels.join('・'))
    const sumJobs = sumCsv.reduce((acc, r) => acc + Number(r['作業件数']), 0)
    const sumMinutes = sumCsv.reduce((acc, r) => acc + Number(r['延べ時間（人・分）']), 0)
    const sumMissing = sumCsv.reduce((acc, r) => acc + Number(r['時間未入力件数']), 0)
    check(sumJobs === jobs && sumMinutes === minutes && sumMissing === missing, '集計CSV一致 ' + labels.join('・'))
  }
  return { summary, detail, backHref }
}

try {
  seed()
  // 点検率・未点検一覧と作業日誌集計の両入口が公園台帳メニューに出る
  const ledger = await request('parks&department_id=1&q=公園&status=active')
  check(ledger.status === 200 && ledger.body.includes('inspection-coverage') && ledger.body.includes('work-summary'),
    '公園台帳メニューに点検率と作業日誌集計の両入口を表示')
  const facilityLedger = await request('facilities&department_id=1')
  check(facilityLedger.status === 200 && !facilityLedger.body.includes('work-summary'),
    '施設台帳には公園の作業日誌集計入口を表示しない')
  // #68 点検率画面の維持確認
  const coverage = await request('inspection-coverage&department_id=1')
  check(coverage.status === 200 && coverage.body.includes('所管の点検率と未点検一覧'), '点検率・未点検一覧を維持')

  // 公園台帳の条件を引き継いで集計画面を開き、台帳へ戻る
  const fromLedger = await request('work-summary&department_id=1&q=公園&back_status=active&layout=11-40')
  const backLedger = hrefById(fromLedger.body, 'back-ledger')
  check(fromLedger.status === 200 && backLedger
    && backLedger.includes('page=parks') && backLedger.includes('q=%E5%85%AC%E5%9C%92')
    && backLedger.includes('status=active') && backLedger.includes('layout=11-40'),
  '公園台帳への復帰条件を保持')

  // 架空の作業員 2 人で同日(2026-03-31)の 3 公園に各 30 分を登録 → 3件・延べ180分
  const threeParks = ['1', '2', '3'].map(facility_id => ({
    facility_id, equipment_id: '', work_type_id: '1', duration_minutes: '30', content: '春季草刈り', status: 'done',
  }))
  const longContent = '草刈りと清掃'.repeat(16) + '作業記録'
  threeParks[0].content = longContent
  await saveWork(request, 1, 1, '2026-03-31', ['11', '12'], threeParks)
  // 対象期間外(2026-04-01, 2026年度)に別種別の作業を登録
  await saveWork(request, 1, 1, '2026-04-01', ['11'], [{
    facility_id: '1', equipment_id: '', work_type_id: '2', duration_minutes: '45', content: '翌年度清掃', status: 'done',
  }])
  // 他所管(部署2)にも作業を登録
  await saveWork(other, 2, 5, '2026-03-31', ['13'], [{
    facility_id: '5', equipment_id: '', work_type_id: '3', duration_minutes: '1090', content: '他所管の作業', status: 'done',
  }])

  // 2025年度で集計 → 3件・延べ180分・時間未入力0件（期間外・他所管が混ざらない）
  const initial = await verifyConsistent({ year: '2025' }, 3, 180, 0)
  check(!initial.summary.body.includes('別課専用公園') && !initial.summary.body.includes('別課清掃')
    && !initial.summary.body.includes('別課作業員'), '他所管の名称が集計画面に混ざらない')

  // 作業種別ごとの明細リンクから遷移し、戻ると元の条件(work_type_id未指定)を維持
  const groupMatch = initial.summary.body.match(/href="([^"]*page=work-history[^"]*work_type_id=1[^"]*)"/)
  check(Boolean(groupMatch), '作業種別ごとの明細リンクあり')
  const groupDetail = await request(pageQuery(decodeHtml(groupMatch[1])))
  const groupBack = hrefById(groupDetail.body, 'back')
  const groupBackUrl = new URL(groupBack, 'http://127.0.0.1')
  check(groupDetail.status === 200 && groupBackUrl.searchParams.get('year') === '2025'
    && !groupBackUrl.searchParams.has('work_type_id'),
  '種別明細から戻っても元の集計条件が変わらない')

  // IIS の既定のクエリ長で、集計 → 明細 → 訂正 → 明細 → 集計を往復する。
  const ledgerTerm = '公園'.repeat(50)
  const combined = new URLSearchParams({ department_id: '1', q: ledgerTerm, content: longContent,
    back_status: 'active', back_group: 'area', back_show: 'favorite', back_daily: '1', layout: '11-0',
    year: '2025', from: '2026-03-01', to: '2026-03-31', facility_id: '1', work_type_id: '1', person_id: '11', status: 'done' })
  const searched = await request('work-summary&' + combined)
  const historyHref = hrefById(searched.body, 'open-detail')
  const historyPage = await request(pageQuery(historyHref))
  const entry = decodeHtml(historyPage.body.match(/href="([^"]*page=work-log[^"]*log_id=1[^"]*)"/)[1])
  const editPage = await request(pageQuery(entry))
  const returnHref = hrefById(editPage.body, 'return')
  const restored = await request(pageQuery(returnHref))
  const summaryHref = hrefById(restored.body, 'back')
  for (const href of [historyHref, entry, returnHref, summaryHref]) {
    const url = new URL(href, 'http://127.0.0.1')
    check(url.search.length - 1 <= 2048, '作業内容100文字でもクエリ長が上限以内')
  }
  for (const result of [historyPage, restored]) {
    check(result.body.includes(`id="content" value="${longContent}"`) && result.body.includes('作業1件'), '明細で元の検索条件と件数を保持')
  }
  check(new URL(summaryHref, 'http://127.0.0.1').searchParams.get('content') === longContent, '集計の作業内容を保持')
  check((await request('work-history&department_id=1&summary=content64%3D%21')).status === 422, '不正な集計復帰条件を拒否')
  check((await request('work-log&department_id=1&id=1&history=content64%3D%21')).status === 422, '不正な明細復帰条件を拒否')
  const returnedSummary = await request(pageQuery(summaryHref))
  check(returnedSummary.body.includes('作業1件'), '元の集計に戻って1件')
  check(new URL(hrefById(returnedSummary.body, 'back-ledger'), 'http://127.0.0.1').searchParams.get('q') === ledgerTerm,
    '台帳の検索語も100文字のまま保持')

  // 1件を時間未入力に訂正 → 3件・120分・時間未入力1件（旧版を含めない）
  await saveWork(request, 1, 1, '2026-03-31', ['11', '12'], [{
    facility_id: '1', equipment_id: '', work_type_id: '1', duration_minutes: '', content: '春季草刈り', status: 'done',
  }], { log_id: '1', version: '1', reason: '時間未計測のため訂正' })
  await verifyConsistent({ year: '2025' }, 3, 120, 1)

  // 作業員1人(ID 11)で絞ると 3件・延べ60分・時間未入力1件
  await verifyConsistent({ year: '2025', person_id: '11' }, 3, 60, 1)

  // 閲覧者も集計・明細・戻りを同じ条件で照合できる（CSVは403）
  const viewerView = await verifyConsistent({ from: '2026-03-01', to: '2026-03-31', person_id: '11' }, 3, 60, 1, viewer)
  const viewerCsrf = hidden(viewerView.detail.body, 'csrf')
  check((await viewer('work-history', { csrf: viewerCsrf, department_id: '1', summary: '', csv: 'detail' })).status === 403,
    '集計経由の明細でも閲覧者のCSV出力を拒否')

  // 訂正画面(work-log)へ進んでも集計経由の履歴に戻れる
  const correctLink = initial.detail.body.match(/href="([^"]*page=work-log[^"]*log_id=1[^"]*)"/)
  check(Boolean(correctLink), '集計経由の明細から訂正リンクあり')
  const correctPage = await request(pageQuery(decodeHtml(correctLink[1])))
  const correctBack = hrefById(correctPage.body, 'return')
  check(correctPage.status === 200 && correctBack && correctBack.includes('page=work-history') && correctBack.includes('summary='),
    '訂正画面から集計経由の履歴に戻るリンクを維持')

  // 1件を取消 → 取消済みを含めない（2件・120分・未入力0件、作業員1人で60分）
  await saveWork(request, 1, 1, '2026-03-31', ['11', '12'], [{
    facility_id: '1', equipment_id: '', work_type_id: '1', duration_minutes: '', content: '春季草刈り', status: 'done',
  }], { log_id: '1', version: '2', mode: 'cancel', reason: '重複のため取消' })
  await verifyConsistent({ year: '2025' }, 2, 120, 0)
  await verifyConsistent({ year: '2025', person_id: '11' }, 2, 60, 0)

  // 該当なしの区別
  const empty = await verifyConsistent({ year: '2024' }, 0, 0, 0)
  check(empty.summary.body.includes('条件に合う有効な日誌はありません。') && !empty.summary.body.includes('作業種別ごとの集計'),
    '該当なしを明確に区別')

  // 入力検証・不正パラメータ・オープンリダイレクト防止
  check((await request('work-summary&department_id=1&from=2026-04-01&to=2026-03-31')).status === 422, '逆転した期間を422')
  check((await request('work-summary&department_id=1&year=9999')).status === 422, '不正な年度を422')
  check((await request('work-summary&department_id=1&unknown=1')).status === 422, '未知のパラメータを422')
  const tampered = await request('work-history&department_id=1&summary=year%3D2025%26evil%3Dhttps%3A%2F%2Fexample.com')
  const tamperedBack = hrefById(tampered.body, 'back')
  check(tampered.status === 200 && tamperedBack && tamperedBack.startsWith('/?page=work-summary&')
    && tamperedBack.includes('year=2025') && !tamperedBack.includes('evil') && !tamperedBack.includes('example.com'),
  '戻り先パラメータから不正キーと外部URLを除外')

  // 直接アクセス拒否（別部署・他所管ID）
  for (const query of [
    'work-summary&department_id=2',
    'work-summary&department_id=1&id=5',
    'work-summary&department_id=1&facility_id=5',
    'work-summary&department_id=1&work_type_id=3',
    'work-summary&department_id=1&person_id=13',
  ]) {
    const denied = await request(query)
    check(denied.status === 404 && !denied.body.includes('別課'), '権限外の直接アクセスを404で拒否 ' + query)
  }

  // 複数部署の兼務時は部署切替が表示され、所管ごとに分離される
  sql("INSERT OR IGNORE INTO memberships(user_id,department_id,active) VALUES (1,2,1)")
  sql("INSERT INTO user_department_roles(user_id,domain,department_id,role) VALUES (1,'park',2,'viewer')")
  const multi = await request('work-summary&department_id=2&year=2025')
  check(multi.status === 200 && multi.body.includes('部署を切り替え') && multi.body.includes('作業1件')
    && multi.body.includes('延べ1,090分') && multi.body.includes('<td>1,090</td>') && !multi.body.includes('草刈り'),
  '兼務部署の切替と部署別集計の分離')
  sql("DELETE FROM user_department_roles WHERE user_id=1 AND domain='park' AND department_id=2")

  // 所管変更後の再表示で権限外の作業を除外
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  await verifyConsistent({ year: '2025' }, 1, 60, 0)
  check((await request('work-summary&department_id=1&facility_id=2')).status === 404
    && (await request('work-summary&department_id=1&id=2')).status === 404, '移管済み公園の直接指定を拒否')
  sql('UPDATE facilities SET department_id=1 WHERE id=2')

  // 資格失効後の再表示・直接アクセス拒否
  sql("DELETE FROM user_department_roles WHERE user_id=3 AND domain='park' AND department_id=1")
  for (const query of ['work-summary&department_id=1&year=2025', 'work-history&department_id=1&summary=year%3D2025']) {
    const revoked = await viewer(query)
    check(revoked.status === 404 && !revoked.body.includes('草刈り') && !revoked.body.includes('作業1件'),
      '資格失効後の直接アクセス拒否 ' + query)
  }

  // 公園詳細の起点と絞り込み先が違っても、種別の切替で両者を混同しない。
  await saveWork(request, 1, 1, '2026-03-31', ['11'], [
    { ...threeParks[1], duration_minutes: '15' },
    { ...threeParks[1], duration_minutes: '' },
    { ...threeParks[1], work_type_id: '2', duration_minutes: '5' },
  ])
  const individual = await request('work-history&department_id=1&id=1&year=2025&facility_id=2')
  const narrowed = await request(pageQuery(hrefById(individual.body, 'work-type-1')))
  check(narrowed.body.includes('作業3件') && narrowed.body.includes('延べ75分') && narrowed.body.includes('時間未入力1件')
    && new URL(hrefById(narrowed.body, 'back'), 'http://127.0.0.1').searchParams.get('id') === '1',
  '個別履歴からの種別明細は検索先の公園だけを集計し、元の公園へ戻れる')
  const applied = Object.fromEntries([...narrowed.body.match(/<form[^>]*id="work-export"[^>]*>([\s\S]*?)<\/form>/)[1]
    .matchAll(/name="([^"]+)" value="([^"]*)"/g)].map(m => [m[1], decodeHtml(m[2])]))
  check(applied.id === '1' && applied.facility_id === '2' && applied.year === '2025' && applied.work_type_id === '1',
    'CSVの出力条件も種別明細と一致')

  // 日誌機能停止後の入口非表示・直接アクセス拒否
  sql("INSERT INTO feature_limits VALUES ('park','work_log',1)")
  const stoppedLedger = await request('parks&department_id=1')
  check(stoppedLedger.status === 200 && !stoppedLedger.body.includes('work-summary') && stoppedLedger.body.includes('inspection-coverage'),
    '日誌停止後は集計入口を非表示にし点検率は維持')
  for (const query of ['work-summary&department_id=1', 'work-history&department_id=1&summary=']) {
    const stopped = await request(query)
    check(stopped.status === 404 && !stopped.body.includes('草刈り'), '日誌停止後の直接アクセス拒否 ' + query)
  }

  console.log(`work-summary: ${checks} 件検証`)
} finally {
  await app.dispose()
}
