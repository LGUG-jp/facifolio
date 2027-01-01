import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(1, 2)
const { sql, actors: [{ request }] } = app
const page = 'history-import&domain=park&department_id=1&kind=repair'
const header = '移行元履歴ID,台帳ID,版,操作,設備ID,日付,対象名,理由,内容,費用,業者ID,変更理由'
const create = 'A,1,1,登録,,2026-03-31,園路,ひび割れ,舗装補修,12000,1,'
const correct = 'A,1,2,訂正,,2026-04-01,園路,ひび割れ,舗装補修,13000,1,日付と費用の誤記'
const cancel = 'A,1,3,取消,,,,,,,,誤登録'
const other = 'B,1,1,登録,1,2026-03-31,柵,破損,部分交換,8000,,'
let checks = 0
function check(actual, expected, label) {
  assert.equal(actual, expected, label)
  checks++
}
try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO vendors(name) VALUES ('架空工務店')")
  sql(`INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.etype.fence','equipment_type','柵')`)
  sql(`INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
    VALUES (1,'柵',1,1,'new',1,'2025-01-01'),(2,'柵',1,1,'new',1,'2025-01-01')`)
  sql("UPDATE history_import_grants SET allowed=1 WHERE user_id=1 AND department_id=1 AND domain='park' AND feature='repair'")
  const csrf = hidden((await request(page)).body, 'csrf')
  async function preview(rows, status = 200) {
    const csv = [header, ...rows].join('\n')
    const result = await request(page, { csrf, csv, action: 'preview' })
    check(result.status, status, rows.join('\n'))
    if (status === 200) return { csrf, csv, action: 'save', key: hidden(result.body, 'key') }
  }
  async function commit(rows) {
    const form = await preview(rows)
    check((await request(page, form)).status, 200, '確定')
    check((await request(page, form)).status, 200, '確定を再送')
  }
  function summary(expected) {
    check(sql(`SELECT count(*) || '/' || coalesce(sum(amount_yen),0) FROM repairs
      WHERE record_status='active'`), expected, '有効明細の件数と合計')
  }

  await preview([create.replace('12000', '-1')], 422)
  await preview([other.replace('登録,1,', '登録,2,')], 404)
  await preview([create, create], 422)
  await preview([create, cancel], 409)
  await preview([create, correct.replace('A,1,', 'A,2,')], 409)
  await preview([create, correct], 403)
  sql(`INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation)
    VALUES (1,1,1,2025,'correct'),(1,1,1,2026,'cancel')`)
  await preview([create, correct], 403)
  sql("INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation) VALUES (1,1,1,2026,'correct')")
  await preview([create, correct.replace('日付と費用の誤記', '')], 422)
  const form = await preview([create, correct, other])
  summary('0/0')
  sql("UPDATE repair_grants SET revision=lower(hex(randomblob(16))) WHERE fiscal_year=2025")
  check((await request(page, form)).status, 409, '資格の版変更')
  summary('0/0')
  await commit([create, correct, other])
  summary('2/21000')
  await preview([create.replace('12000', '12500')], 409)
  check(sql("SELECT equipment_id FROM repairs WHERE target_name='柵'"), '1', '同名設備を台帳と照合')
  check(sql("SELECT repaired_on FROM repairs WHERE version=2"), '2026-04-01', '年度をまたぐ訂正')
  await commit([create, correct, other])
  summary('2/21000')
  await preview([cancel.replace('誤登録', '')], 422)
  await preview([cancel.replace('取消,,', '取消,1,')], 422)
  await commit([cancel])
  await commit([create, correct, cancel, other])
  await preview([correct.replace(',2,訂正', ',4,訂正')], 409)
  summary('1/8000')
  check(sql("SELECT void_reason FROM repairs WHERE version=3 AND record_status='void'"), '誤登録', '論理取消')
  check(sql("SELECT count(*) FROM audit_events WHERE action LIKE 'repair.%'"), '4', '各版を一度だけ記録')
  sql("DELETE FROM repair_grants WHERE fiscal_year=2025")
  await preview([correct], 403)
  sql("DELETE FROM repair_grants WHERE operation='cancel'")
  await preview([cancel], 403)
  sql("UPDATE repairs SET version=2 WHERE target_name='柵'")
  sql("INSERT INTO repair_grants(user_id,department_id,facility_id,fiscal_year,operation) VALUES (1,1,1,2025,'correct')")
  await preview([correct.replace('A,', 'B,')], 409)
  summary('1/8000')
} finally {
  await app.dispose()
}
console.log(`history-repair: ${checks} 件検証`)
