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
  const utility = await grant('utility_confirm')
  check((await admin(settings, { ...utility, target: '1-1-park' })).status === 403, '職員を兼ねる管理者にも光熱費の自己付与を拒否')
  sql('DELETE FROM user_department_roles WHERE user_id=1')
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.fixture','facility_type','架空種別')")
  sql('UPDATE facilities SET type_master_id=1 WHERE id=1')
  check((await staff(settings)).status === 403, '職員は権限を付与できない')
  check(!(await admin(settings)).body.includes('公園1'), '管理資格だけでは台帳の名称を取得しない')
  sql("INSERT INTO feature_limits VALUES ('park','utility',1)")
  const restricted = (await admin(settings)).body
  // 自治体共通の管理メニュー名と、所管ごとに付与できる操作は別に判定する。
  const grants = restricted.split('<main ')[1]
  check(!restricted.includes('utility_confirm') && !grants.includes('光熱費') && grants.includes('修繕履歴の原資料確認'),
    '所管で停止した光熱費の操作を隠し、修繕は個別に表示')
  sql("INSERT INTO feature_limits VALUES ('park','repair',1)")
  check(!(await admin(settings)).body.includes('staff2'), 'どの業務も設定できない職員を表示しない')
  sql("DELETE FROM feature_limits WHERE feature='repair'")
  check((await admin(settings, await grant('utility_confirm'))).status === 404, '光熱費の機能制限中は付与できない')
  sql("DELETE FROM feature_limits WHERE feature='utility'")
  check((await admin(settings, await grant('utility_confirm'))).status === 303, '光熱費の原資料確認資格を付与')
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
  check((await staff(page, confirmed)).status === 403, '光熱費の資格では修繕履歴の原資料確認はできない')
  const unknown = JSON.parse((await staff(page, data)).body).record
  check(unknown.snapshot_source === 'unknown' && unknown.department_id_at_event === null, '履歴開始前を不明とする')
  const estimated = JSON.parse((await staff(page, { ...data, source: 'estimated' })).body).record
  check(estimated.snapshot_source === 'estimated' && estimated.type_name_at_event === '架空種別', '最古の履歴を選択時のみ推定')
  check((await admin(settings, rights)).status === 303, '原資料確認資格を付与')
  const stale = await admin(settings, rights)
  check(stale.status === 409 && stale.body.includes('公園の修繕履歴の原資料確認 ／ 台帳ID 1 ／ 2000年度')
    && stale.body.includes('公園の光熱費の原資料確認 ／ 台帳ID 1 ／ 2000年度')
    && stale.body.includes('value="架空確認"') && !stale.body.includes('設定を保存しました'),
    '競合時は保存済みの操作と年度を区別し、送信した理由を残す')
  const missing = await admin(settings, { ...await grant('confirm', '0'), reason: '' })
  check(missing.status === 422 && missing.body.includes('href="#reason"') && missing.body.includes('aria-describedby="error-reason"')
    && missing.body.includes('value="事業終了"'), '解除時の入力エラーを対象の欄に関連付ける')
  check((await staff(page, { ...confirmed, confirmation_reference: '' })).status === 422, '参照番号が必須')
  check((await staff(page, confirmed)).status === 200, '根拠を明示して確認')
  const removal = await grant('confirm', '0')
  check((await admin(settings, removal)).status === 303, '資格を解除')
  const removed = await admin(settings, removal)
  check(removed.status === 409 && removed.body.includes('職員ID-部署ID-領域：2-1-park')
    && removed.body.includes('操作：修繕履歴の原資料確認 ／ 変更：解除')
    && removed.body.includes('台帳ID 1 ／ 2000年度') && removed.body.includes('変更理由：架空確認 ／ 終了条件：事業終了'),
    '先に解除された権限は送信した対象・操作と変更方向を転記できる')
  check((await staff(page, { ...confirmed, action: 'save' })).status === 403, '保存直前の解除を検出')
  await admin(settings, await grant('confirm'))
  check((await staff(page, { ...confirmed, action: 'save' })).status === 409, '再付与後も古い確認を使えない')
  await staff(page, confirmed)
  const saved = JSON.parse((await staff(page, { ...confirmed, action: 'save' })).body).record
  check(saved.snapshot_source === 'confirmed' && saved.department_name_at_event === '当時の課'
    && sql('SELECT confirmed_by FROM repairs') === '2', '原資料の確認者と当時名称を保持')
  check((await admin(settings, await grant('correct'))).status === 303, '訂正資格を独立付与')
  const remove = await grant('utility_confirm', '0')
  sql("UPDATE utility_confirmation_grants SET revision=lower(hex(randomblob(16)))")
  check((await admin(settings, remove)).status === 409, '光熱費の資格の版だけが変わっても古い解除を拒否')
  check((await admin(settings, await grant('utility_confirm', '0'))).status === 303
    && sql('SELECT count(*) FROM utility_confirmation_grants') === '0'
    && sql('SELECT count(*) FROM repair_grants') === '2', '光熱費だけを解除')
  check(sql(`SELECT count(*) FROM audit_events WHERE action='utility.grant'
    AND json_extract(details,'$.operation')='utility_confirm' AND json_extract(details,'$.reason')='架空確認'`) === '2',
    '光熱費の付与と解除を監査')
  const previous = (await admin('domain-settings')).body
  check((await admin(settings, await grant('utility_confirm'))).status === 303, '光熱費の資格を再付与')
  const conflict = await admin('domain-settings', { action: 'role', domain: 'park', user_id: '2', department_id: '1',
    role: 'viewer', end_condition: '異動', reason: '職務変更', confirm: '1', revision: hidden(previous, 'revision'), csrf: hidden(previous, 'csrf') })
  check(conflict.status === 409 && conflict.body.includes('台帳ID 1・2000年度の光熱費の原資料確認が失効します')
    && conflict.body.includes('台帳ID 1・2000年度の修繕履歴の訂正が失効します')
    && sql('SELECT count(*) FROM utility_confirmation_grants') === '1', '確認後に付与された資格を失効させず、再確認時に対象を表示')
  const state = (await admin('domain-settings')).body
  const result = await admin('domain-settings', { action: 'role', domain: 'park', user_id: '2', department_id: '1',
    role: 'viewer', end_condition: '異動', reason: '職務変更', confirm: '1', revision: hidden(state, 'revision'), csrf: hidden(state, 'csrf') })
  check(result.status === 303 && sql('SELECT count(*) FROM repair_grants') === '0', '降格で権限を失効')
  check(sql("SELECT count(*) FROM audit_events WHERE action='repair.grant' AND json_extract(details,'$.cause')='domain.role'") === '2',
    '失効対象と操作を監査')
  check(sql('SELECT count(*) FROM utility_confirmation_grants') === '0'
    && sql(`SELECT count(*) FROM audit_events WHERE action='utility.grant' AND json_extract(details,'$.cause')='domain.role'
      AND json_extract(details,'$.after')=0`) === '1', '降格で光熱費の資格も失効し監査する')
  console.log('repair-grants: ' + checks + ' 件検証')
} finally {
  await app.dispose()
}
