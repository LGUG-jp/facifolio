import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { editFixture, hidden } from './fixture.mjs'

const app = await editFixture(2, 2)
const { sql, actors: [{ request }, { request: other }] } = app
const key = () => randomBytes(16).toString('hex')
const entry = 'work-log&department_id=1&id=1'
const rows = ['1', '2'].map(facility_id => ({
  facility_id, equipment_id: '', work_type_id: '1', duration_minutes: '30', status: 'done',
  content: '架空の清掃' + facility_id,
}))
const drafts = () => Number(sql('SELECT count(*) FROM work_drafts'))
const logs = () => Number(sql('SELECT count(*) FROM work_logs'))
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}

async function post(action, data, expected = 200, actor = request) {
  const result = await actor('work-log', { action, ...data })
  check(result.status === expected, action + ' 期待 ' + expected + ' 実際 ' + result.status + ' ' + result.error)
  return expected === 200 ? JSON.parse(result.body) : result.body
}

async function read(url, status = 200, actor = request) {
  const result = await actor(url)
  check(result.status === status, '日誌表示 期待 ' + status + ' 実際 ' + result.status)
  if (status !== 200) check(!result.body.includes('架空の清掃'), '参照不可の本文を返さない')
  return result.body
}

function restored(body) {
  const data = body.match(/data-catalog="([^"]+)"/)[1]
  return JSON.parse(data.replaceAll('&quot;', '"').replaceAll('&amp;', '&')).draft
}

async function report(csrf, confirmed) {
  const jobs = confirmed ? 2 : 0
  const minutes = confirmed ? 120 : 0
  for (const page of ['work-history&id=1', 'work-summary']) {
    const body = await read(page + '&department_id=1&year=2025')
    check(body.includes('作業' + jobs + '件') && body.includes('延べ' + minutes + '分'), page + ' 件数と延べ時間')
    if (page.startsWith('work-history')) {
      check(rows.every(row => body.includes(row.content) === confirmed), '確定済みだけを検索結果に表示')
    }
  }
  for (const csv of ['detail', 'summary']) {
    const result = await request('work-history', { csrf, department_id: '1', id: '1', csv, year: '2025' })
    check(result.status === 200 && result.rawCsv && result.body.endsWith('\r\n'), csv + ' CSV出力')
    const records = result.body.trimEnd().split('\r\n').slice(1)
    if (csv === 'detail') {
      check(records.length === jobs && (!confirmed || rows.every(row =>
        records.some(line => line.includes(row.content) && line.includes(',2,30,60,')))), '明細CSVの公園別実績')
    } else {
      check(confirmed ? records.length === 1 && records[0] === '1,清掃,2,120,0' : !records.length, '集計CSVの延べ時間')
    }
  }
}

