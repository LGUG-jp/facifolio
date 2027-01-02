import assert from 'node:assert/strict'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 1)
const { sql, actors: [{ request: admin }, { request }] } = app
const page = 'history-import&domain=facility&department_id=1&kind=repair'
const header = '移行元履歴ID,台帳ID,版,操作,設備ID,日付,対象名,理由,内容,費用,業者ID,変更理由'
const row = '=架空A,2,1,登録,,2026-03-31,窓,破損,<補修>,1000,,'
const csv = header + '\n' + row
let checks = 0
function check(ok, message) {
  assert.ok(ok, message)
  checks++
}

async function grant(allow) {
  const { body } = await admin('csv-settings')
  const action = 'facility-history-repair'
  const form = body.split('value="' + action + '"')[1].split('</form>')[0]
  return admin('csv-settings', { csrf: hidden(body, 'csrf'), action, revision: hidden(form, 'revision'), user_id: '2',
    department_id: '1', allow, reason: '架空の履歴移行', end_condition: '移行完了', confirm: '1' })
}

try {
  sql('UPDATE users SET is_admin=1 WHERE id=1')
  sql("INSERT INTO template_applications VALUES ('facility',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO user_department_roles VALUES (2,1,'facility','staff')")
  sql("INSERT INTO facilities(id,domain,department_id,name,search_name,version,created_by,created_at) VALUES (2,'facility',1,'架空施設','架空施設',1,2,'2026-01-01')")
  sql('UPDATE facility_import_grants SET allowed=1')
  check((await request(page)).status === 403, '台帳取込の許可では移行不可')
  check((await grant('1')).status === 303 && sql('SELECT sum(allowed) FROM history_import_grants') === '1', '特定業務の許可')
  check((await request(page.replace('facility', 'park'))).status === 403, '他領域は不可')
  check((await request(page.replace('repair', 'utility'))).status === 403, '他業務は不可')
  const menu = (await request('facilities&department_id=1')).body
  check(menu.includes('page=history-import') && !menu.includes('kind=utility'), '許可した業務だけ表示')
  const csrf = hidden((await request(page)).body, 'csrf')
  const post = (action, fields = {}) => request(page, { csrf, csv, action, ...fields })
  check((await post('preview', { csrf: '' })).status === 403, 'CSRF')
  for (const bad of [csv.replace('版', '操作'), csv.replace('版', '不明'), csv.replace(',1,登録', ',01,登録'),
    csv + '\n' + row, csv + '\n' + row.replace('架空A', '架空B').replace('1000', '-1')]) {
    check((await post('preview', { csv: bad })).status === 422, '列と型、重複行を検査')
  }
  const preview = async () => {
    const result = await post('preview')
    check(result.status === 200 && result.body.includes('&lt;補修&gt;') && result.body.includes('架空施設')
      && result.body.includes('費用：1,000'), '施設修繕の確認と費用の桁区切り')
    return { key: hidden(result.body, 'key') }
  }
  for (const action of ['edit', 'cancel']) {
    const form = await preview()
    check((await post(action, form)).status === (action === 'cancel' ? 303 : 200), '確認を破棄')
    check((await post('save', form)).status === 409, '破棄済みの確認から保存不可')
  }
  const first = await preview()
  const changed = await post('save', { ...first, csv: csv.replace('1000', '2000') })
  check(changed.status === 409 && changed.error === 'IDEMPOTENCY_CONFLICT', '確認後の改変')
  await grant('0')
  const denied = await post('save', first)
  check(denied.status === 403 && denied.body.includes('submitted-csv') && !denied.body.includes('架空施設'), '解除後は入力控えのみ')
  await grant('1')
  check((await post('save', first)).status === 409, '再付与後にも再確認')
  check(sql('SELECT count(*) FROM repairs') === '0' && sql('SELECT count(*) FROM history_import_links') === '0', '未確定行を保存しない')
  const next = await preview()
  check((await post('save', next)).status === 200 && sql('SELECT count(*) FROM repairs') === '1', '施設の修繕を確定')
  check(sql("SELECT count(*) FROM audit_events WHERE action='history.import' AND details NOT LIKE '%架空A%'") === '1', '監査にCSVを含めない')
  const escaped = csv.replace('=架空A', "'=架空A")
  const again = await post('preview', { csv: escaped })
  check((await post('save', { key: hidden(again.body, 'key'), csv: escaped })).status === 200
    && sql('SELECT count(*) FROM repairs') === '1', 'CSV安全化後も同じ移行元履歴ID')
  check((await post('preview', { csv: csv.replace('<補修>', '__CLEAR__') })).status === 422, '消去指定を拒否')
  check((await grant('0')).status === 303 && (await post('save', next)).status === 403, '再送時の権限')
  console.log('history-import: ' + checks + ' 件検証')
} finally {
  await app.dispose()
}
