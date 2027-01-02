import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 3)
const { sql, actors: [{ request: staff }, { request: other }, { request: viewer }] } = app
const page = 'projects&domain=park'
const route = filters => `${page}&${new URLSearchParams({ department_id: '1', year: '2026', ...filters })}`
let checks = 0
async function open(filters = {}, actor = staff) {
  const { status, body } = await actor(route(filters))
  assert.equal(status, 200, route(filters))
  return body
}
async function form(fields, actor = staff) {
  const body = await open({}, actor)
  return { csrf: hidden(body, 'csrf'), key: hidden(body, 'key'), revision: hidden(body, 'revision'), department_id: '1', ...fields }
}
async function save(fields) {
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
const denied = [403, 404]
async function reject(response, label, statuses = denied) {
  const { status } = await response
  assert.ok(statuses.includes(status), `${label}: ${status}`)
  checks++
}
const invalid = async (fields, label, statuses = [422]) => reject(staff(page, await form(fields)), label, statuses)
const text = html => html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
function totals(body, ...expected) {
  const row = body.split('id="projects-total"')[1]?.split('</tr>')[0]
  assert.ok(row, '年度合計')
  assert.deepEqual(Array.from(row.matchAll(/<td\b[^>]*>([\s\S]*?)<\/td>/g), m => text(m[1]).replaceAll(',', '')), expected.map(String))
  checks++
}
function accounts(body, id) {
  const table = body.split('id="projects-accounts"')[1]?.split('</table>')[0]
  assert.ok(table, '年度明細')
  return Array.from(table.matchAll(new RegExp(`<tr[^>]*data-contract-id="${id}"[^>]*>([\\s\\S]*?)</tr>`, 'g')), m => m[1])
}
const budget = year => `budget&domain=park&department_id=1&year=${year}&item=repair&target=0`
async function actual(year, amount, count) {
  const { status, body } = await staff(budget(year))
  assert.equal(status, 200)
  const row = body.split('data-budget-row="repair:0"')[1]?.split('</tr>')[0]
  assert.ok(row, `${year}年度の修繕費`)
  assert.match(text(row).replaceAll(',', ''), new RegExp(`\\b${amount}\\b`))
  assert.ok(body.includes(`対象明細 ${count}件`), `${year}年度の明細件数`)
  checks++
  return body
}
async function bundleRepairs() {
  const { status, body } = await staff('repairs&domain=park')
  assert.equal(status, 200)
  const raw = body.match(/data-repairs="([^"]+)"/)[1]
  const { records } = JSON.parse(raw.replaceAll('&quot;', '"').replaceAll('&#039;', "'")
    .replaceAll('&lt;', '<').replaceAll('&gt;', '>').replaceAll('&amp;', '&'))
  return records.filter(row => row.content.startsWith('合同作業'))
}
const target = (facility_id, equipment_id = '') => ({ facility_id, equipment_id })
const years = (...amounts) => JSON.stringify(amounts.map((amount, i) => ({ year: String(2026 + i), amount, item: 'repair' })))
const job = (facility_id, management_no, inspection_ids = []) => ({ facility_id, management_no, inspection_ids,
  title: `補修${management_no}`, priority: 'high', due_on: '2027-04-30', emergency: '使用を制限',
  estimate: '', quote: '', start_on: '2027-03-01', end_on: '2027-04-30' })
const plan = { action: 'create', service: 'ベンチ更新', vendor_id: '', ordered_on: '', years: years('400000', '600000'),
  targets: JSON.stringify([target('1', '1'), target('1', '2')]),
  orders: JSON.stringify([{ ...job('1', 'A01', ['1', '2']), estimate: '1100000', quote: '1000000' }]) }
const ordered = { vendor_id: '1', ordered_on: '2027-03-01', links: '[]' }
const orderId = (id, facility = 1) => {
  const value = sql(`SELECT id FROM work_orders WHERE contract_id=${id} AND facility_id=${facility}`)
  assert.match(value, /^\d+$/)
  return value
}
const grant = (facility, year) => sql(`INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation)
  VALUES (1,1,${facility},${year},'correct')`)