try {
  sql("INSERT INTO departments(name,effective_from) VALUES ('別課','2020-01-01')")
  sql("INSERT INTO template_applications VALUES ('common',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('common','common.clean','work_type','清掃')")
  sql("INSERT INTO persons(id,name,kind,can_work,can_inspect) VALUES (11,'架空甲','internal',1,0),(12,'架空乙','external',1,0)")
  sql('UPDATE work_batch_grants SET allowed=1')
  const data = { department_id: '1', id: '1', csrf: hidden(await read(entry), 'csrf'), key: key(), mode: 'create',
    work_on: '2026-03-31', workers: '["11","12"]', rows: JSON.stringify(rows) }
  const partial = { ...data, work_on: '', workers: '[]', rows: JSON.stringify([{ ...rows[0], work_type_id: '' }]) }
  await post('draft', { ...partial, csrf: 'invalid' }, 403)
  await post('draft', { ...partial, mode: 'edit' }, 422)
  await post('draft', { ...partial, rows: JSON.stringify(Array(51).fill(rows[0])) }, 422)
  await post('draft', { ...partial, draft_id: '1' }, 422)
  check(!drafts(), '不正な保存を拒否')
  const first = await post('draft', partial)
  const again = await post('draft', partial)
  check(first.draft_id === again.draft_id && first.draft_version === 1 && drafts() === 1, '不完全な入力の再送で重複しない')
  await post('draft', data, 409)
  const resumed = entry + '&draft_id=' + first.draft_id
  check((await read(entry)).includes('draft_id=' + first.draft_id), '本人の下書き一覧から再開できる')
  const update = { ...data, key: first.key, draft_id: first.draft_id, draft_version: first.draft_version }
  const next = await post('draft', update)
  check(next.draft_version === 2 && (await post('draft', update)).draft_version === 2, '更新応答消失後も同じ版を返す')
  await post('preview', { ...data, key: update.key }, 409)
  await post('save', { ...data, key: update.key }, 409)
  const conflict = JSON.parse(await post('draft', { ...update, key: key(), work_on: '' }, 409))
  check(conflict.latest.draft.version === 2 && conflict.latest.draft.work_on === data.work_on,
    '版競合で比較用の最新下書きを返す')
  const staleDrop = JSON.parse(await post('discard', { ...update, key: key() }, 409))
  check(staleDrop.reason === 'VERSION_CONFLICT' && !staleDrop.latest && drafts() === 1, '旧版の破棄は最新版を返さず拒否')
  await report(data.csrf, false)

  // 別セッションから同じ職員が再開する。別の職員には一覧も本文も返さない。
  check((await request('logout', { csrf: data.csrf })).status === 303, '一旦ログアウト')
  const password = app.php('-r', `
    require 'src/bootstrap.php';
    $db=connectDb(loadConfig());
    $db->prepare('UPDATE users SET password_hash=? WHERE id=1')->execute([password_hash($password=newKey(),PASSWORD_DEFAULT)]);
    echo $password;`)
  const login = await request('login', { login: 'staff1', password, csrf: hidden((await request('login')).body, 'csrf') })
  check(login.status === 303, '再ログイン')
  const form = await read(resumed)
  const saved = restored(form)
  check(saved.rows[1].content === rows[1].content && saved.workers.length === 2 && saved.work_on === data.work_on,
    '競合後も2公園分と共通欄を保持')
  const batch = { ...update, csrf: hidden(form, 'csrf'), key: hidden(form, 'key'), draft_version: next.draft_version }
  const foreign = await read(entry, 200, other)
  check(!foreign.includes('draft_id=' + first.draft_id), '同じ所管の別職員には非表示')
  await read(resumed, 404, other)
  await read(resumed.replace('id=1&draft', 'id=2&draft'), 404)
  await post('discard', { ...batch, id: '2' }, 404)
  await post('discard', { ...batch, csrf: 'invalid' }, 403)
  for (const action of ['draft', 'discard', 'preview', 'save']) {
    await post(action, { ...batch, csrf: hidden(foreign, 'csrf') }, 404, other)
  }
  sql('UPDATE facilities SET department_id=2 WHERE id=2')
  await read(resumed, 404)
  await post('preview', batch, 404)
  sql('UPDATE facilities SET department_id=1 WHERE id=2')
  sql('UPDATE work_batch_grants SET allowed=0 WHERE user_id=1')
  await read(resumed, 403)
  sql('UPDATE work_batch_grants SET allowed=1 WHERE user_id=1')
  sql('UPDATE master_items SET active=0,version=version+1 WHERE id=1')
  sql('UPDATE persons SET active=0,version=version+1 WHERE id=11')
  const stale = restored(await read(resumed))
  check(stale.warning && !stale.workers.includes('11') && stale.rows.every(row => !row.work_type_id)
    && stale.rows[0].content === rows[0].content, '廃止候補の選択だけを外して本文を保持')
  await post('draft', batch, 404)
  sql('UPDATE master_items SET active=1,version=version+1 WHERE id=1')
  sql('UPDATE persons SET active=1,version=version+1 WHERE id=11')

  await post('preview', batch)
  sql('UPDATE facilities SET version=version+1 WHERE id=2')
  await post('save', batch, 409)
  const changed = restored(await read(resumed))
  check(changed.warning && changed.rows[1].content === rows[1].content, '再開時は参照先の版変更を知らせ入力を保持')
  await post('preview', batch)
  sql('UPDATE memberships SET active=0 WHERE user_id=1')
  await read(resumed, 404)
  await post('save', batch, 404)
  await post('discard', batch, 404)
  sql('UPDATE memberships SET active=1 WHERE user_id=1')
  sql("INSERT INTO user_department_roles VALUES (1,1,'park','staff')")
  sql('UPDATE work_batch_grants SET allowed=1 WHERE user_id=1')
  await post('preview', batch)
  sql("CREATE TRIGGER fail_confirm BEFORE INSERT ON audit_events WHEN NEW.action='work_draft.confirm' BEGIN SELECT RAISE(ABORT,'stop'); END")
  await post('save', batch, 500)
  sql('DROP TRIGGER fail_confirm')
  check(!logs() && drafts() === 1, '監査失敗時は確定と下書き削除をともに取り消す')
  const tab = { ...batch, key: key() }
  await post('preview', tab)
  const proof = await post('preview', batch)
  check(proof.checked === 2 && proof.minutes === 120, '2公園・2人分の確認')
  await post('save', batch)
  check((await post('save', batch)).saved === 2 && logs() === 2 && !drafts(), '確定応答消失後に再送しても二重登録なし')
  await post('draft', batch, 409)
  await post('discard', batch, 409)
  await post('save', tab, 404)
  await read(resumed, 404)
  await report(batch.csrf, true)

  const extra = { ...partial, csrf: batch.csrf, key: key() }
  const cancel = await post('draft', extra)
  const drop = { id: '1', department_id: '1', mode: 'create', key: cancel.key, csrf: batch.csrf,
    draft_id: cancel.draft_id, draft_version: cancel.draft_version }
  check((await post('discard', drop)).discarded && !drafts(), '破棄で本文削除')
  check((await post('discard', drop)).discarded, '破棄の再送')
  sql(`UPDATE work_draft_receipts SET expires_at=unixepoch() WHERE request_key='${drop.key}'`)
  await post('discard', drop, 409)
  const expired = await post('draft', { ...extra, key: key() })
  const remaining = Number(sql('SELECT expires_at-unixepoch() FROM work_drafts'))
  check(remaining <= 30 * 86400 && remaining >= 30 * 86400 - 60, '最終更新から30日保持')
  sql('UPDATE work_drafts SET expires_at=unixepoch()-1')
  await read(entry + '&draft_id=' + expired.draft_id, 404)
  const missing = JSON.parse(await post('discard', { ...drop, key: key(), draft_id: expired.draft_id }, 404))
  check(missing.reason === 'DRAFT_NOT_FOUND' && !missing.latest, '破棄対象の消失は本文なしで認可失敗と区別する')
  check(!(await read(entry)).includes('draft_id=' + expired.draft_id), '期限切れの時点で一覧から除く')
  sql("CREATE TRIGGER fail_expire BEFORE INSERT ON audit_events WHEN NEW.action='work_draft.expire' BEGIN SELECT RAISE(ABORT,'stop'); END")
  await post('draft', { ...extra, key: key() }, 500)
  sql('DROP TRIGGER fail_expire')
  check(drafts() === 1 && Number(sql('SELECT id FROM work_drafts')) === expired.draft_id, '期限切れ監査失敗時は削除も新規保存も取り消す')
  await post('draft', { ...extra, key: key() })
  check(drafts() === 1 && Number(sql('SELECT id FROM work_drafts')) !== expired.draft_id && logs() === 2,
    '次の保存で期限切れを削除し確定済みには不干渉')
  for (const action of ['create', 'update', 'confirm', 'discard', 'expire']) {
    const count = Number(sql("SELECT count(*) FROM audit_events WHERE action='work_draft." + action + "'"))
    check(count === (action === 'create' ? 4 : 1), '監査を重複なく記録 ' + action)
  }
  check(sql("SELECT count(*) FROM audit_events WHERE details LIKE '%架空の清掃%'") === '0', '監査に本文を含めない')
  sql("INSERT INTO template_applications VALUES ('park',1,'2026-01-01','setup',1,'fixture')")
  sql("INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.etype.bench','equipment_type','ベンチ')")
  sql("INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at) VALUES(1,'架空設備',2,1,'new',1,'2025-01-01')")
  const equipment = { ...data, csrf: batch.csrf, key: key(),
    rows: JSON.stringify([{ ...rows[0], equipment_id: '1' }, rows[1]]) }
  sql('UPDATE work_confirmation_grants SET allowed=1 WHERE user_id=1')
  const confirmedRows = JSON.stringify([{ ...rows[0], equipment_id: '1', source: 'confirmed' }, rows[1]])
  for (const [disable, restore, status] of [
    ['UPDATE facilities SET department_id=2 WHERE id=2', 'UPDATE facilities SET department_id=1 WHERE id=2', 404],
    ['UPDATE work_batch_grants SET allowed=0 WHERE user_id=1', 'UPDATE work_batch_grants SET allowed=1 WHERE user_id=1', 403],
    ['UPDATE work_confirmation_grants SET allowed=0 WHERE user_id=1', 'UPDATE work_confirmation_grants SET allowed=1 WHERE user_id=1', 403],
    ["INSERT INTO feature_limits VALUES ('park','equipment',1)", "DELETE FROM feature_limits WHERE feature='equipment'", 404],
  ]) {
    const blocked = await post('draft', { ...equipment, key: key(), rows: confirmedRows })
    sql(disable)
    await read(entry + '&draft_id=' + blocked.draft_id, status)
    const index = await read(entry)
    check(!index.includes(rows[0].content) && index.includes(`data-draft-id="${blocked.draft_id}" data-draft-version="${blocked.draft_version}"`),
      '再開不可でも本文を出さず一覧に破棄対象と版を表示')
    const remove = { ...drop, key: key(), draft_id: blocked.draft_id, draft_version: blocked.draft_version }
    const before = drafts()
    const denied = JSON.parse(await post('discard', { ...remove, draft_version: 2 }, 409))
    check(!denied.latest && drafts() === before, '再開不可の版競合でも非開示')
    check((await post('discard', remove)).discarded && (await post('discard', remove)).discarded
      && drafts() === before - 1 && !(await read(entry)).includes('draft_id=' + blocked.draft_id), '本人が対象だけ破棄でき再送も成功')
    await post('discard', { ...remove, draft_id: expired.draft_id }, 409)
    sql(restore)
  }
  const active = await post('draft', equipment)
  const link = entry + '&draft_id=' + active.draft_id
  sql("UPDATE equipments SET status='retired',version=version+1 WHERE id=1")
  sql("INSERT INTO feature_limits VALUES ('park','equipment',1)")
  await read(link, 404)
  sql("DELETE FROM feature_limits WHERE feature='equipment'")
  const cleared = restored(await read(link))
  check(cleared.warning && cleared.rows[0].equipment_id === '' && cleared.rows[1].content === rows[1].content,
    '同じ所管の撤去済み設備だけ選択を解除し別公園の内容も残す')
  await post('discard', { ...drop, key: key(), draft_id: active.draft_id })
  console.log(`work-drafts: ${checks} 件検証`)
} finally {
  await app.dispose()
}
