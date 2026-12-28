import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture()
const { sql, actors: [{ request: admin }, { request: staff }] } = app
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
const settings = 'repair-grants'
async function grant(operation, allow = '1') {
  const { body } = await admin(settings)
  return { csrf: hidden(body, 'csrf'), revision: hidden(body, 'revision'), operation, allow, target: '2-1-park',
    facility_id: '1', fiscal_year: '2000', reason: '架空確認', end_condition: '事業終了', confirm: '1' }
}
const page = 'repairs&domain=park'
try {
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql('DELETE FROM user_department_roles WHERE user_id=1')
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.fixture','facility_type','架空種別')")
  sql('UPDATE facilities SET type_master_id=1 WHERE id=1')
  check((await staff(settings)).status === 403, '職員は権限を付与できない')
  check(!(await admin(settings)).body.includes('公園1'), '管理資格だけでは台帳の名称を取得しない')
  const rights = await grant('confirm')
  check((await admin(settings, { ...rights, target: '1-1-park' })).status === 403, '自己付与を拒否')
  check((await admin(settings, { ...rights, facility_id: '999' })).status === 404, '台帳の存在確認')
  const revoke = await grant('correct', '0')
  check((await admin(settings, revoke)).status === 422
    && (await admin(settings, { ...revoke, facility_id: '999' })).status === 422, '未付与の解除で存在を区別しない')
  const { body } = await staff(page)
  const data = { csrf: hidden(body, 'csrf'), key: hidden(body, 'key'), action: 'preview', facility_id: '1',
    operation: 'create', repaired_on: '2000-04-01', amount_yen: '123', reason: '損傷', content: '舗装', target_name: '園路' }
  const confirmed = { ...data, source: 'confirmed', confirmation_reference: '架空番号',
    department_name_at_event: '当時の課', type_name_at_event: '当時の種別' }
  check((await staff(page, confirmed)).status === 403, '原資料確認は独立の資格が必要')
  const unknown = JSON.parse((await staff(page, data)).body).record
  check(unknown.snapshot_source === 'unknown' && unknown.department_id_at_event === null, '履歴開始前を不明とする')
  const estimated = JSON.parse((await staff(page, { ...data, source: 'estimated' })).body).record
  check(estimated.snapshot_source === 'estimated' && estimated.type_name_at_event === '架空種別', '最古の履歴を選択時のみ推定')
  check((await admin(settings, rights)).status === 303, '原資料確認資格を付与')
  check((await admin(settings, rights)).status === 409, '古い設定を拒否')
  check((await staff(page, { ...confirmed, confirmation_reference: '' })).status === 422, '参照番号が必須')
  check((await staff(page, confirmed)).status === 200, '根拠を明示して確認')
  check((await admin(settings, await grant('confirm', '0'))).status === 303, '資格を解除')
  check((await staff(page, { ...confirmed, action: 'save' })).status === 403, '保存直前の解除を検出')
  await admin(settings, await grant('confirm'))
  check((await staff(page, { ...confirmed, action: 'save' })).status === 409, '再付与後も古い確認を使えない')
  await staff(page, confirmed)
  const saved = JSON.parse((await staff(page, { ...confirmed, action: 'save' })).body).record
  check(saved.snapshot_source === 'confirmed' && saved.department_name_at_event === '当時の課'
    && sql('SELECT confirmed_by FROM repairs') === '2', '原資料の確認者と当時名称を保持')
  check((await admin(settings, await grant('correct'))).status === 303, '訂正資格を独立付与')
  const state = (await admin('domain-settings')).body
  const result = await admin('domain-settings', { action: 'role', domain: 'park', user_id: '2', department_id: '1',
    role: 'viewer', end_condition: '異動', reason: '職務変更', confirm: '1', revision: hidden(state, 'revision'), csrf: hidden(state, 'csrf') })
  check(result.status === 303 && sql('SELECT count(*) FROM repair_grants') === '0', '降格で権限を失効')
  check(sql("SELECT count(*) FROM audit_events WHERE action='repair.grant' AND json_extract(details,'$.cause')='domain.role'") === '2',
    '失効対象と操作を監査')
  console.log('repair-grants: ' + checks + ' 件検証')
} finally {
  await app.dispose()
}
