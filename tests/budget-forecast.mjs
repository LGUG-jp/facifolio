import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2)
const { sql, actors: [{ request: admin }, { request: staff }] } = app
let checks = 0
const scope = { department_id: '1', year: '2026' }
const budget = 'budget&domain=park'
const config = 'budget-config&domain=park'
const projects = 'projects&domain=park'
const maintenance = 'maintenance&domain=park'
async function open(page = budget, params = {}) {
  const actor = page === config ? admin : staff
  const route = `${page}&${new URLSearchParams({ ...scope, ...params })}`
  const { status, body } = await actor(route)
  assert.equal(status, 200, route)
  return body
}
async function save(page, fields) {
  const form = await open(page)
  const actor = page === config ? admin : staff
  const { status, body } = await actor(page, { csrf: hidden(form, 'csrf'), key: hidden(form, 'key'),
    revision: hidden(form, 'revision'), department_id: '1', ...fields })
  assert.equal(status, 200, `${page} ${fields.action ?? fields.rows}: ${body}`)
  const result = JSON.parse(body)
  assert.equal(result.ok, true)
  if (fields.action) {
    assert.ok(Number.isSafeInteger(result.id) && result.id > 0)
    return String(result.id)
  }
}
const register = (page, row) => save(page, { ...scope, rows: JSON.stringify([row]) })
const initial = (item, type, amount) => register(budget, { action: 'initial', item, type, amount })
const years = (item, ...amounts) => JSON.stringify(amounts.map((amount, i) => ({ year: String(2026 + i), amount, item })))
const targets = (...ids) => JSON.stringify(ids.map(facility_id => ({ facility_id, equipment_id: '' })))
const ordered = { vendor_id: '1', ordered_on: '2027-03-01' }
const job = (facility_id, management_no) => ({ facility_id, management_no, inspection_ids: [], title: `補修${management_no}`,
  priority: 'high', due_on: '2027-04-30', emergency: '', estimate: '', quote: '', start_on: '2027-03-01', end_on: '2027-04-30' })
const project = { action: 'create', targets: targets('1'), vendor_id: '', ordered_on: '' }
const service = { action: 'create', targets: targets('1'), from: '2026-04-01', until: '', method: 'outsourced',
  vendor_id: '1', ordered_on: '', provider: '', frequency: '毎週', note: '' }
