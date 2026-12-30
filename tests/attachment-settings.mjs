import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture()
const { sql, actors: [{ request: admin }, { request: staff }] } = app
const page = 'attachment-settings'
let count = 0
function check(ok, label) {
  assert.ok(ok, label)
  count++
}
async function settings(fields) {
  const { body } = await admin(page)
  return { csrf: hidden(body, 'csrf'), revision: hidden(body, 'revision'), confirm: '1', ...fields }
}
try {
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  const grant = { action: 'grant', target: '2-1', allow: '1', reason: '公園管理', end_condition: '担当解除時' }
  const assigned = () => sql('SELECT count(*) FROM attachment_delete_grants')
  const limits = await settings({ action: 'limits', photo_bytes: '5000000', drawing_bytes: '20000000' })
  check((await staff(page)).status === 403 && (await staff(page, { ...limits, csrf: hidden((await staff('parks')).body, 'csrf') })).status === 403, '設定は自治体管理者だけ')
  check((await admin(page, { ...limits, confirm: '' })).status === 422, '確認せず変更しない')
  for (const value of ['0', '-1', '1.5', '33554433']) {
    const result = await admin(page, { ...limits, photo_bytes: value })
    check(result.status === 422 && result.body.includes('value="20000000"'), '上限の範囲外で他の入力を保持 ' + value)
    check(result.body.includes('href="#photo_bytes"') && result.body.includes('aria-describedby="error-photo_bytes"')
      && result.body.includes(`value="${value}"`), '写真上限の入力値とエラーを対応付ける ' + value)
  }
  check((await admin(page, limits)).status === 303 && sql("SELECT photo_bytes||':'||drawing_bytes FROM attachment_limits") === '5000000:20000000', '種類別上限を保存')
  check((await admin(page, { ...limits, drawing_bytes: '123' })).status === 409 && sql('SELECT drawing_bytes FROM attachment_limits') === '20000000', '設定競合で先行値を維持')
  check((await admin(page, await settings({ ...grant, target: '1-1' }))).status === 403 && assigned() === '0', '自己付与不可')
  check((await admin(page, await settings({ ...grant, end_condition: '' }))).status === 422 && assigned() === '0', '終了条件が必須')
  sql("CREATE TRIGGER fail_grant BEFORE INSERT ON audit_events WHEN NEW.action='attachment.grant' BEGIN SELECT RAISE(ABORT,'stop'); END")
  const failed = await admin(page, await settings(grant))
  check(failed.status === 500 && assigned() === '0' && failed.body.includes(grant.end_condition), '監査失敗では許可を付けず、送信した条件を保持')
  const submitted = await settings(grant)
  sql('UPDATE users SET is_admin=0 WHERE id=1')
  const denied = await admin(page, submitted)
  check(denied.status === 403 && denied.body.includes(grant.end_condition) && !denied.body.includes('staff2'), '設定権限失効後は入力だけを保持し対象職員を非開示')
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql('DROP TRIGGER fail_grant')
  const deleted = 'attachments&department_id=1&id=1&deleted=1'
  const beforeGrant = await settings(grant)
  check((await admin(page, beforeGrant)).status === 303 && (await staff(deleted)).status === 200, '付与後に削除済み一覧を開ける')
  const stale = await admin(page, beforeGrant)
  check(stale.status === 409 && stale.body.includes('送信時の操作：許可。現在の操作：解除') && stale.body.includes(grant.end_condition),
    '競合時に許可から解除への反転を明示し、元の終了条件を残す')
  check((await admin(page, await settings({ ...grant, allow: '0' }))).status === 303 && (await staff(deleted)).status === 403, '解除後は削除済み一覧を開けない')
  await admin(page, await settings(grant))
  sql("INSERT INTO feature_limits VALUES ('park','attachment',1)")
  const state = (await admin('domain-settings')).body
  check(state.includes('権限変更は停止中の機能にも適用されます') && state.includes('写真・図面の削除・復元権限が失効します'),
    '写真・図面を停止中でも降格前に削除・復元の許可の失効を確認できる')
  const result = await admin('domain-settings', { action: 'role', domain: 'park', user_id: '2', department_id: '1', role: 'viewer',
    end_condition: '異動', reason: '職務変更', confirm: '1', revision: hidden(state, 'revision'), csrf: hidden(state, 'csrf') })
  check(result.status === 303 && assigned() === '0', '降格で権限を解除')
  check(sql("SELECT count(*) FROM audit_events WHERE action='attachment.grant' AND json_extract(details,'$.cause')='domain.role'") === '1', '降格の解除記録')
  console.log(`attachment-settings: ${count} 件検証`)
} finally {
  await app.dispose()
}
