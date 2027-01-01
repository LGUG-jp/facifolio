import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 3)
const { sql, actors: [{ request }, { request: other }, { request: viewer }] } = app
const park = 'utility&domain=park'
const facility = 'utility&domain=facility'
const march = { department_id: '1', id: '1', q: '公園1', billing_ym: '2026-03', utility_type: 'electricity' }
const old = { ...march, contract_key: '1' }
const next = { ...march, contract_key: '2' }
const water = { ...march, contract_key: '3', utility_type: 'water' }
const hall = { ...march, contract_key: '4', id: '4' }
const april = { ...next, billing_ym: '2026-04' }
const key = () => randomBytes(16).toString('hex')
const select = (params, page = park, actor = request) => actor(`${page}&${new URLSearchParams(params)}`)
const editable = body => body.includes('name="usage_state"')
const counts = () => sql(`SELECT (SELECT count(*) FROM utility_records) || ':' ||
  (SELECT count(*) FROM utility_receipts) || ':' || (SELECT count(*) FROM audit_events WHERE action='utility.record')`)
const saved = ({ contract_key, billing_ym }) => JSON.parse(sql(`SELECT json_array(usage_state,usage_amount,amount_yen,
  reading_date,created_by,version,record_status) FROM utility_records WHERE contract_id=${contract_key} AND billing_ym='${billing_ym}'`))
