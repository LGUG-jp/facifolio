import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 3)
const { sql, actors: [{ request }, { request: other }] } = app
const page = 'utility-batch&domain=park'
const facilities = 'utility-batch&domain=facility'
const march = { department_id: '1', billing_ym: '2026-03', utility_type: 'electricity' }
const open = (params = march, route = page, actor = request) => actor(`${route}&${new URLSearchParams(params)}`)
const key = () => randomBytes(16).toString('hex')
const counts = () => sql(`SELECT (SELECT count(*) FROM utility_records) || ':' || (SELECT count(*) FROM utility_batches)
  || ':' || (SELECT count(*) FROM audit_events WHERE action='utility.record') || ':' ||
  (SELECT count(*) FROM audit_events WHERE action='utility.batch_create')`)
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
function row(body, contract, facility, date, fields = {}) {
  const revision = body.match(new RegExp(`data-contract-key="${contract}"[^>]*data-estimate-revision="([a-f0-9]+)"`))?.[1]
  assert.ok(revision, `契約 ${contract} の当時情報`)
  return { contract_key: String(contract), facility_id: String(facility), reading_date: date, version: '1',
    facility_version: '1', estimate_revision: revision, source: 'historical', usage_state: 'measured',
    usage_amount: '0', amount_yen: '0', ...fields }
}
const input = (body, rows, params = march) => ({ ...params, csrf: hidden(body, 'csrf'), key: key(),
  revision: hidden(body, 'revision'), rows: JSON.stringify(rows) })