try {
  sql("INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',1,'fixture')")
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET department_id=2,name='別課公園' WHERE id=3")
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES
    ('park','park.city','facility_type','都市公園'),('park','park.child','facility_type','児童遊園'),
    ('park','park.etype.bench','equipment_type','ベンチ'),('park','park.itype.daily','inspection_type','日常点検')`)
  sql('UPDATE facilities SET type_master_id=id WHERE id IN (1,2)')
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'東ベンチ',3,1,'new',1,'2025-01-01'),(1,'西ベンチ',3,1,'new',1,'2025-01-01'),(3,'別課設備',3,1,'new',1,'2025-01-01')`)
  sql(`INSERT INTO inspection_batches(created_by,department_id,facility_id,idempotency_key,request_hash,created_at)
    VALUES (1,1,1,'batch1','hash','2027-02-01'),(1,2,3,'batch2','hash','2027-02-01')`)
  sql(`INSERT INTO inspections(batch_id,facility_id,equipment_id,inspection_type_id,inspector_person_id,inspector_name,
    inspected_on,result_code,finding,action_taken,inspection_type_name,snapshot_source,created_by,created_at)
    SELECT CASE facility_id WHEN 1 THEN 1 ELSE 2 END,facility_id,id,4,1,'架空 一郎','2027-02-01','repair_needed',
      name||'の腐食','立入禁止','日常点検','historical',1,'2027-02-01' FROM equipments ORDER BY id`)
  sql("INSERT INTO vendors(name) VALUES ('架空工務店')")
  await reject(staff(route({})), '工事は初期無効')
  sql("DELETE FROM feature_limits WHERE feature='projects'")
  await reject(staff(budget(2026)), '予算無効のまま照合')
  await reject(staff(route({ department_id: '2' })), '別所管の照会')
  assert.doesNotMatch(await open(), /別課公園|別課設備/)
  await invalid({ ...plan, orders: JSON.stringify([job('1', 'A01', ['1', '3'])]) }, '別所管の指摘', [403, 404, 422])
  await invalid({ ...plan, targets: JSON.stringify([target('1', '1'), target('1', '3')]) }, '別所管の設備', [403, 404, 422])
  const id = await register(plan)
  const order_id = orderId(id)
  assert.equal(sql('SELECT count(*) FROM work_orders'), '1')
  assert.equal(sql(`SELECT count(*) FROM work_order_equipment WHERE work_order_id=${order_id} AND equipment_id IN (1,2)`), '2')
  assert.equal(sql(`SELECT count(*) FROM work_order_inspections WHERE work_order_id=${order_id} AND inspection_id IN (1,2)`), '2')
  totals(await open(), 400000, 0, 0, 0)
  totals(await open({ year: '2027' }), 600000, 0, 0, 0)
  const complete = { action: 'complete', contract_id: id, order_id, completed_on: '2027-03-31', content: '座板を交換' }
  await invalid(complete, '未発注の完了', [409, 422])
  await register({ ...ordered, action: 'order', contract_id: id, years: plan.years })
  const pay = { action: 'pay', contract_id: id, year: '2026', amount: '400000', date: '2027-04-01' }
  const stale = await form(complete, other)
  await register(pay)
  await reject(other(page, stale), '支払前の版で完了', [409])
  const change = { action: 'change', contract_id: id, year: '2027', amount: '500000', date: '2027-04-01', reason: '範囲縮小' }
  await invalid(change, '工事の追加許可なし', denied)
  sql(`UPDATE projects_change_grants SET allowed=1,revision=lower(hex(randomblob(16)))
    WHERE user_id=1 AND department_id=1 AND domain='park'`)
  await register(change)
  const progress = async () => (await staff('dashboard&domain=park&department_id=1&year=2026')).body
  assert.match(await progress(), /未完了 1件/)
  sql("INSERT INTO feature_limits VALUES ('park','inspection',1)")
  await reject(staff(route({ selected: id })), '点検機能停止中に指摘付き契約の詳細を開けない')
  totals(await open(), 0, 0, 0, 0)
  assert.doesNotMatch(await progress(), /未完了 1件/)
  sql("DELETE FROM feature_limits WHERE feature='inspection' AND department_id=1")
  sql("UPDATE equipments SET installed_on='2027-04-01' WHERE id=2")
  await invalid(complete, '2台のうち1台が設置前')
  sql('UPDATE equipments SET installed_on=NULL WHERE id=2')
  const finish = await form(complete)
  await save(finish)
  await save(finish)
  await reject(staff(page, { ...finish, content: '別の作業' }), '同一受付キーで内容変更', [409])
  assert.match(await progress(), /工事案件 <strong>完了 1件/)
  const repair = sql(`SELECT id FROM repairs WHERE work_order_id=${order_id} AND amount_yen=900000 AND repaired_on='2027-03-31'`)
  assert.match(repair, /^\d+$/)
  const revise = { ...complete, action: 'revise', completed_on: '2027-04-02', content: '座板と支柱を交換', reason: '完了報告と照合' }
  grant(1, 2026)
  await save(finish)
  await invalid(revise, '訂正先年度の修繕訂正資格なし', denied)
  grant(1, 2027)
  await invalid({ ...revise, reason: '' }, '完了訂正の理由なし')
  const revised = await form(revise)
  await save(revised)
  sql("DELETE FROM repair_grants WHERE facility_id=1 AND fiscal_year=2027 AND operation='correct'")
  await reject(staff(page, revised), '完了訂正後に移動先年度の資格失効', [403])
  grant(1, 2027)
  assert.equal(sql('SELECT count(*) FROM repairs'), '1')
  assert.equal(sql(`SELECT content FROM repairs WHERE id=${repair} AND work_order_id=${order_id} AND repaired_on='2027-04-02' AND amount_yen=900000`), revise.content)
  for (const filters of [{}, { kind: '1' }, { facility_id: '1' }]) {
    const body = await open(filters, viewer)
    totals(body, 0, 400000, 400000, 0)
    const rows = accounts(body, id)
    assert.equal(rows.length, 1)
    assert.match(text(rows[0]), /400,000.*400,000/)
    assert.ok(rows[0].includes(`selected=${id}`))
  }
  const excluded = await open({ kind: '2' })
  totals(excluded, 0, 0, 0, 0)
  assert.deepEqual(accounts(excluded, id), [])
  totals(await open({ year: '2027' }), 0, 500000, 0, 500000)
  await register({ ...pay, year: '2027', amount: '500000', date: '2027-04-10' })
  const payment_id = sql(`SELECT id FROM contract_payments WHERE contract_id=${id} AND year=2027`)
  await invalid({ ...pay, action: 'correct', payment_id, amount: '0', reason: '年度訂正' }, '完済年度への0円支払移動')
  totals(await open({ year: '2027' }), 0, 500000, 500000, 0)

  // 発注と同じ費用だけを単独修繕から外し、無関係な修繕は修繕日に残す。
  sql(`INSERT INTO repairs(id,facility_id,repaired_on,amount_yen,target_name,reason,content,facility_name,
    department_id_at_event,department_name_at_event,type_unset_at_event,snapshot_source,record_status,created_by,created_at,version)
    VALUES (11,1,'2027-03-31',1234,'単独の門','老朽化','塗装','公園1',1,'公園課',1,'historical','active',1,'fixture',1),
    (12,2,'2027-04-01',2345,'単独の柵','腐食','交換','公園2',1,'公園課',1,'historical','active',1,'fixture',1),
    (13,2,'2027-03-31',70000,'園路舗装','破損','補修','公園2',1,'公園課',1,'historical','active',1,'fixture',1),
    (14,3,'2027-03-31',88000,'別課修繕','破損','補修','別課公園',2,'別課',1,'historical','active',1,'fixture',1)`)
  sql("DELETE FROM feature_limits WHERE feature='budget'")
  sql(`INSERT INTO budget_modes(domain,department_id,fiscal_year,item_code,mode,created_by,created_at) VALUES
    ('park',1,2026,'repair','lump_sum',1,'fixture'),('park',1,2027,'repair','lump_sum',1,'fixture')`)
  const before = await actual(2026, 471234, 3)
  assert.match(before, /園路舗装/)
  assert.doesNotMatch(before, /別課修繕/)
  const next = await actual(2027, 502345, 2)
  assert.match(next, /単独の柵/)
  assert.ok(next.includes(`selected=${id}`))
  const single = { ...plan, service: '園路改修', targets: JSON.stringify([target('2')]), orders: JSON.stringify([job('2', 'B01')]), years: years('70000') }
  const blank = await staff(page, await form({ ...single, orders: JSON.stringify([{ ...job('2', 'B01'), title: '  ' }]) }))
  assert.equal(JSON.parse(blank.body).field, 'orders.0.title')
  const road = await register(single)
  const roadOrder = orderId(road, 2)
  const links = repair_id => JSON.stringify([{ order_id: roadOrder, facility_id: '2', repair_id }])
  const link = { ...ordered, action: 'order', contract_id: road, years: single.years, links: links('13'), confirm_link: '1', reason: '同一工事を確認' }
  await invalid(link, '修繕訂正資格なしで関連付け', denied)
  grant(2, 2026)
  sql('UPDATE repairs SET department_name_at_event=NULL WHERE id=13')
  assert.match(await open({ selected: road }), /data-source="現在の所管：所管名不明 #1" data-amount="70000"/)
  await invalid({ ...link, links: links('14') }, '別所管の修繕', [403, 404, 422])
  await invalid({ ...link, confirm_link: '' }, '計上元の切替未確認')
  totals(await open({ kind: '2' }), 70000, 0, 0, 0)
  await actual(2026, 471234, 3)
  await register(link)
  const after = await actual(2026, 401234, 2)
  assert.match(after, /単独の門/)
  assert.doesNotMatch(after, /園路舗装/)
  await register({ ...complete, contract_id: road, order_id: roadOrder, content: '園路の再舗装' })
  assert.equal(sql(`SELECT content FROM repairs WHERE id=13 AND work_order_id=${roadOrder}`), '園路の再舗装')
  await register({ ...pay, contract_id: road, amount: '30000' })
  await actual(2026, 431234, 3)

  const stop = await register({ ...single, ...ordered, service: '花壇改修', orders: JSON.stringify([job('2', 'C01')]) })
  await register({ ...pay, contract_id: stop, amount: '10000' })
  const settle = amount => ({ action: 'cancel', contract_id: stop, date: '2027-04-02', reason: '一部精算', settlements: JSON.stringify([{ year: '2026', amount }]) })
  await invalid(settle('9999'), '精算額が既払未満')
  await register(settle('25000'))
  totals(await open({ kind: '2' }), 0, 95000, 40000, 55000)
  await invalid({ ...complete, contract_id: stop, order_id: orderId(stop, 2) }, '中止後の完了', [409, 422])
  await register({ ...pay, contract_id: stop, date: '2027-04-03', amount: '15000' })
  totals(await open({ kind: '2' }), 0, 95000, 55000, 40000)
  assert.equal(sql('SELECT count(*) FROM repairs'), '5')

  const bundle = await register({ ...single, ...ordered, service: '合同改修', years: years('345678'),
    targets: JSON.stringify([target('1'), target('2')]), orders: JSON.stringify([job('1', 'D01'), job('2', 'D02')]) })
  for (const facility of [1, 2]) {
    await register({ ...complete, contract_id: bundle, order_id: orderId(bundle, facility), content: `合同作業${facility}` })
  }
  const partial = await form({ ...pay, contract_id: bundle, amount: '12345' })
  await save(partial)
  totals(await open({ kind: 'mixed' }), 0, 345678, 12345, 333333)
  const bundled = await bundleRepairs()
  assert.deepEqual(bundled.map(row => row.facility_id).sort(), [1, 2])
  for (const row of bundled) {
    assert.equal(row.content, `合同作業${row.facility_id}`)
    assert.equal(row.amount_yen, null)
    assert.equal(row.unallocated, true)
    assert.equal(new URL(row.project_url, 'http://localhost').searchParams.get('selected'), bundle)
  }
  checks++
  await actual(2026, 468579, 6)
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  const restricted = await open({ facility_id: '1' })
  totals(restricted, 0, 400000, 400000, 0)
  assert.doesNotMatch(restricted, /合同改修|345,678|合同作業2/)
  await reject(staff(page, partial), '一部移管後に支払を再送')
  const visible = await bundleRepairs()
  assert.equal(visible.length, 1)
  assert.equal(visible[0].content, '合同作業1')
  assert.equal(visible[0].amount_yen, null)
  assert.ok(!visible[0].project_url && !visible[0].work_order_id)
  checks++
  await actual(2026, 401234, 2)
  // 片方の年度だけをゼロにしても計上元は戻さない。全年度ゼロへの再精算でのみ戻す。
  const existing = order_id => JSON.stringify([{ order_id, facility_id: '1', repair_id: '11' }])
  const linked = { ...plan, ...ordered, orders: JSON.stringify([job('1', 'E01')]),
    links: existing(''), confirm_link: '1', reason: '門の修繕を含む' }
  const gate = await register(linked)
  const gateOrder = orderId(gate)
  const zeros = (contract_id, amount = '0') => ({ action: 'cancel', contract_id, date: '2027-04-03',
    settlements: JSON.stringify([{ year: '2026', amount: '0' }, { year: '2027', amount }]), reason: '工事範囲から除外' })
  await register(zeros(gate, '100'))
  assert.equal(sql('SELECT work_order_id FROM repairs WHERE id=11'), gateOrder)
  await actual(2026, 400000, 1)
  sql("DELETE FROM repair_grants WHERE facility_id=1 AND fiscal_year=2026 AND operation='correct'")
  await invalid(zeros(gate), '再精算による修繕復帰の資格なし', [403])
  assert.equal(sql(`SELECT ordered FROM contract_years WHERE contract_id=${gate} AND year=2027`), '100')
  grant(1, 2026)
  const restore = await form(zeros(gate))
  await save(restore)
  await save(restore)
  assert.equal(sql(`SELECT count(*) FROM contract_history WHERE contract_id=${gate} AND action='案件中止'`), '1')
  assert.equal(sql(`SELECT count(*) FROM audit_events WHERE action='repair.correct' AND target_id=11
    AND json_extract(details,'$.before.work_order_id')=${gateOrder} AND json_type(details,'$.after.work_order_id')='null'`), '1')
  assert.equal(sql('SELECT version FROM repairs WHERE id=11 AND work_order_id IS NULL AND amount_yen=1234'), '3')
  await actual(2026, 401234, 2)

  // 旧版で中止済みの行は、同額での再精算を復帰時の一度だけ受け付ける。
  sql(`UPDATE repairs SET work_order_id=${gateOrder},version=version+1 WHERE id=11`)
  assert.match(await open({ selected: gate }), /data-action="cancel"/)
  await register(zeros(gate))
  await invalid(zeros(gate), '復帰後の同額再精算')
  await actual(2026, 401234, 2)

  // 設備付き修繕は対象設備だけで候補に出し、直接送信でも別設備や設備なしを拒否する。
  sql("UPDATE repairs SET equipment_id=2,equipment_name='西ベンチ',version=version+1 WHERE id=11")
  const bench = { ...linked, orders: JSON.stringify([job('1', 'E02')]), targets: JSON.stringify([target('1', '1')]) }
  await invalid(bench, '別設備の修繕を発注時に関連付け')
  const east = await register({ ...bench, links: '[]' })
  assert.doesNotMatch(await open({ selected: east }), /data-action="link"/)
  const attach = contract_id => ({ action: 'link', contract_id, links: existing(orderId(contract_id)), confirm_link: '1', reason: '設備照合' })
  await invalid(attach(east), '別設備の修繕を追加')
  const parkOnly = await register({ ...plan, ...ordered, targets: JSON.stringify([target('1')]), orders: JSON.stringify([job('1', 'E03')]) })
  await invalid(attach(parkOnly), '設備なしの工事に設備付き修繕を追加')
  const parkOrder = orderId(parkOnly)
  await register({ ...complete, contract_id: parkOnly, order_id: parkOrder })
  sql(`UPDATE repairs SET record_status='void',voided_at='2027-04-01',void_reason='重複' WHERE work_order_id=${parkOrder}`)
  await register({ ...change, contract_id: parkOnly })
  await register(zeros(parkOnly))
  assert.equal(sql(`SELECT record_status||':'||amount_yen FROM repairs WHERE work_order_id=${parkOrder}`), 'void:1000000')
  const west = await register({ ...plan, ...ordered, orders: JSON.stringify([job('1', 'E04')]) })
  assert.match(await open({ selected: west }), /data-action="link"/)
  await register(attach(west))
  await register(zeros(west))
  assert.equal(sql('SELECT equipment_id FROM repairs WHERE id=11 AND work_order_id IS NULL'), '2')
  await actual(2026, 401234, 2)
  const repairsPage = 'repairs&domain=park'
  const tokens = (await staff(repairsPage)).body
  const edit = { csrf: hidden(tokens, 'csrf'), key: hidden(tokens, 'key'), action: 'preview', operation: 'correct',
    facility_id: '1', repair_id: '11', version: sql('SELECT version FROM repairs WHERE id=11'), change_reason: '原票照合',
    equipment_id: '2', repaired_on: '2027-03-31', target_name: '西ベンチ', reason: '老朽化', content: '塗装', amount_yen: '1235' }
  assert.equal((await staff(repairsPage, edit)).status, 200)

  sql("UPDATE equipments SET status='retired',retired_on='2027-03-31',version=version+1 WHERE id=1")
  const retired = { ...complete, contract_id: east, order_id: orderId(east) }
  const late = await staff(page, await form({ ...retired, completed_on: '2027-04-01' }))
  assert.equal(late.status, 422)
  assert.equal(JSON.parse(late.body).field, 'completed_on')
  await register(retired)
  assert.equal(sql(`SELECT equipment_id FROM repairs WHERE work_order_id=${retired.order_id} AND repaired_on='2027-03-31'`), '1')
  await register(zeros(east))
  assert.equal(sql(`SELECT amount_yen FROM repairs WHERE work_order_id=${retired.order_id}`), '0')
  await actual(2026, 401234, 2)
  console.log(`projects: ${checks} 件検証`)
} finally {
  await app.dispose()
}