let checks = 0
function check(value, label) {
  assert.ok(value, label)
  checks++
}
try {
  sql(`INSERT INTO template_applications VALUES
    ('park',1,'2026-01-01','setup',1,'fixture'), ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("UPDATE facilities SET name='公園1',search_name='公園1' WHERE id=2")
  sql("UPDATE facilities SET department_id=2,name='別課公園' WHERE id=3")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'公園1','公園1',1,'2025-01-01')`)
  sql("UPDATE repair_facility_history SET effective_from='2025-01-01'")
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff')")
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql(`INSERT INTO utility_contracts(id,facility_id,utility_type,manager,effective_from,effective_to,created_by,created_at) VALUES
    (1,1,'electricity','旧管理者','2025-01-01','2026-03-15',1,'fixture'),
    (2,1,'electricity','新管理者','2026-03-15',NULL,1,'fixture'),
    (3,1,'water','水道管理者','2025-01-01',NULL,1,'fixture'),
    (4,4,'electricity','施設管理者','2025-01-01',NULL,1,'fixture'),
    (5,1,'electricity','未確認管理者','2025-01-01',NULL,1,'fixture')`)
  sql(`INSERT INTO utility_readings(contract_id,billing_ym,reading_date,version,updated_by,updated_at) VALUES
    (1,'2026-03','2026-03-14',1,1,'fixture'), (2,'2026-03','2026-03-15',1,1,'fixture'),
    (3,'2026-03','2026-03-14',1,1,'fixture'), (4,'2026-03','2026-03-14',1,1,'fixture'),
    (2,'2026-04','2026-04-01',1,1,'fixture'), (2,'2027-03','2027-03-15',1,1,'fixture'),
    (2,'2027-04','2027-04-01',1,1,'fixture')`)
  const list = await select(march)
  const selected = await select(old)
  check(list.body.includes('新規契約を登録') && !list.body.includes('id="billing"')
    && selected.body.includes('月別明細を登録') && !selected.body.includes('id="manager"')
    && selected.body.includes('aria-current="true"'), '契約の新規登録と選択した契約の明細入力を分離')
  check(list.status === 200 && !editable(list.body) && selected.status === 200 && editable(selected.body)
    && selected.body.includes('kWh') && selected.body.includes('旧管理者'), '電気の対象を選ぶまで入力不可')
  check((await select(water)).body.includes('m³') && editable((await select(hall, facility)).body), '水道の単位と施設領域の入力')
  const csrf = hidden(selected.body, 'csrf')
  const otherCsrf = hidden((await select(next, park, other)).body, 'csrf')
  const viewerCsrf = hidden((await viewer('parks')).body, 'csrf')
  const usage = '0.' + '1'.repeat(98)
  const record = (params, fields = {}) => ({ ...params, action: 'record', csrf, key: key(), version: '1',
    reading_date: '2026-03-14', usage_state: 'measured', usage_amount: usage, amount_yen: '', ...fields })
  const first = record(old)
  check((await request(park, { ...first, csrf: 'bad' })).status === 403, 'CSRF 不一致')
  check(!editable((await select(old, park, viewer)).body) && (await viewer(park, { ...first, csrf: viewerCsrf })).status === 403,
    '閲覧者は明細未登録でも直接登録不可')
  for (const fields of [{ usage_state: '' }, { usage_state: 'other' }, { usage_amount: '' }, { usage_amount: '-1' },
    { usage_amount: '1e3' }, { usage_amount: '1.2.3' }, { usage_amount: usage + '2' }, { usage_state: 'unknown', usage_amount: '0' },
    { usage_state: 'no_bill' }, { usage_state: 'no_bill', usage_amount: '', amount_yen: '0' }, { amount_yen: '-1' },
    { amount_yen: '0.5' }, { amount_yen: '9223372036854775808' }, { billing_ym: '2026-13' }, { reading_date: '2026-03-32' }]) {
    check((await request(park, record(old, fields))).status === 422, '入力拒否 ' + JSON.stringify(fields))
  }
  for (const fields of [{ id: '2' }, { contract_key: '3' }, { contract_key: '4' }, { contract_key: '5' },
    { billing_ym: '2026-04', reading_date: '2026-04-01' }, { billing_ym: '2025-03', reading_date: '2025-03-14' }]) {
    check((await request(park, record(old, fields))).status === 422, '台帳・種別・契約期間・未確認月を照合 ' + JSON.stringify(fields))
  }
  check((await request(park, record(hall))).status === 404 && (await request(park, record(old, { id: '3', department_id: '2' }))).status === 404,
    '領域違い・権限外の直接指定を拒否')
  sql(`CREATE TRIGGER fail_record BEFORE INSERT ON audit_events WHEN NEW.action='utility.record'
    BEGIN SELECT RAISE(ABORT,'stop'); END`)
  check((await request(park, first)).status === 500 && counts() === '0:0:0', '監査失敗時は明細・受付も取り消す')
  sql('DROP TRIGGER fail_record')
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  const before = (await request('domain-settings')).body
  const result = await request(park, first)
  assert.equal(result.status, 303)
  const stop = { action: 'feature', domain: 'park', department_id: '1', feature: 'utility', enabled: '0',
    reason: '架空停止', confirm: '1', csrf, revision: hidden(before, 'revision') }
  check((await request('domain-settings', stop)).status === 409, '明細登録前の影響確認で機能停止できない')
  const target = new URL(result.location, 'http://localhost')
  const detail = await request(target.search.slice('?page='.length))
  const back = [...detail.body.matchAll(/href="([^"]+#detail)"/g)].some(([, href]) => {
    const params = new URL(href.replaceAll('&amp;', '&'), target).searchParams
    return params.get('page') === 'parks' && params.get('department_id') === '1' && params.get('id') === '1' && params.get('q') === march.q
  })
  check(detail.status === 200 && detail.body.includes(usage) && !editable(detail.body)
    && target.searchParams.get('contract_key') === old.contract_key && back,
  '再試行後は選択した契約に戻り、小数を丸めず表示し元の台帳検索に復帰可能')
  assert.deepEqual(saved(old), ['measured', usage, null, '2026-03-14', 1, 1, 'active'])
  check((await request(park, first)).status === 303 && counts() === '1:1:1', '同じ受付の再送では監査も一度だけ')
  for (const fields of [{ usage_amount: '0' }, { amount_yen: '0' }, { usage_state: 'unknown', usage_amount: '' }, { action: 'reading' }]) {
    const conflict = await request(park, { ...first, ...fields })
    check(conflict.status === 409 && conflict.error === 'IDEMPOTENCY_CONFLICT', '同じ受付の内容変更 ' + JSON.stringify(fields))
  }
  const duplicate = await request(park, record(old, { amount_yen: '500' }))
  check(duplicate.status === 422 && duplicate.error === 'BUSINESS_DUPLICATE' && counts() === '1:1:1', '別受付の登録済み月は業務重複')
  const reading = (params, reading_date) => ({ ...params, csrf: otherCsrf, action: 'reading', key: key(), reading_date, version: '1' })
  check((await other(park, reading(old, '2026-03-13'))).status === 409
    && sql("SELECT count(*) FROM utility_readings WHERE contract_id=1 AND reading_date='2026-03-14' AND version=1") === '1',
  '登録後に検針日を変更できない')
  const stale = record(next, { reading_date: '2026-03-15', usage_state: 'unknown', amount_yen: '871' })
  delete stale.usage_amount
  assert.equal((await other(park, reading(next, '2026-03-16'))).status, 303)
  for (const fields of [{ reading_date: '2026-03-16' }, { version: '2' }]) {
    check((await request(park, { ...stale, ...fields })).status === 409 && counts() === '1:2:1', '検針版と表示日の片方だけが古くても競合 ' + JSON.stringify(fields))
  }
  const log = readFileSync(join(app.root, 'logs', 'security.log'), 'utf8')
  check(log.includes('utility.record:VERSION_CONFLICT') && log.includes('utility.reading:VERSION_CONFLICT')
    && !log.includes(stale.key), '競合拒否を操作別に追跡でき、受付キーを残さない')
  const current = { ...stale, reading_date: '2026-03-16', version: '2', key: key() }
  check((await request(park, current)).status === 303 && (await select(next)).body.includes('871'), '同月の新契約に使用量不明・料金ありを登録')
  assert.deepEqual(saved(next), ['unknown', null, 871, '2026-03-16', 1, 1, 'active'])
  check((await request(park, record(water, { usage_amount: '0', amount_yen: '0' }))).status === 303, '水道で実測ゼロ・0 円')
  assert.deepEqual(saved(water), ['measured', '0', 0, '2026-03-14', 1, 1, 'active'])
  const noBill = record(hall, { usage_state: 'no_bill', usage_amount: '' })
  check((await request(facility, noBill)).status === 303
    && (await select(hall, facility)).body.includes('請求なし'), '同名施設に請求なしを登録')
  delete noBill.usage_amount
  delete noBill.amount_yen
  check((await request(facility, noBill)).status === 303, '請求なしは非活性の両欄を省いても空欄と同じ受付で再送できる')
  assert.deepEqual(saved(hall), ['no_bill', null, null, '2026-03-14', 1, 1, 'active'])
  const waterDetail = (await select(water)).body
  check(waterDetail.includes('0 m³') && waterDetail.includes('料金：0 円')
    && detail.body.includes('料金：未入力'), '実測 0、0 円と未入力料金を表示で区別')
  const entries = [record(april, { reading_date: '2026-04-01', usage_amount: '4.1' }),
    record(april, { reading_date: '2026-04-01', usage_amount: '4.2', csrf: otherCsrf })]
  const results = await Promise.all([request(park, entries[0]), other(park, entries[1])])
  const winner = results.findIndex(r => r.status === 303)
  check(winner >= 0 && results[1 - winner].status === 422 && results[1 - winner].error === 'BUSINESS_DUPLICATE',
    '年度替わりの同一契約月を別接続で同時登録して一方だけ成功')
  check((await app.actors[winner].request(park, entries[winner])).status === 303 && counts() === '5:6:5', '勝者の再送も受付・監査を増やさない')
  assert.deepEqual(saved(april), ['measured', entries[winner].usage_amount, null, '2026-04-01', winner + 1, 1, 'active'])
  // 所管・種別の履歴は修繕のほかに、点検と分類変更からも参照できる。
  sql('DELETE FROM repair_facility_history WHERE facility_id=1')
  sql('DELETE FROM inspection_department_history WHERE facility_id=1')
  sql('DELETE FROM classification_history WHERE facility_id=1')
  const year = { ...next, billing_ym: '2027-03' }
  check((await request(park, record(year, { reading_date: '2027-03-15', usage_amount: '3.7', source: 'unknown' }))).status === 303,
    '翌年同月は別明細')
  assert.deepEqual(saved(year), ['measured', '3.7', null, '2027-03-15', 1, 1, 'active'])
  check(sql(`SELECT count(*) FROM utility_records WHERE billing_ym='2027-03' AND snapshot_source='unknown'
    AND department_id_at_event IS NULL AND type_id_at_event IS NULL`) === '1'
    && (await select(year)).body.includes('所管または種別が不明'), '履歴のない検針日は現在の所管や種別を流用しない')
  assert.deepEqual(saved(next), ['unknown', null, 871, '2026-03-16', 1, 1, 'active'])
  const pending = record({ ...april, billing_ym: '2027-04' }, { reading_date: '2027-04-01' })
  check(editable((await select({ ...april, billing_ym: pending.billing_ym })).body), '権限変更前に未登録月を選択')
  const impact = (await request('domain-settings')).body
  check(impact.split('光熱費契約 4件').length === 5 && impact.split('光熱費明細 5件').length === 5,
    '公園の台帳・光熱費の全庁・部署別影響件数は複数月でも契約を重複計上しない')
  sql("INSERT INTO feature_limits VALUES ('park','utility',1)")
  check((await request(park, pending)).status === 404 && (await request(park, first)).status === 404
    && (await select(hall, facility)).status === 200, '利用停止後は新規・再送を拒否し他領域は維持')
  sql("DELETE FROM feature_limits WHERE feature='utility'")
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=1 AND domain='park'")
  const readOnly = await select(old)
  check(readOnly.status === 200 && readOnly.body.includes(usage) && !editable(readOnly.body)
    && (await request(park, pending)).status === 403 && (await request(park, first)).status === 403, '降格後は閲覧のみで未登録月・再送とも拒否')
  sql("UPDATE facilities SET name='移管先公園',department_id=2 WHERE id=1")
  const denied = await select(old)
  check(denied.status === 404 && !denied.body.includes(usage) && (await request(park, first)).status === 404,
    '移管後は当時の所管で明細を閲覧・再送できない')
  check(sql(`SELECT count(*) FROM utility_records WHERE contract_id=1 AND facility_id=1 AND utility_type='electricity'
    AND facility_name='公園1' AND manager='旧管理者' AND department_id_at_event=1 AND department_name_at_event='公園課'
    AND type_unset_at_event=1 AND snapshot_source='historical'`) === '1' && counts() === '6:7:6', '移管前の所管・種別未設定・管理主体と監査を保持')
  assert.deepEqual(saved(old), ['measured', usage, null, '2026-03-14', 1, 1, 'active'])
  console.log(`utility-records: ${checks} 件検証`)
} finally {
  await app.dispose()
}
