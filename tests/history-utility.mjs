import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(1, 2)
const { sql, actors: [{ request }] } = app
const page = 'history-import&domain=park&department_id=1&kind=utility'
const header = '移行元履歴ID,台帳ID,版,操作,料金種別,契約ID,対象月,確認済み検針日,使用量状態,使用量,料金'
const old = 'A,1,1,登録,electricity,1,2026-03,2026-03-14,measured,1.25,100'
const changed = 'B,1,1,登録,electricity,2,2026-03,2026-03-15,unknown,,50'
const april = 'C,1,1,登録,electricity,2,2026-04,2026-04-01,measured,0,0'
const water = 'D,1,1,登録,water,4,2026-03,2026-03-10,no_bill,,'
const rows = [header, old, changed, april, water].join('\n')
const count = () => sql(`SELECT (SELECT count(*) FROM utility_records) || ':' ||
  (SELECT count(*) FROM history_import_links) || ':' || (SELECT count(*) FROM audit_events WHERE action='utility.record')`)
let checks = 0
async function post(action, csv, expected = 200, key = '', route = page) {
  const csrf = hidden((await request(route)).body, 'csrf')
  const result = await request(route, { csrf, action, csv, key })
  assert.equal(result.status, expected, result.body)
  checks++
  return result.body
}
try {
  sql(`INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture'),
    ('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("INSERT INTO user_department_roles VALUES (1,1,'facility','staff')")
  sql(`INSERT INTO facilities(domain,department_id,name,search_name,created_by,created_at)
    VALUES ('facility',1,'会館','会館',1,'2025-01-01')`)
  sql("UPDATE repair_facility_history SET effective_from='2025-01-01'")
  sql("UPDATE history_import_grants SET allowed=1 WHERE user_id=1 AND feature='utility'")
  sql(`INSERT INTO utility_contracts(id,facility_id,utility_type,manager,effective_from,effective_to,created_by,created_at) VALUES
    (1,1,'electricity','旧管理者','2025-01-01','2026-03-15',1,'fixture'),
    (2,1,'electricity','新管理者','2026-03-15',NULL,1,'fixture'),
    (3,2,'electricity','別公園','2025-01-01',NULL,1,'fixture'),
    (4,1,'water','水道管理者','2025-01-01',NULL,1,'fixture'),
    (5,3,'water','会館管理者','2000-01-01',NULL,1,'fixture')`)
  sql(`INSERT INTO utility_readings(contract_id,billing_ym,reading_date,version,updated_by,updated_at) VALUES
    (1,'2026-03','2026-03-14',1,1,'fixture'),(2,'2026-03','2026-03-15',1,1,'fixture'),
    (3,'2026-03','2026-03-14',1,1,'fixture'),(4,'2026-03','2026-03-10',1,1,'fixture'),
    (2,'2026-04','2026-04-01',1,1,'fixture'),(5,'2000-03','2000-03-01',1,1,'fixture')`)

  await post('preview', rows, 403)
  sql('UPDATE utility_batch_grants SET allowed=1 WHERE user_id=1')
  for (const invalid of [
    old.replace('electricity', 'water'), old.replace('electricity,1', 'electricity,3'),
    april.replace('electricity,2', 'electricity,1'), old.replace('03-14', '03-15'), old.replace('2026-03,', '2026-04,'), old.replaceAll('2026-03', '2026-02'),
    old.replace('1.25', '-1'), changed.replace('unknown,,', 'unknown,0,'), water + '0',
    old.replace('登録', '取消'),
  ]) await post('preview', [header, invalid].join('\n'), 422)
  await post('preview', [header, old, old.replace('A,', 'E,')].join('\n'), 422)
  const preview = await post('preview', rows)
  assert.match(preview, /旧管理者/)
  assert.match(preview, /新管理者/)
  assert.equal(count(), '0:0:0')
  sql('UPDATE utility_readings SET version=version+1 WHERE contract_id=1')
  await post('save', rows, 409, hidden(preview, 'key'))
  assert.equal(count(), '0:0:0')
  const key = hidden(await post('preview', rows), 'key')
  await post('save', rows, 200, key)
  await post('save', rows, 200, key)
  await post('save', rows, 200, hidden(await post('preview', rows), 'key'))
  await post('preview', [header, old.replace('A,', 'E,')].join('\n'), 422)
  assert.equal(count(), '4:4:4')
  assert.equal(sql(`SELECT count(*) FROM history_import_links l JOIN utility_records r ON r.id=l.target_id
    WHERE l.source_id='D' AND r.usage_state='no_bill' AND r.amount_yen IS NULL AND r.usage_amount IS NULL`), '1')
  for (const category of ['all', 'unset']) {
    const summary = await request('utility-summary&domain=park&department_id=1&year=2026&category=' + category)
    assert.equal(summary.status, 200)
    for (const [period, amount, usage] of [['ym="2026-03"', 150, 1.25], ['year="2025"', 150, 1.25],
      ['ym="2026-04"', 0, 0], ['year="2026"', 0, 0]]) {
      assert.ok(summary.body.includes(`data-${period} data-metric="amount_yen">${amount}</span>`))
      assert.ok(summary.body.includes(`data-${period} data-metric="usage_amount">${usage}</span>`))
      checks++
    }
  }

  const hall = page.replace('domain=park', 'domain=facility')
  const confirmed = header + ',当時情報の根拠,原資料参照番号,当時所管名,当時種別名\n' +
    'F,3,1,登録,water,5,2000-03,2000-03-01,measured,10,20,confirmed,架空1,旧所管,旧種別'
  const missing = header + '\n' + confirmed.split('\n')[1].split(',confirmed')[0]
  const noSource = await post('preview', missing, 200, '', hall)
  assert.match(noSource, /所管不明/)
  assert.match(noSource, /種別不明/)
  await post('cancel', missing, 303, hidden(noSource, 'key'), hall)
  await post('save', missing, 409, hidden(noSource, 'key'), hall)
  assert.equal(count(), '4:4:4')
  const grant = 'INSERT INTO utility_confirmation_grants(user_id,department_id,facility_id,fiscal_year) VALUES(1,1,3,1999)'
  sql(grant.replace('1999', '2000'))
  await post('preview', confirmed, 403, '', hall)
  sql(grant)
  await post('preview', confirmed.replace('架空1', ''), 422, '', hall)
  const first = hidden(await post('preview', confirmed, 200, '', hall), 'key')
  sql('DELETE FROM utility_confirmation_grants')
  sql(grant)
  await post('save', confirmed, 409, first, hall)
  const second = hidden(await post('preview', confirmed, 200, '', hall), 'key')
  await post('save', confirmed, 200, second, hall)
  assert.equal(sql(`SELECT confirmation_reference FROM utility_records WHERE confirmed_by=1 AND
    department_name_at_event='旧所管' AND type_name_at_event='旧種別' AND snapshot_source='confirmed'`), '架空1')
  sql('DELETE FROM utility_confirmation_grants')
  await post('preview', confirmed, 403, '', hall)
  await post('save', confirmed, 403, second, hall)
  assert.equal(count(), '5:5:5')
  console.log(`history-utility: ${checks} 件検証`)
} finally {
  await app.dispose()
}
