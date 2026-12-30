import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 3)
const { sql, actors: [{ request }, { request: viewer }] } = app
const page = params => `utility-summary&${new URLSearchParams({ domain: 'park', department_id: '1', year: '2025', ...params })}`
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
async function summary(params, actor = viewer) {
  const response = await actor(page(params))
  assert.equal(response.status, 200, response.body)
  return response.body
}
function link(body, params, hash) {
  for (const [, href] of body.matchAll(/href="([^"]+)"/g)) {
    const url = new URL(href.replaceAll('&amp;', '&'), 'http://localhost')
    if ((!hash || url.hash === hash) && Object.entries(params).every(([k, v]) => url.searchParams.get(k) === v)) {
      url.searchParams.delete('page')
      return `${params.page}&${url.searchParams}`
    }
  }
  assert.fail(`リンクなし: ${JSON.stringify(params)}`)
}
// 桁区切りは許容するが、丸めや指数表記、欠測のゼロ表示は許容しない。
function values(body, period, yen, usage) {
  for (const [metric, expected] of Object.entries({ amount_yen: yen, usage_amount: usage })) {
    const date = period.includes('-') ? 'ym' : 'year'
    const cell = new RegExp(`<([\\w-]+)\\b(?=[^>]*\\sdata-${date}="${period}")(?=[^>]*\\sdata-metric="${metric}")[^>]*>([\\s\\S]*?)<\\/\\1>`)
    const match = body.match(cell)
    assert.ok(match, `${period} ${metric} がない`)
    const text = match[2].replace(/<[^>]+>/g, '').replaceAll(',', '').trim()
    if (expected === null) assert.doesNotMatch(text, /\d/, `${period} ${metric} は欠測`)
    else assert.equal(text, expected, `${period} ${metric}`)
  }
  checks++
}
async function denied(params, actor = viewer) {
  const result = await actor(page({ month: '4', ...params }))
  check(result.status === 404 && !/data-metric=|旧広場|新広場|別課専用|会館専用|管理組合|別課契約|会館契約/.test(result.body),
    `範囲外の候補・集計・明細を返さない: ${JSON.stringify(params)}`)
}
try {
  sql(`INSERT INTO template_applications VALUES ('park',1,'2024-01-01','setup',1,'fixture'),
    ('facility',1,'2024-01-01','setup',1,'fixture')`)
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=2")
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff')")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql('UPDATE facilities SET department_id=2 WHERE id=3')
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'会館','会館',1,'2024-01-01')`)
  sql(`INSERT INTO master_items(id,domain,template_key,category,name) VALUES
    (11,'park','park.local.a','facility_type','現行名称'),(12,'park','park.local.b','facility_type','別の広場'),
    (13,'park','park.local.c','facility_type','別課専用'),(14,'facility','facility.local.d','facility_type','会館専用')`)
  sql("DELETE FROM repair_facility_history WHERE facility_id=2")
  sql(`INSERT INTO repair_facility_history VALUES (2,'2024-01-01','旧公園二',1,'公園課',12,'別の広場')`)
  sql(`INSERT INTO utility_contracts(id,facility_id,utility_type,manager,effective_from,effective_to,created_by,created_at) VALUES
    (1,1,'electricity','前年限定','2024-04-01','2025-04-01',1,'fixture'),
    (2,1,'electricity','管理組合<東>','2025-04-01','2026-05-01',1,'fixture'),
    (3,1,'electricity','管理組合西','2025-04-01','2025-05-01',1,'fixture'),
    (4,2,'electricity','第二公園','2025-04-01','2025-06-01',1,'fixture'),
    (5,1,'water','水道専用','2025-04-01','2025-05-01',1,'fixture'),
    (6,3,'electricity','別課契約','2025-04-01','2025-05-01',1,'fixture'),
    (7,4,'electricity','会館契約','2025-04-01','2025-05-01',1,'fixture')`)
  sql(`WITH dates(id,d) AS (VALUES (1,'2024-04-01'),(1,'2025-03-31'),(2,'2025-04-01'),(2,'2025-05-01'),
    (2,'2025-06-01'),(2,'2025-07-01'),(2,'2025-08-01'),(2,'2026-03-31'),(2,'2026-04-01'),
    (3,'2025-04-02'),(4,'2025-04-03'),(4,'2025-05-03'),(5,'2025-04-04'),(6,'2025-04-05'),(7,'2025-04-06'))
    INSERT INTO utility_readings SELECT id,substr(d,1,7),d,1,1,'fixture' FROM dates`)
  // 同名の別 ID と、改名前後の同一 ID を混在させる。取消のみの検針日は未入力に戻る。
  sql(`WITH rows(id,ym,state,usage,yen,type,label,source,status) AS (VALUES
    (1,'2024-04','measured','1.25',25,11,'旧広場','historical','active'),
    (1,'2025-03','measured','2',30,11,'旧広場','historical','active'),
    (2,'2025-04','measured','0.99999999999999999999',9223372036854775807,11,'新広場','historical','active'),
    (3,'2025-04','measured','0.00000000000000000002',1,11,'新広場','historical','active'),
    (4,'2025-04','measured','3.500',7,12,'旧広場','historical','active'),
    (4,'2025-05','measured','99',999,12,'取消種別','historical','void'),
    (2,'2025-05','unknown',NULL,80,NULL,NULL,'unknown','active'),
    (2,'2025-06','measured','0.25',NULL,NULL,NULL,'historical','active'),
    (2,'2025-07','no_bill',NULL,NULL,11,'新広場','historical','active'),
    (2,'2025-08','measured','0',0,11,'新広場','historical','active'),
    (2,'2026-03','measured','1',10,NULL,'原資料種別','confirmed','active'),
    (2,'2026-04','measured','44',440,11,'翌年度種別','historical','active'),
    (5,'2025-04','measured','7.25',53,11,'水道種別','historical','active'),
    (6,'2025-04','measured','8',61,13,'別課専用','historical','active'),
    (7,'2025-04','measured','9',72,14,'会館専用','historical','active'))
    INSERT INTO utility_records(facility_id,utility_type,contract_id,billing_ym,reading_date,usage_state,usage_amount,
      amount_yen,manager,facility_name,department_id_at_event,department_name_at_event,type_id_at_event,type_name_at_event,
      type_unset_at_event,snapshot_source,confirmed_by,confirmation_reference,created_by,created_at,record_status)
    SELECT c.facility_id,c.utility_type,c.id,r.billing_ym,r.reading_date,x.state,x.usage,x.yen,c.manager,f.name,
      CASE WHEN c.id=1 THEN 2 ELSE 1 END,CASE WHEN c.id=1 THEN '移管前の課' ELSE '公園課' END,x.type,x.label,
      x.source='historical' AND x.type IS NULL,x.source,CASE WHEN x.source='confirmed' THEN 1 END,
      CASE WHEN x.source='confirmed' THEN '架空資料' END,1,'fixture',x.status
    FROM rows x JOIN utility_contracts c ON c.id=x.id JOIN facilities f ON f.id=c.facility_id
      JOIN utility_readings r ON r.contract_id=c.id AND r.billing_ym=x.ym`)

  const ledger = await viewer('parks&department_id=1&id=1&q=公園1&status=active&layout=10-42')
  const entry = link(ledger.body, { page: 'utility-summary', domain: 'park', department_id: '1', id: '1', q: '公園1', back_status: 'active' })
  const back = Object.fromEntries(new URLSearchParams(`page=${entry}`))
  delete back.page
  const all = await summary({ ...back, year: '2025', layout: '10-42' })
  check(all.includes('kWh') && all.includes('円') && !/別課専用|会館専用|取消種別|翌年度種別|管理組合/.test(all), '閲覧職員の候補と単位、未選択の明細なし')
  values(all, '2024-04', '25', '1.25')
  values(all, '2025-03', '30', '2')
  values(all, '2024', '55', '3.25')
  values(all, '2025-04', '9223372036854775815', '4.50000000000000000001')
  values(all, '2025-05', '80', null)
  values(all, '2025-06', null, '0.25')
  values(all, '2025-07', null, null)
  values(all, '2025-08', '0', '0')
  values(all, '2025-09', null, null)
  values(all, '2026-03', '10', '1')
  values(all, '2025', '9223372036854775905', '5.75000000000000000001')
  for (const reason of ['明細未入力', '料金未入力', '請求なし', '使用量不明', '検針日未確認']) {
    const count = reason === '検針日未確認' ? 6 : 1
    check(new RegExp(`${reason}\\s*${count}件`).test(all), `欠測理由と件数: ${reason}`)
  }
  const selected = await summary({ ...back, year: '2025', layout: '10-42', category: 'id:11' })
  values(selected, '2025', '9223372036854775808', '1.00000000000000000001')
  values(selected, '2024', '55', '3.25')
  const yearError = await viewer(page({ year: '9999', category: 'id:11', month: '4' }))
  const retained = yearError.body.match(/<select name="category"[^>]*>[\s\S]*?<option value="([^"]+)" selected>/)?.[1]
  check(yearError.status === 422 && retained === 'id:11' && !/旧広場|新広場|data-metric=/.test(yearError.body),
    '年度が不正な場合は種別キーを保持し名称や集計結果は開示しない')
  values(await summary({ year: '2025', category: retained, month: '4' }), '2025', '9223372036854775808', '1.00000000000000000001')
  const april = link(selected, { page: 'utility-summary', year: '2025', category: 'id:11', month: '4' }, '#details')
  const details = await viewer(april)
  check(details.status === 200 && ['前年限定', '管理組合&lt;東&gt;', '管理組合西', '移管前の課', '旧広場', '新広場',
    '2024-04-01', '2025-04-01', '2025-04-02'].every(s => details.body.includes(s))
    && !/第二公園|管理組合<東>|別課契約|会館契約|水道専用|2025-03-31/.test(details.body), '両年度の当時情報・契約と検針日を選択月と種別で限定')
  check(details.body.includes('2025年4月・2024年4月の明細') && details.body.split('class="summary-heading"')[1]?.split('</div>')[0].includes('href="#month-4"')
    && details.body.includes('id="month-4" aria-current="true"'), '両年度の4月を明記し、選択中の比較行に戻れる')
  const lines = details.body.replaceAll(',', '').split('id="details"').at(-1)
  check(['9223372036854775807', '0.99999999999999999999', '0.00000000000000000002', '1.25'].every(value => lines.includes(value)),
    '月計の根拠となる各契約の明細を丸めない')
  const target = link(details.body, { page: 'parks', department_id: '1', id: '1', q: '公園1', status: 'active', layout: '10-42' }, '#detail')
  check((await viewer(target)).status === 200, '明細から台帳の検索・選択・表示位置へ復帰')
  const second = await summary({ category: 'id:12', month: '5' })
  values(second, '2025', '7', '3.5')
  values(second, '2025-05', null, null)
  check(second.includes('第二公園') && second.includes('明細未入力') && !second.includes('取消種別'), '取消のみの契約は検針日当時の履歴で分類')
  values(await summary({ category: 'unknown' }), '2025', '80', null)
  values(await summary({ category: 'unset' }), '2025', null, '0.25')
  const confirmed = await summary({ category: 'confirmed', month: '3' })
  check(confirmed.includes('2026年3月・2025年3月の明細'), '年度末の明細は両年度とも翌年3月')
  values(confirmed, '2025', '10', '1')
  check(confirmed.includes('原資料種別') && confirmed.includes('2026-03-31'), '名称だけの原資料確認を区別')
  const unread = await summary({ category: 'unread', month: '9' })
  values(unread, '2025', null, null)
  check(unread.includes('検針日未確認') && unread.includes('管理組合&lt;東&gt;'), '検針日を補完せず確認対象を表示')
  const water = await summary({ utility_type: 'water', month: '4' })
  values(water, '2025', '53', '7.25')
  values(water, '2024', null, null)
  check(water.includes('m³') && water.includes('水道専用') && !water.includes('管理組合'), '水道だけを立方メートルで表示')
  const hall = { domain: 'facility', month: '4' }
  const facility = await summary(hall, request)
  values(facility, '2025', '72', '9')
  check(facility.includes('会館契約') && !facility.includes('管理組合'), '両領域を閲覧できても施設だけを表示')
  await denied(hall)
  await denied({ department_id: '2' })
  await denied({ domain: 'unexpected' })
  const empty = await summary({ year: '2022', month: '3' })
  check(empty.includes('対象なし') && !empty.includes('前年限定'), '契約開始前の月に値や管理主体を表示しない')
  values(empty, '2022', null, null)
  sql("UPDATE facilities SET status='retired' WHERE id=2")
  values(await summary({ category: 'id:12' }), '2025', '7', '3.5')
  sql("UPDATE utility_records SET record_status='void' WHERE contract_id=3")
  values(await summary({ category: 'id:11' }), '2025-04', '9223372036854775807', '0.99999999999999999999')
  sql('UPDATE facilities SET department_id=2 WHERE id=1')
  const afterMove = await summary({ ...back, layout: '10-42', month: '4' })
  const results = link(afterMove, { page: 'parks', department_id: '1', q: '公園1', status: 'active', layout: '10-42' }, '#results')
  check(!new URLSearchParams(results).has('id') && (await viewer(results)).status === 200, '移管後は選択を外して元の検索条件と位置の一覧に戻る')
  check(!/前年限定|管理組合|新広場/.test(afterMove), '移管後の再集計では元の台帳の明細と種別候補を開示しない')
  values(afterMove, '2025', '7', '3.5')
  for (const filter of [{ category: 'id:13' }, { category: 'id:14' }, { month: '13' }, { year: '9999' }, { utility_type: 'gas' }]) {
    const invalid = await viewer(page({ month: '4', ...filter }))
    check(invalid.status === 422 && !/data-metric=|別課専用|会館専用|管理組合/.test(invalid.body), `不正条件を全体に戻さない: ${JSON.stringify(filter)}`)
  }
  const post = await viewer(page({}), { csrf: hidden(ledger.body, 'csrf') })
  check(post.status >= 400 && post.status < 500 && !post.body.includes('data-metric='), 'POSTでは集計しない')
  sql("INSERT INTO feature_limits VALUES ('park','utility',1)")
  await denied({}, request)
  check(!(await viewer('parks&department_id=1&id=1')).body.includes('page=utility-summary'), '停止した機能への導線を隠す')
  values(await summary(hall, request), '2025', '72', '9')
  console.log(`utility-summary: ${checks} 件検証`)
} finally {
  await app.dispose()
}
