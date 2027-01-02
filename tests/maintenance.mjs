import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 4)
let checks = 0
const { sql, actors: [{ request: staff }, { request: other }, { request: viewer }] } = app
const park = 'maintenance&domain=park'
const facility = 'maintenance&domain=facility'
const route = (filters, page = park) => `${page}&${new URLSearchParams({ department_id: '1', year: '2026', ...filters })}`
async function open(filters = {}, actor = staff, page = park) {
  const response = await actor(route(filters, page))
  assert.equal(response.status, 200, route(filters, page))
  return response.body
}
async function form(fields, actor = staff, page = park) {
  const body = await open({}, actor, page)
  return { csrf: hidden(body, 'csrf'), key: hidden(body, 'key'), revision: hidden(body, 'revision'), department_id: '1', ...fields }
}
async function save(fields, page = park) {
  const { status, body } = await staff(page, fields)
  assert.equal(status, 200, `${fields.action}: ${body}`)
  const result = JSON.parse(body)
  assert.equal(result.ok, true)
  assert.ok(Number.isSafeInteger(result.id) && result.id > 0)
  if (fields.contract_id) assert.equal(String(result.id), fields.contract_id)
  checks++
  return String(result.id)
}
const register = async fields => save(await form(fields))
async function reject(response, statuses, label) {
  const { status, body } = await response
  assert.ok(statuses.includes(status), `${label}: ${status}`)
  checks++
  return body
}
const denied = [403, 404]
const invalid = async (fields, label, statuses = [422]) => reject(staff(park, await form(fields)), statuses, label)
const text = html => html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
function rows(body, table, id) {
  const section = body.split(`id="maintenance-${table}"`)[1]?.split('</table>')[0]
  assert.ok(section, table)
  return Array.from(section.matchAll(new RegExp(`<tr[^>]*data-contract-id="${id}"[^>]*>([\\s\\S]*?)</tr>`, 'g')), m => text(m[1]))
}
function totals(body, ...expected) {
  const row = body.split('id="maintenance-total"')[1]?.split('</tr>')[0]
  assert.ok(row, '年度合計')
  assert.deepEqual(Array.from(row.matchAll(/<td\b[^>]*>([\s\S]*?)<\/td>/g), m => text(m[1]).replaceAll(',', '')), expected.map(String))
  checks++
}
const target = (facility_id, equipment_id = '') => ({ facility_id, equipment_id })
const years = (...amounts) => JSON.stringify(amounts.map((amount, i) => ({ year: String(2026 + i), amount, item: '' })))
const direct = { action: 'create', service: '合同清掃', targets: JSON.stringify([target('1', '1'), target('2')]),
  from: '2025-04-01', until: '', method: 'direct', provider: '公園直営班', frequency: '毎週', note: '朝の巡回',
  vendor_id: '', ordered_on: '', years: years() }
const outsourced = { from: '2026-04-01', until: '', method: 'outsourced', vendor_id: '1', provider: '', frequency: '毎日', note: '夕方の巡回' }
const order = { action: 'order', vendor_id: '1', ordered_on: '2026-04-01', years: years('1000000', '500000') }
const grant = allowed => sql(`UPDATE maintenance_change_grants SET allowed=${allowed},revision=lower(hex(randomblob(16)))
  WHERE user_id=1 AND department_id=1 AND domain='park'`)