const preview = (form, route = page) => request(route, { ...form, action: 'preview' })
const save = (form, route = page) => request(route, { ...form, action: 'save' })
async function accepted(response, field, count) {
  const result = await response
  assert.equal(result.status, 200, result.body)
  assert.equal(JSON.parse(result.body)[field], count)
  checks++
}
try {
  sql(`INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture'),
    ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET name='公園1',search_name='公園1' WHERE id=2")
  sql("UPDATE facilities SET department_id=2 WHERE id=3")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'公園1','公園1',1,'2025-01-01')`)
  sql("UPDATE repair_facility_history SET effective_from='2025-01-01'")
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff')")
  sql(`INSERT INTO utility_contracts(id,facility_id,utility_type,manager,effective_from,effective_to,created_by,created_at) VALUES
    (1,1,'electricity','旧管理者','2025-01-01','2026-03-15',1,'fixture'),
    (2,1,'electricity','新管理者','2026-03-15',NULL,1,'fixture'),
    (3,2,'electricity','同名公園の契約','2026-03-01',NULL,1,'fixture'),
    (4,1,'water','水道管理者','2025-01-01',NULL,1,'fixture'),
    (5,4,'electricity','施設管理者','2025-01-01',NULL,1,'fixture'),
    (6,1,'electricity','検針未確認','2025-01-01',NULL,1,'fixture'),
    (7,3,'electricity','別所管の契約','2025-01-01',NULL,1,'fixture'),
    (8,1,'electricity','期間外の契約','2025-01-01','2026-03-01',1,'fixture')`)
  sql(`INSERT INTO utility_readings(contract_id,billing_ym,reading_date,version,updated_by,updated_at) VALUES
    (1,'2026-03','2026-03-14',1,1,'fixture'),(2,'2026-03','2026-03-15',1,1,'fixture'),
    (3,'2026-03','2026-03-15',1,1,'fixture'),(4,'2026-03','2026-03-10',1,1,'fixture'),
    (5,'2026-03','2026-03-10',1,1,'fixture'),(7,'2026-03','2026-03-11',1,1,'fixture'),
    (2,'2026-04','2026-04-01',1,1,'fixture')`)
  check((await open()).status === 403 && !(await request('parks')).body.includes('page=utility-batch'), '通常編集だけでは表を開けない')
  sql('UPDATE utility_batch_grants SET allowed=1 WHERE user_id=1')
  const list = await request('parks&department_id=1&id=1&q=公園1')
  check(list.body.includes('page=utility-batch') && (await request('facilities')).body.includes('page=utility-batch'), '両領域の台帳から開ける')
  const { body } = await open({ ...march, id: '1', q: '公園1', layout: '10-42', back_status: 'active' })
  check(body.includes('旧管理者') && body.includes('新管理者') && body.includes('同名公園の契約') && body.includes('検針未確認')
    && !body.includes('data-contract-key="6"') && !/別所管の契約|水道管理者|施設管理者|期間外の契約/.test(body), '対象月の所管・領域・種別と検針日で抽出')
  check([...body.matchAll(/href="([^"]+#detail)"/g)].some(([, href]) => {
    const params = new URL(href.replaceAll('&amp;', '&'), 'http://localhost').searchParams
    return params.get('page') === 'parks' && params.get('q') === '公園1' && params.get('id') === '1'
      && params.get('layout') === '10-42' && params.get('status') === 'active'
  }), '台帳の検索・選択と表示位置に戻れる')
  const old = row(body, 1, 1, '2026-03-14')
  const next = row(body, 2, 1, '2026-03-15', { usage_state: 'unknown', usage_amount: '', amount_yen: '900' })
  const same = row(body, 3, 2, '2026-03-15', { usage_amount: '1.234500', amount_yen: '' })
  const initial = input(body, [old, next, same])
  check((await preview({ ...initial, csrf: 'bad' })).status === 403 && (await save(initial)).status === 409, 'CSRF と確認の省略を拒否')
  for (const change of [{ contract_key: '7' }, { contract_key: '4' }, { facility_id: '2' }, { contract_key: '8' },
    { contract_key: '5', facility_id: '4' }]) {
    const denied = await preview(input(body, [old, { ...next, ...change }]))
    check(denied.status === 404 && !denied.body.includes('別所管の契約'), '登録先の差替えを拒否 ' + JSON.stringify(change))
  }
  for (const rows of [[], Array(51).fill(old), [old, old], [{ ...old, contract_key: '6' }], [{ ...old, version: 1 }],
    [{ ...old, irrelevant: '' }], [{ ...old, usage_amount: '-1' }], [{ ...next, usage_state: 'no_bill' }]]) {
    check((await preview(input(body, rows))).status === 422, '件数・重複・形式・入力値の不正を拒否')
  }
  const invalid = await preview(input(body, [{ ...old, usage_amount: 'x' }, { ...next, amount_yen: '-2' }, same]))
  assert.deepEqual(JSON.parse(invalid.body).latest.errors.map(e => [e.line, e.field]), [[1, 'usage_amount'], [2, 'amount_yen']])
  check(invalid.status === 422 && counts() === '0:0:0:0', '全エラー行と列を返し確認では保存しない')
  await accepted(preview(initial), 'checked', 3)
  check((await save({ ...initial, rows: JSON.stringify([old, next]) })).status === 409 && counts() === '0:0:0:0', '確認後の対象削減を拒否')
  const revoked = { ...initial, key: key() }
  await accepted(preview(revoked), 'checked', 3)
  sql("UPDATE utility_batch_grants SET allowed=0 WHERE user_id=1 AND domain='park'")
  const lost = await save(revoked)
  check(lost.status === 403 && JSON.parse(lost.body).latest === null && counts() === '0:0:0:0', '確認後に失効したら全件拒否し最新値も返さない')
  sql("UPDATE utility_batch_grants SET allowed=1 WHERE user_id=1 AND domain='park'")
  const conflict = { ...initial, key: key() }
  await accepted(preview(conflict), 'checked', 3)
  const csrf = hidden((await other('parks')).body, 'csrf')
  const individual = { ...march, csrf, key: key(), id: '1', contract_key: '2', action: 'reading', version: '1', reading_date: '2026-03-16' }
  assert.equal((await other('utility&domain=park', individual)).status, 303)
  const stale = await save(conflict)
  check(stale.status === 409 && JSON.parse(stale.body).latest.errors[0].latest.reading_date === '2026-03-16'
    && counts() === '0:0:0:0', '検針日が変わると比較用の最新日を示して全件未保存')
  const updated = { ...next, reading_date: '2026-03-16', version: '2' }
  const mixed = input(body, [updated, same])
  await accepted(preview(mixed), 'checked', 2)
  const collision = input(body, [old, updated, same])
  await accepted(preview(collision), 'checked', 3)
  assert.equal((await other('utility&domain=park', { ...individual, action: 'record', version: '2', key: key(),
    usage_state: 'unknown', amount_yen: '872' })).status, 303)
  const duplicate = await save(collision)
  check(duplicate.status === 422 && duplicate.error === 'BUSINESS_DUPLICATE' && JSON.parse(duplicate.body).field === 'row_2_contract_key'
    && counts() === '1:0:1:0' && !(await open()).body.includes('data-contract-key="2"'), '個別登録を保護し、他の2件は未保存')
  check(sql("SELECT count(*) FROM audit_events WHERE action='utility.batch_conflict'") === '3', '確認の省略・対象の変更と検針日の競合を記録')
  sql('UPDATE facilities SET version=2 WHERE id=2')
  const multiple = await save(mixed)
  assert.deepEqual(JSON.parse(multiple.body).latest.errors.map(e => e.reason), ['BUSINESS_DUPLICATE', 'VERSION_CONFLICT'])
  check(multiple.status === 409 && multiple.error === 'VERSION_CONFLICT'
    && sql("SELECT count(*) FROM audit_events WHERE action='utility.batch_conflict'") === '4', '後続の台帳版競合も要求単位で監査')
  same.facility_version = '2'
  const corrected = input(body, [old, same])
  await accepted(preview(corrected), 'checked', 2)
  sql(`CREATE TRIGGER fail_second BEFORE INSERT ON audit_events WHEN NEW.action='utility.record' AND NEW.target_id=3
    BEGIN SELECT RAISE(ABORT,'stop'); END`)
  check((await save(corrected)).status === 500 && counts() === '1:0:1:0', '2件目の監査失敗で1件目もロールバック')
  sql('DROP TRIGGER fail_second')
  const retried = await save(corrected)
  const deniedRetry = JSON.parse(retried.body)
  check(retried.status === 409 && deniedRetry.latest.unsaved && deniedRetry.key !== corrected.key && counts() === '1:0:1:0',
    '取消確定後の再送には未保存と再確認用のキーを返す')
  const final = input(body, [old, same])
  await accepted(preview(final), 'checked', 2)
  await accepted(save(final), 'saved', 2)
  await accepted(save(final), 'saved', 2)
  check(counts() === '3:1:3:1' && (await save({ ...final, rows: JSON.stringify([old]) })).error === 'IDEMPOTENCY_CONFLICT', '再送では同じ件数を返し、別内容の受付を拒否')
  assert.deepEqual(JSON.parse(sql(`SELECT json_group_array(json_array(contract_id,usage_state,usage_amount,amount_yen,created_by) ORDER BY contract_id)
    FROM utility_records`)), [[1, 'measured', '0', 0, 1], [2, 'unknown', null, 872, 2], [3, 'measured', '1.234500', null, 1]])
  const water = { ...march, utility_type: 'water' }
  const waterPage = (await open(water)).body
  const bill = input(waterPage, [row(waterPage, 4, 1, '2026-03-10', { usage_state: 'no_bill', usage_amount: '', amount_yen: '' })], water)
  await accepted(preview(bill), 'checked', 1)
  await accepted(save(bill), 'saved', 1)
  check(sql('SELECT usage_state FROM utility_records WHERE contract_id=4') === 'no_bill' && waterPage.includes('m³'), '水道の請求なしを区別')
  const april = { ...march, billing_ym: '2026-04' }
  const aprilPage = (await open(april)).body
  const aprilForm = input(aprilPage, [row(aprilPage, 2, 1, '2026-04-01', { usage_state: 'unknown', usage_amount: '', amount_yen: '165' })], april)
  await accepted(preview(aprilForm), 'checked', 1)
  await accepted(save(aprilForm), 'saved', 1)
  check(sql("SELECT amount_yen FROM utility_records WHERE contract_id=2 AND billing_ym='2026-04'") === '165', '同じ契約の翌年度は別明細')
  sql('DELETE FROM repair_facility_history WHERE facility_id=4')
  const hall = (await open(march, facilities)).body
  const noHistory = row(hall, 5, 4, '2026-03-10', { source: 'confirmed', confirmation_reference: '架空1',
    department_name_at_event: '旧課', type_name_at_event: '旧分類' })
  check((await preview(input(hall, [noHistory]), facilities)).status === 403, '原資料確認は別資格')
  sql('INSERT INTO utility_confirmation_grants(user_id,department_id,facility_id,fiscal_year) VALUES(1,1,4,2025)')
  noHistory.grant_revision = sql('SELECT revision FROM utility_confirmation_grants')
  const verified = input(hall, [noHistory])
  await accepted(preview(verified, facilities), 'checked', 1)
  await accepted(save(verified, facilities), 'saved', 1)
  sql('DELETE FROM utility_confirmation_grants')
  check((await save(verified, facilities)).status === 403 && sql('SELECT confirmation_reference FROM utility_records WHERE contract_id=5') === '架空1', '施設の原資料確認を保存し、資格失効後は再送不可')
  sql("INSERT INTO feature_limits VALUES ('park','utility',1)")
  check((await save(final)).status === 404 && (await open()).status === 404 && (await open(march, facilities)).status === 200, '機能停止は該当領域だけ')
  sql("DELETE FROM feature_limits WHERE feature='utility'")
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  const moved = await save(final)
  check(moved.status === 404 && JSON.parse(moved.body).latest === null, '移管後は再送の件数も返さない')
  const reduced = { ...final, rows: JSON.stringify([old]) }
  check((await preview(reduced)).status === 404 && (await save(reduced)).status === 404,
    '移管後に対象を減らした再確認・再送でも元の受付状態を開示しない')
  sql("UPDATE utility_batch_grants SET allowed=0 WHERE domain='park'")
  check((await save(bill)).status === 403 && (await open()).status === 403, '一括資格解除後は保存済みの受付も拒否')
  sql("UPDATE utility_batch_grants SET allowed=1,revision=lower(hex(randomblob(16))) WHERE domain='park'")
  check((await save(bill)).status === 409 && counts() === '6:4:6:4', '再付与前の画面を拒否')
  const large = { ...march, billing_ym: '2026-05', utility_type: 'water' }
  sql(`WITH RECURSIVE n(id) AS (VALUES(10) UNION ALL SELECT id+1 FROM n WHERE id<59)
    INSERT INTO utility_contracts(id,facility_id,utility_type,manager,effective_from,created_by,created_at)
    SELECT id,1,'water','管理者'||id,'2026-05-01',1,'fixture' FROM n`)
  sql(`INSERT INTO utility_readings SELECT id,'2026-05','2026-05-31',1,1,'fixture' FROM utility_contracts WHERE id>=10`)
  const many = (await open(large)).body
  const fifty = input(many, Array.from({ length: 50 }, (_, i) => row(many, i + 10, 1, '2026-05-31', { amount_yen: String(i) })), large)
  await accepted(preview(fifty), 'checked', 50)
  await accepted(save(fifty), 'saved', 50)
  check(sql("SELECT count(*) FROM utility_records WHERE billing_ym='2026-05' AND amount_yen=contract_id-10") === '50', '上限50件の契約と料金をすべて照合')
  console.log(`utility-batch: ${checks} 件検証`)
} finally {
  await app.dispose()
}
