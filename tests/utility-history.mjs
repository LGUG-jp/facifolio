import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 1)
const { sql, actors: [, { request }] } = app
const page = 'utility&domain=park'
const target = { department_id: '1', id: '1', utility_type: 'electricity', contract_key: '1' }
const detail = async billing_ym => {
  const response = await request(`${page}&${new URLSearchParams({ ...target, billing_ym })}`)
  assert.equal(response.status, 200)
  return response.body
}
const post = async fields => (await request(page, fields)).status
const grant = year => sql(`INSERT INTO utility_confirmation_grants(user_id,department_id,facility_id,fiscal_year)
  VALUES (2,1,1,${year})`)
const revoke = () => sql('DELETE FROM utility_confirmation_grants WHERE user_id=2 AND fiscal_year=2025')
const snapshot = month => JSON.parse(sql(`SELECT json_array(snapshot_source,department_id_at_event,department_name_at_event,
  type_id_at_event,type_name_at_event,type_unset_at_event,confirmation_reference,confirmed_by,created_by)
  FROM utility_records WHERE billing_ym='${month}'`))
let checks = 0
function check(value, label) {
  assert.ok(value, label)
  checks++
}
try {
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql(`INSERT INTO utility_contracts(id,facility_id,utility_type,manager,effective_from,created_by,created_at)
    VALUES (1,1,'electricity','架空管理者','2025-01-01',1,'fixture')`)
  sql(`INSERT INTO utility_readings(contract_id,billing_ym,reading_date,version,updated_by,updated_at) VALUES
    (1,'2025-12','2025-12-31',1,1,'fixture'), (1,'2026-01','2026-01-31',1,1,'fixture'),
    (1,'2026-02','2026-02-28',1,1,'fixture'), (1,'2026-03','2026-03-31',1,1,'fixture')`)
  // 12 月は両方不明。1 月から種別未設定が判明し、所管は 4 月以降の履歴しかない。
  sql('DELETE FROM repair_facility_history WHERE facility_id=1')
  sql('DELETE FROM classification_history WHERE facility_id=1')
  sql("INSERT INTO classification_history(facility_id,recorded_at) VALUES (1,'2026-01-01')")
  sql('DELETE FROM inspection_department_history WHERE facility_id=1')
  sql(`INSERT INTO inspection_department_history VALUES (1,'2026-04-01',1,'旧緑地課'),(1,'2026-05-01',1,'公園課')`)
  const january = await detail('2026-01')
  const csrf = hidden(january, 'csrf')
  const record = (reading_date, fields = {}) => ({ ...target, csrf, action: 'record', version: '1',
    key: randomBytes(16).toString('hex'), billing_ym: reading_date.slice(0, 7), reading_date,
    usage_state: 'measured', usage_amount: '8', amount_yen: '90', ...fields })
  const choices = january.match(/<input\b[^>]*name="source"[^>]*>/g) ?? []
  check(['unknown', 'estimated'].every(value => choices.some(tag => tag.includes(`value="${value}"`) && tag.includes('type="radio"')))
    && !choices.some(tag => /\bchecked\b/.test(tag)) && january.includes('旧緑地課'), '履歴不足時は未選択で最古の所管候補を提示')
  check(await post(record('2025-12-31')) === 422 && await post(record('2026-01-31')) === 422,
    '全欠落・部分欠落とも明示選択なしで保存しない')
  check(await post(record('2026-01-31', { source: 'historical' })) === 422, '履歴ありの直接指定を拒否')
  const estimate_revision = hidden(january, 'estimate_revision')
  assert.match(estimate_revision, /^[a-f0-9]{64}$/)
  sql("UPDATE inspection_department_history SET name='変更後の緑地課' WHERE effective_from='2026-04-01'")
  check(await post(record('2026-01-31', { source: 'estimated', estimate_revision })) === 409,
    '提示後に推定候補が変わった場合は未確認の値を保存しない')
  sql("UPDATE inspection_department_history SET name='旧緑地課' WHERE effective_from='2026-04-01'")
  const estimate = record('2026-01-31', { source: 'estimated', estimate_revision })
  check(await post(estimate) === 303 && (await detail('2026-01')).includes('旧緑地課'), '最古履歴から推定した所管を表示')
  assert.deepEqual(snapshot('2026-01'), ['estimated', 1, '旧緑地課', null, null, 1, null, null, 2])
  check(await post({ ...estimate, source: 'unknown' }) === 409, '推定から不明への変更は同一受付の再送ではない')
  check(await post(record('2026-02-28', { source: 'unknown', estimate_revision: hidden(await detail('2026-02'), 'estimate_revision') })) === 303,
    '推定候補が存在しても不明として登録可能')
  assert.deepEqual(snapshot('2026-02'), ['unknown', null, null, null, null, 1, null, null, 2])

  const confirmation = { source: 'confirmed', confirmation_reference: '架空台帳42', department_name_at_event: '当時の管理課' }
  grant(2026)
  const march = await detail('2026-03')
  check(!march.includes('name="grant_revision"') && await post(record('2026-03-31', {
    ...confirmation, grant_revision: randomBytes(16).toString('hex'),
  })) === 403, '3 月末は翌年度の確認資格で登録できない')
  grant(2025)
  const revision = async month => hidden(await detail(month), 'grant_revision')
  const original = record('2026-03-31', { ...confirmation, grant_revision: await revision('2026-03') })
  revoke()
  check(await post(original) === 403, '入力開始後に確認資格を失った場合は拒否')
  grant(2025)
  const stale = await request(page, original)
  check(stale.status === 409 && JSON.parse(stale.body).field === 'grant_revision',
    '再付与しても旧版では登録不可。受付照合前の資格変更を当時情報の競合と区別する')
  const latest = await revision('2026-03')
  check(/^[a-f0-9]{32}$/.test(latest) && latest !== original.grant_revision, '再表示した明細から再付与後の資格版を取得')
  const current = { ...confirmation, grant_revision: latest }
  for (const field of ['confirmation_reference', 'department_name_at_event']) {
    check(await post(record('2026-03-31', { ...current, [field]: '' })) === 422, `原資料確認の必須項目：${field}`)
  }
  const december = { ...confirmation, grant_revision: await revision('2025-12') }
  check(await post(record('2025-12-31', december)) === 422, '種別履歴もない場合は当時の種別名が必要')
  check(await post(record('2025-12-31', { ...december, type_name_at_event: '旧街区公園' })) === 303,
    '両方の欠落を原資料で補完')
  assert.deepEqual(snapshot('2025-12'), ['confirmed', null, '当時の管理課', null, '旧街区公園', 0, '架空台帳42', 2, 2])
  const confirmed = record('2026-03-31', current)
  check(await post(confirmed) === 303 && await post(confirmed) === 303, '既知の種別未設定は補完不要で同一受付を再送可能')
  revoke()
  check(await post(confirmed) === 403, '成功済みの再送も確認資格を再認可')
  const padded = { ...confirmed, source: '　confirmed ' }
  check(await post(padded) === 403, '根拠区分の前後空白で確認資格失効を迂回できない')
  grant(2025)
  check(await post(padded) === 409, '再付与後も空白付きの旧受付を再利用できない')
  assert.deepEqual(snapshot('2026-03'), ['confirmed', null, '当時の管理課', null, null, 1, '架空台帳42', 2, 2])
  check(sql(`SELECT (SELECT count(*) FROM utility_records) || ':' || (SELECT count(*) FROM utility_receipts)
    || ':' || (SELECT count(*) FROM audit_events WHERE action='utility.record')`) === '4:4:4', '拒否・再送による明細・受付・監査の追加なし')
  console.log(`utility-history: ${checks} 件検証`)
} finally {
  await app.dispose()
}