try {
  sql(`INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',1,'fixture'),('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff')")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='別課公園' WHERE id=4")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'架空会館','架空会館',1,'2025-01-01')`)
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.city','facility_type','都市公園'),('park','park.child','facility_type','児童遊園'),
    ('park','park.etype.bench','equipment_type','ベンチ')`)
  sql('UPDATE facilities SET type_master_id=id WHERE id IN (1,2)')
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'木製ベンチ',3,1,'new',1,'2025-01-01')`)
  sql("INSERT INTO vendors(name) VALUES ('架空清掃社'),('別課専用業者')")
  sql('INSERT INTO vendor_hidden VALUES (2,1)')
  for (const page of [park, facility]) await reject(staff(route({}, page)), denied, '維持管理は初期無効')
  sql("DELETE FROM feature_limits WHERE feature='maintenance'")
  await reject(staff('budget&domain=park&department_id=1&year=2026'), denied, '予算無効のまま委託を管理')
  assert.doesNotMatch(await open(), /別課公園|別課専用業者|架空会館/)
  await reject(staff(route({ department_id: '2' })), denied, '別所管')
  const draft = await form(direct)
  await reject(staff(park, { ...draft, csrf: '' }), [403], 'CSRF')
  for (const bad of [target('4'), target('5'), target('2', '1')]) {
    await invalid({ ...direct, targets: JSON.stringify([target('1'), bad]) }, '別所管・別領域・設備の親違い', [403, 404, 422])
  }
  await invalid({ ...direct, ...outsourced, vendor_id: '2', years: years('1'), ordered_on: order.ordered_on }, '非表示企業', [403, 404, 422])
  const id = await save(draft)
  assert.equal(await save(draft), id)
  const contract = { contract_id: id }
  assert.doesNotMatch(await open({ selected: id }), /data-action="order"/)
  await invalid({ ...contract, ...order }, '直営のまま契約できない')
  await register({ ...contract, action: 'term', ...outsourced })
  const before = rows(await open({ on: '2026-03-31' }), 'terms', id)
  const after = rows(await open({ on: '2026-04-01' }), 'terms', id)
  assert.equal(before.length, 1)
  assert.equal(after.length, 1)
  for (const value of ['公園直営班', '毎週', '朝の巡回']) assert.ok(before[0].includes(value), value)
  for (const value of ['架空清掃社', '毎日', '夕方の巡回']) assert.ok(after[0].includes(value), value)
  totals(await open(), 0, 0, 0, 0)
  await invalid({ ...contract, ...order, years: years('') }, '契約額なし')
  await invalid({ ...contract, ...order, years: years('1000000000000') }, '13桁')
  await register({ ...contract, ...order })
  totals(await open(), 0, 1000000, 0, 1000000)
  const pay = { ...contract, action: 'pay', year: '2026', date: '2027-04-01', amount: '400000' }
  const stale = await form(pay, other)
  const payment = await form(pay)
  sql("UPDATE contract_receipts SET created_at='2000-01-01T00:00:00+09:00'")
  await save(payment)
  assert.equal(sql('SELECT count(*) FROM contract_receipts'), '1')
  await save(payment)
  await reject(staff(park, { ...payment, amount: '1' }), [409], '同一受付キーで金額変更')
  await reject(other(park, stale), [409], '別職員が部分払前の版で保存')
  for (const bad of [{ year: '2028' }, { amount: '600001' }, { amount: '-1' }, { date: '2027-02-29' }]) {
    await invalid({ ...pay, ...bad }, JSON.stringify(bad))
  }
  for (const filters of [{}, { kind: 'mixed' }, { facility_id: '1' }, { facility_id: '2' }, { on: '2026-03-31' }]) {
    const body = await open(filters, viewer)
    totals(body, 0, 1000000, 400000, 600000)
    const detail = rows(body, 'accounts', id)
    assert.equal(detail.length, 1)
    assert.match(detail[0], /1,000,000.*400,000.*600,000/)
  }
  for (const kind of ['1', '2', 'unknown']) {
    const body = await open({ kind })
    totals(body, 0, 0, 0, 0)
    assert.deepEqual(rows(body, 'accounts', id), [])
  }
  const next = { year: '2027' }
  totals(await open(next), 0, 500000, 0, 500000)
  const payment_id = (await open({ selected: id })).match(/data-payment-id="(\d+)"/)?.[1]
  assert.ok(payment_id)
  const correct = { ...pay, action: 'correct', payment_id, ...next, amount: '300000', reason: '支払年度の訂正' }
  const change = { ...contract, action: 'change', year: '2026', amount: '900000', date: '2027-04-02', reason: '範囲縮小' }
  const cancel = { ...contract, action: 'cancel', date: '2027-04-03', reason: '未払分の精算' }
  const voidPayment = { ...contract, action: 'void', payment_id, reason: '誤登録の取消' }
  for (const fields of [correct, change, cancel, voidPayment]) await invalid(fields, fields.action, denied)
  grant(1)
  const obsolete = await form(correct)
  grant(0)
  await reject(staff(park, obsolete), [403, 404, 409], '入力中に追加許可を失効')
  grant(1)
  const item = 'custom' + '1'.repeat(32)
  const classify = { ...contract, action: 'classify', year: '2026', item, reason: '年度別の費目指定' }
  await invalid(classify, '予算停止中の費目指定', denied)
  sql("DELETE FROM feature_limits WHERE feature='budget'")
  sql(`INSERT INTO budget_items(fiscal_year,item_code,name,active) VALUES (2026,'${item}','巡回委託費',1)`)
  await invalid({ ...classify, ...next }, '他年度の費目指定')
  await invalid({ ...classify, item: 'repair' }, '標準費目への振替')
  const lost = await form(classify)
  grant(0)
  await reject(staff(park, lost), denied, '費目指定時の訂正許可の失効')
  grant(1)
  const assign = await form(classify)
  await save(assign)
  await save(assign)
  assert.match(await open({ selected: id }), /未対応 → 「巡回委託費」/)
  totals(await open(), 0, 1000000, 400000, 600000)
  await invalid(classify, '同じ費目への二重変更')
  sql(`UPDATE budget_items SET active=0,name='未対応' WHERE item_code='${item}'`)
  await register({ ...classify, item: '' })
  assert.match(await open({ selected: id }), /「未対応」 → 未対応/)
  await invalid({ ...change, amount: '399999' }, '既払未満への減額')
  await invalid({ ...correct, amount: '500001' }, '訂正先年度の契約超過')
  await invalid({ ...cancel, reason: '' }, '取消理由なし')
  await register(change)
  totals(await open(), 0, 900000, 400000, 500000)
  const correction = await form(correct)
  sql(`CREATE TRIGGER fail_audit BEFORE INSERT ON audit_events BEGIN SELECT RAISE(ABORT,'audit failure'); END`)
  try {
    await reject(staff(park, correction), [500, 503], '監査失敗で訂正も受付も取り消す')
  } finally {
    sql('DROP TRIGGER fail_audit')
  }
  totals(await open(), 0, 900000, 400000, 500000)
  totals(await open(next), 0, 500000, 0, 500000)
  assert.doesNotMatch(await open({ selected: id }), /支払年度の訂正/)
  assert.equal(sql(`SELECT count(*) FROM contract_receipts WHERE user_id=1 AND request_key='${correction.key}'`), '0')
  await save(correction)
  await save(correction)
  totals(await open(), 0, 900000, 0, 900000)
  totals(await open(next), 0, 500000, 300000, 200000)
  const voidForm = await form(voidPayment)
  await save(voidForm)
  await save(voidForm)
  totals(await open(next), 0, 500000, 0, 500000)
  await register(pay)
  const settle = amount => ({ ...cancel, settlements: JSON.stringify([{ year: '2026', amount }, { year: '2027', amount: '0' }]) })
  await invalid(cancel, '精算額の指定なし')
  await invalid(settle('399999'), '精算額が既払を下回る')
  await invalid(settle('900001'), '精算額が契約額を超える')
  const settlement = await form(settle('700000'))
  await save(settlement)
  await save(settlement)
  totals(await open(), 0, 700000, 400000, 300000)
  await invalid({ ...pay, amount: '300001' }, '中止後の未払額超過')
  await register({ ...pay, amount: '300000' })
  totals(await open(), 0, 700000, 700000, 0)
  totals(await open(next), 0, 0, 0, 0)
  const history = await open({ selected: id })
  for (const fields of [change, correct, voidPayment, cancel]) assert.ok(history.includes(fields.reason), fields.reason)
  assert.equal(sql('SELECT count(*) FROM repairs'), '0')

  const plan = { ...direct, ...outsourced, service: '剪定予定', targets: JSON.stringify([target('1')]), years: years('120000') }
  const planned = await register(plan)
  totals(await open({ kind: '1' }), 120000, 0, 0, 0)
  await invalid({ ...pay, contract_id: planned, amount: '1' }, '未発注への支払')
  await register({ ...order, contract_id: planned, years: years('110000') })
  const unknown = await register({ ...plan, targets: JSON.stringify([target('3')]), service: '草刈予定', years: years('70000') })
  sql('UPDATE facilities SET type_master_id=2 WHERE id=1')
  totals(await open({ kind: '1' }), 0, 110000, 0, 110000)
  totals(await open({ kind: 'mixed' }), 0, 700000, 700000, 0)
  totals(await open({ kind: 'unknown' }), 70000, 0, 0, 0)
  totals(await open(), 70000, 810000, 700000, 110000)
  await register({ ...cancel, contract_id: unknown })
  const hall = { ...direct, method: 'community', service: '会館管理', provider: '地域自治会', targets: JSON.stringify([target('5')]) }
  const hallId = await save(await form(hall, staff, facility), facility)
  assert.match(rows(await open({}, staff, facility), 'terms', hallId).join(' '), /地域自治会/)
  assert.doesNotMatch(await open(), /会館管理/)

  const reclassified = await register({ ...plan, service: '合同剪定', targets: JSON.stringify([target('1'), target('3')]) })
  sql('UPDATE facilities SET type_master_id=1 WHERE id=1')
  assert.match(await open({ selected: reclassified }), /児童遊園 → 都市公園/)
  await invalid({ ...order, contract_id: reclassified }, '全体の分類が変わらなくても対象ごとに種別を確認')
  await register({ ...order, contract_id: reclassified, confirm_kind: '1' })
  await register({ ...settle('0'), contract_id: reclassified })
  const zero = await register({ ...plan, ordered_on: order.ordered_on, years: years('0') })
  assert.match(await open({ selected: zero }), /data-action="pay"/)
  await register({ ...pay, contract_id: zero, amount: '0' })
  const full = await register({ ...plan, ordered_on: order.ordered_on, years: years('1') })
  await register({ ...pay, contract_id: full, amount: '1' })
  assert.doesNotMatch(await open({ selected: full }), /data-action="pay"/)
  await invalid({ ...pay, contract_id: full, amount: '0' }, '完済年度への追加支払')
  await register({ ...voidPayment, contract_id: full, payment_id: sql(`SELECT id FROM contract_payments WHERE contract_id=${full}`) })
  await register({ ...cancel, contract_id: full, settlements: JSON.stringify([{ year: '2026', amount: '0' }]) })

  const lastPayment = sql(`SELECT max(id) FROM contract_payments WHERE contract_id=${id}`)
  await invalid({ ...correct, payment_id: lastPayment, amount: '0' }, '中止後の精算額0円の年度への支払移動')
  await register({ ...correct, year: '2026', payment_id: lastPayment, amount: '280000' })
  assert.match(await open({ selected: id }), /精算額を減額訂正/)
  await invalid(settle('700000'), '再精算で変更なし')
  await invalid(settle('700001'), '再精算で増額')
  await invalid(settle('679999'), '再精算で支払済額未満')
  await invalid({ ...settle('680000'), reason: '' }, '再精算で理由なし')
  grant(0)
  await invalid(settle('680000'), '再精算権限なし', denied)
  grant(1)
  await register(settle('680000'))
  totals(await open({ kind: 'mixed' }), 0, 680000, 680000, 0)
  await register({ ...voidPayment, payment_id: lastPayment })
  await register(settle('400000'))
  assert.doesNotMatch(await open({ selected: id }), /data-action="cancel"/)
  await invalid(change, '精算後に契約を再開できない')
  const pending = await form({ ...pay, amount: '1', contract_id: planned }, other)
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=2 AND domain='park'")
  await reject(other(park, pending), denied, '保存直前に閲覧のみへ変更')
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  const restricted = await open({ facility_id: '1' })
  totals(restricted, 0, 110000, 0, 110000)
  assert.doesNotMatch(restricted, /合同清掃|未払分の精算|400,000/)
  assert.deepEqual(rows(restricted, 'terms', id), [])
  assert.deepEqual(rows(restricted, 'accounts', id), [])
  const selected = await staff(route({ selected: id }))
  assert.ok([200, 403, 404].includes(selected.status))
  assert.doesNotMatch(selected.body, /合同清掃|未払分の精算|400,000/)
  await reject(staff(park, payment), denied, '一部移管後は確定済み支払の再送も拒否')
  sql("INSERT INTO feature_limits VALUES ('park','maintenance',1)")
  await reject(staff(route({})), denied, '所管別の利用停止')
  console.log(`maintenance: ${checks} 件検証`)
} finally {
  await app.dispose()
}
