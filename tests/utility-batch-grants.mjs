import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(3, 0)
const { sql, actors: [{ request: admin }, { request: staff }] } = app
const page = 'utility-settings'
let checks = 0
function check(ok, message) {
  assert.ok(ok, message)
  checks++
}
async function grant(domain) {
  const { body } = await admin(page)
  const action = `${domain}-utility-grant`
  const form = body.split(`value="${action}"`)[1].split('</form>')[0]
  return { csrf: hidden(body, 'csrf'), action, user_id: hidden(form, 'user_id'), department_id: hidden(form, 'department_id'),
    revision: hidden(form, 'revision'), allow: hidden(form, 'allow'), reason: '月次入力担当', end_condition: '異動時', confirm: '1' }
}
async function role(role) {
  const { body } = await admin('domain-settings')
  return admin('domain-settings', { csrf: hidden(body, 'csrf'), revision: hidden(body, 'revision'), action: 'role',
    domain: 'park', user_id: '2', department_id: '1', role, reason: '担当変更', end_condition: '異動時', confirm: '1' })
}
const allowed = () => sql(`SELECT group_concat(domain) FROM utility_batch_grants WHERE user_id=2 AND allowed=1`)
const audit = () => JSON.parse(sql(`SELECT details FROM audit_events WHERE action='utility.batch_grant'
  AND user_id=1 AND target_id=2 ORDER BY id DESC LIMIT 1`))

try {
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql(`INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture'),('facility',1,'2026-01-01','setup',1,'fixture')`)
  sql("UPDATE user_department_roles SET role='viewer' WHERE user_id=3")
  sql("INSERT INTO user_department_roles VALUES (2,1,'facility','staff'),(3,1,'facility','viewer')")
  check((await staff(page)).status === 403, '一般職員は設定を閲覧できない')
  check((await admin('domain-settings')).body.includes('page=utility-settings'), '自治体の権限設定から開く')
  const start = await admin(page)
  check(start.status === 200 && start.body.includes('ログイン名：staff2') && !/ログイン名：staff[13]/.test(start.body),
    '自分と閲覧者を候補から除外')
  const park = await grant('park')
  const facility = await grant('facility')
  const csrf = hidden((await staff('domains')).body, 'csrf')
  check((await staff(page, { ...park, csrf })).status === 403, '一般職員が直接送信しても拒否')
  check((await admin(page, { ...park, user_id: '1' })).status === 403, '管理者自身には付与不可')
  check((await admin(page, { ...park, user_id: '3' })).status === 404, '閲覧者には付与不可')
  check((await admin('csv-settings', park)).status === 403, '別画面からの付与不可')
  check((await admin(page, { ...park, revision: facility.revision })).status === 409, '別領域の版を拒否')
  const invalid = await admin(page, { ...park, end_condition: '' })
  check(invalid.status === 422 && invalid.body.includes('月次入力担当') && !allowed(), '終了条件必須、エラー時に理由を保持')
  sql("CREATE TRIGGER fail_grant BEFORE INSERT ON audit_events WHEN NEW.action='utility.batch_grant' BEGIN SELECT RAISE(IGNORE); END")
  check((await admin(page, park)).status === 500 && !allowed(), '監査失敗時は付与も版更新も取り消す')
  sql('DROP TRIGGER fail_grant')
  check((await admin(page, park)).status === 303 && allowed() === 'park', '公園だけに付与')
  const added = audit()
  check(added.domain === 'park' && added.department_id === 1 && !added.before && added.after
    && added.reason === park.reason && added.end_condition === park.end_condition, '付与範囲と根拠を記録')
  const revoke = await grant('park')
  check((await admin(page, revoke)).status === 303 && !allowed() && audit().after === false, '公園の許可を解除')
  check((await admin(page, park)).status === 409, '未許可に戻っても元の申請は無効')
  check((await admin(page, await grant('park'))).status === 303 && (await grant('park')).revision !== revoke.revision,
    '再付与時は以前の許可版を再利用しない')
  check((await admin(page, revoke)).status === 409 && allowed() === 'park', '古い解除操作で再付与を消さない')
  const settings = (await admin('domain-settings')).body
  check(settings.includes('公園の光熱費の一括新規登録権限が失効') && !settings.includes('施設の光熱費の一括新規登録権限が失効'),
    '同じ職員・部署でも付与済み領域だけに失効警告')
  check((await admin(page, facility)).status === 303, '公園の変更で施設の版は変わらない')
  check((await role('viewer')).status === 303 && allowed() === 'facility', '公園の降格で施設の許可は残る')
  const removed = audit()
  check(removed.domain === 'park' && removed.cause === 'domain.role' && removed.before && !removed.after, '降格失効を監査')
  check((await role('staff')).status === 303 && (await grant('park')).allow === '1' && allowed() === 'facility',
    '編集者に戻しても自動で再付与しない')
  sql("INSERT INTO feature_limits VALUES ('park','utility',NULL)")
  const limited = (await admin(page)).body
  check(!limited.includes('park-utility-grant') && limited.includes('facility-utility-grant'), '有効な施設だけ表示')
  check((await admin(page, park)).status === 403, '無効領域への直接送信を拒否')
  const removeFacility = await grant('facility')
  sql("INSERT INTO feature_limits VALUES ('facility','utility',1)")
  check(!(await admin(page)).body.includes('ログイン名：staff2') && (await admin(page, removeFacility)).status === 404,
    '部署で停止した職員は非表示・送信不可')
  sql("DELETE FROM feature_limits WHERE domain='facility'")
  check((await admin(page, removeFacility)).status === 303 && !allowed(), '公園停止中に施設の許可を解除')
  sql("INSERT INTO feature_limits VALUES ('facility','utility',NULL)")
  check((await admin(page)).status === 403 && !(await admin('domain-settings')).body.includes('page=utility-settings'),
    '両領域で停止中は入口を隠し直接アクセスも拒否')
  console.log(`utility-batch-grants: ${checks} 件検証`)
} finally {
  await app.dispose()
}