const pay = (page, contract_id, amount) => save(page, { action: 'pay', contract_id, year: '2026', date: '2027-04-01', amount })
const text = html => html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
const cells = row => Array.from(row.matchAll(/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/gs), m => text(m[1]))
const amounts = values => values.map(value => typeof value === 'number' ? value.toLocaleString('ja-JP') : value)
function forecast(body, key, ...expected) {
  const row = body.split(`data-forecast="${key}"`)[1]?.split('</tr>')[0]
  assert.ok(row, `${key} の見込`)
  assert.deepEqual(cells(row).slice(-6, -1), amounts(expected), `${key} の実績残・未払・発注考慮残・未発注予定・執行見込残`)
  checks++
  return row
}
function link(html, params) {
  const urls = Array.from(html.matchAll(/href="([^"]+)"/g), m => new URL(m[1].replaceAll('&amp;', '&'), 'http://localhost'))
  const url = urls.find(url => Object.entries({ domain: 'park', ...scope, ...params }).every(([k, v]) => url.searchParams.get(k) === v))
  assert.ok(url, `明細へのリンク ${JSON.stringify(params)}`)
  return url
}
function lines(body, selector = 'id="budget-forecast-lines"') {
  const table = body.split(selector)[1]?.split('</table>')[0]
  assert.ok(table, selector)
  return Array.from(table.matchAll(/<tr\b[^>]*>(.*?)<\/tr>/gs), m => m[1]).filter(row => row.includes('href='))
}
function detail(rows, page, selected, year, ...expected) {
  const matches = rows.filter(row => new RegExp(`selected=${selected}(?!\\d)`).test(row))
  assert.equal(matches.length, 1, `契約 ${selected} は年度内に1行`)
  link(matches[0], { page, selected, year })
  assert.deepEqual(cells(matches[0]).slice(-3), amounts(expected), `契約 ${selected} の支払・未払・予定`)
  checks++
  return text(matches[0])
}
const repair = { item: 'repair', target: '0' }
try {
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql('DELETE FROM user_department_roles WHERE user_id=1')
  sql(`INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',1,'fixture'),
    ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("INSERT INTO user_department_roles VALUES (2,1,'facility','staff')")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.city','facility_type','都市公園'),('park','park.child','facility_type','児童遊園')`)
  sql('UPDATE facilities SET type_master_id=id')
  sql("INSERT INTO vendors(name) VALUES ('架空工務店')")
  sql("DELETE FROM feature_limits WHERE feature IN ('projects','maintenance','budget')")
  sql("UPDATE projects_change_grants SET allowed=1 WHERE user_id=2 AND department_id=1 AND domain='park'")
  await register(config, { action: 'mode', item: 'repair', mode: 'by_type' })
  await initial('repair', '1', '800000')
  await initial('repair', '2', '200000')
  const first = await save(projects, { ...project, ...ordered, links: '[]', service: '園路補修', orders: JSON.stringify([job('1', 'A01')]),
    years: years('repair', '300000', '120000') })
  const plan = { ...project, service: '花壇補修', orders: JSON.stringify([job('1', 'A02')]), years: years('repair', '200000') }
  const second = await save(projects, plan)
  const overview = await open()
  forecast(overview, 'repair:0', 1000000, 300000, 700000, 200000, 500000)
  const row = forecast(overview, 'repair:1', 800000, 300000, 500000, 200000, 300000)
  forecast(overview, 'repair:2', 200000, 0, 200000, 0, 200000)
  const url = link(row, { page: 'budget', item: 'repair', target: '1' })
  assert.equal(url.hash, '#budget-actuals')
  const response = await staff(url.search.slice('?page='.length))
  assert.equal(response.status, 200)
  const city = lines(response.body)
  assert.equal(city.length, 2)
  detail(city, 'projects', first, '2026', 0, 300000, 0)
  detail(city, 'projects', second, '2026', 0, 0, 200000)
  await save(projects, { action: 'order', contract_id: second, ...ordered, links: '[]', years: plan.years })
  forecast(await open(), 'repair:0', 1000000, 500000, 500000, 0, 500000)
  await pay(projects, second, '100000')
  const partial = await open(budget, repair)
  forecast(partial, 'repair:0', 900000, 400000, 500000, 0, 500000)
  detail(lines(partial), 'projects', second, '2026', 100000, 100000, 0)
  assert.match(partial, /対象明細 1件/)
  await save(projects, { action: 'cancel', contract_id: second, date: '2027-04-02', reason: '一部精算',
    settlements: JSON.stringify([{ year: '2026', amount: '150000' }]) })
  const settled = await open(budget, repair)
  forecast(settled, 'repair:0', 900000, 350000, 550000, 0, 550000)
  detail(lines(settled), 'projects', second, '2026', 100000, 50000, 0)
  sql(`INSERT INTO budget_modes(domain,department_id,fiscal_year,item_code,mode,created_by,created_at)
    VALUES ('park',1,2027,'repair','lump_sum',1,'fixture')`)
  const next = await open(budget, { ...repair, year: '2027' })
  forecast(next, 'repair:0', '— 予算未設定', 120000, '—', 0, '—')
  assert.equal(lines(next).length, 1)
  detail(lines(next), 'projects', first, '2027', 0, 120000, 0)

  await register(config, { action: 'item', item: '', name: '清掃委託費', active: '1' })
  const item = (await open(config)).match(/data-budget-item="(custom[^"]+)"/)?.[1]
  assert.ok(item)
  await register(config, { action: 'mode', item, mode: 'lump_sum' })
  await initial(item, '0', '600000')
  const cleaning = await save(maintenance, { ...service, ...ordered, service: '定期清掃', years: years(item, '240000') })
  await pay(maintenance, cleaning, '80000')
  const other = await save(maintenance, { ...service, ...ordered, service: '合同除草', targets: targets('1', '2'), years: years('', '88000') })
  await pay(maintenance, other, '11000')
  const custom = { item, target: '0' }
  const mapped = await open(budget, custom)
  forecast(mapped, `${item}:0`, 520000, 160000, 360000, 0, 360000)
  assert.match(mapped, /対象明細 1件/)
  assert.equal(lines(mapped).length, 1)
  detail(lines(mapped), 'maintenance', cleaning, '2026', 80000, 160000, 0)
  const unmapped = lines(mapped, 'data-unmapped="2026"')
  assert.equal(unmapped.length, 1)
  assert.match(detail(unmapped, 'maintenance', other, '2026', 11000, 77000, 0), /複数種別/)
  const zero = await save(maintenance, { ...service, service: '無償清掃', years: years(item, '0') })
  const known = await open(budget, custom)
  forecast(known, `${item}:0`, 520000, 160000, 360000, 0, 360000)
  detail(lines(known), 'maintenance', zero, '2026', 0, 0, 0)
  const unknown = await save(maintenance, { ...service, service: '合同清掃予定', targets: targets('1', '2'), years: years(item, '') })
  const pending = await open(budget, custom)
  forecast(pending, `${item}:0`, 520000, 160000, 360000, '不明 1件', '不明')
  detail(lines(pending), 'maintenance', unknown, '2026', 0, 0, '不明')

  const bundle = await save(projects, { ...project, ...ordered, links: '[]', service: '合同補修', targets: targets('1', '2'),
    orders: JSON.stringify([job('1', 'B01'), job('2', 'B02')]), years: years('repair', '345678') })
  await pay(projects, bundle, '12345')
  const mixed = await open(budget, repair)
  forecast(mixed, 'repair:0', 887655, 683333, 204322, 0, 204322)
  forecast(mixed, 'repair:1', 700000, 350000, 350000, 0, 350000)
  forecast(mixed, 'repair:2', 200000, 0, 200000, 0, 200000)
  assert.match(detail(lines(mixed), 'projects', bundle, '2026', 12345, 333333, 0), /複数種別/)
  const single = await open(budget, { ...repair, target: '1' })
  assert.equal(lines(single).length, 2)
  assert.doesNotMatch(single, /合同補修|333,333/)
  checks++

  for (const [feature, params, key, excluded] of [
    ['projects', repair, 'repair', /合同補修|園路補修|花壇補修|333,333/],
    ['maintenance', custom, item, /合同除草|定期清掃|合同清掃予定|160,000|data-unmapped=/]
  ]) {
    sql(`INSERT INTO feature_limits VALUES ('park','${feature}',1)`)
    const disabled = await open(budget, params)
    assert.doesNotMatch(disabled, excluded)
    assert.ok(!disabled.includes(`data-forecast="${key}:0"`))
    assert.match(disabled, feature === 'projects' ? /対象明細 0件/ : /指定の実績明細は表示できません/)
    checks++
    sql(`DELETE FROM feature_limits WHERE feature='${feature}' AND department_id=1`)
  }
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  const limited = await open(budget, repair)
  forecast(limited, 'repair:0', 900000, 350000, 550000, 0, 550000)
  assert.match(limited, /対象明細 1件/)
  assert.equal(lines(limited).length, 2)
  const visible = await open(budget, custom)
  forecast(visible, `${item}:0`, 520000, 160000, 360000, 0, 360000)
  assert.equal(lines(visible).length, 2)
  for (const body of [limited, visible]) {
    assert.doesNotMatch(body, /合同補修|合同清掃予定|合同除草|333,333|12,345|77,000|data-unmapped=/)
    for (const id of [bundle, other, unknown]) assert.doesNotMatch(body, new RegExp(`selected=${id}(?!\\d)`))
    checks++
  }
  sql('INSERT INTO memberships VALUES (2,2,1)')
  sql("INSERT INTO user_department_roles VALUES (2,2,'park','staff')")
  for (const body of [await open(budget, { department_id: '2' }), await open('budget&domain=facility')]) {
    assert.doesNotMatch(body, /園路補修|花壇補修|合同補修|定期清掃|合同除草|合同清掃予定|350,000|160,000|333,333|77,000|page=(?:maintenance|projects)[^"]*selected=/)
    checks++
  }
  const free = await save(projects, { ...project, ...ordered, links: '[]', service: '無償補修',
    orders: JSON.stringify([job('1', 'C01')]), years: years('repair', '10000') })
  await pay(projects, free, '0')
  await save(projects, { action: 'cancel', contract_id: free, date: '2027-04-02', reason: '無償で精算',
    settlements: JSON.stringify([{ year: '2026', amount: '0' }]) })
  const cancelled = await open(budget, repair)
  assert.match(cancelled, /対象明細 2件/)
  detail(lines(cancelled), 'projects', free, '2026', 0, 0, 0)
  const payment_id = sql(`SELECT id FROM contract_payments WHERE contract_id=${second}`)
  await save(projects, { action: 'correct', contract_id: second, payment_id, year: '2026', date: '2027-04-01', amount: '80000', reason: '過大入力' })
  forecast(await open(budget, repair), 'repair:0', 920000, 370000, 550000, 0, 550000)
  await save(projects, { action: 'cancel', contract_id: second, date: '2027-04-03', reason: '残額の精算訂正',
    settlements: JSON.stringify([{ year: '2026', amount: '80000' }]) })
  const revised = await open(budget, repair)
  forecast(revised, 'repair:0', 920000, 300000, 620000, 0, 620000)
  detail(lines(revised), 'projects', second, '2026', 80000, 0, 0)
  assert.equal(sql(`SELECT last_change_on FROM contracts WHERE id=${second}`), '2027-04-02')
  console.log(`budget-forecast: ${checks} 件検証`)
} finally {
  await app.dispose()
}
