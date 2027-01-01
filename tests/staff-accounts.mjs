import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { client, fixture, hidden } from './fixture.mjs'

let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}

const page = 'staff-accounts'
const login = 'new-staff'
const password = randomBytes(16).toString('hex')
const csrf = response => hidden(response.body, 'csrf')
const assignment = (department_id, role) => ({ department_id, domain: 'park', role, end_condition: '担当終了' })
const common = { reason: '架空の人事発令', confirm: 1 }
const create = { ...common, action: 'create', verified: 1, login, ...assignment(1, 'staff') }
const issued = []
function token(response, label) {
  const value = response.body.match(/<code id="issued-token">([a-f0-9]+)<\/code>/)?.[1]
  check(response.status === 200 && value && !issued.includes(value) && !response.location
    && response.headers.get('cache-control')?.includes('no-store'), label)
  issued.push(value)
  return value
}
async function authenticate(agent, name, secret) {
  const response = await agent('login', { login: name, password: secret, csrf: csrf(await agent('login')) })
  return response.status
}
async function activate(agent, value) {
  const response = await agent('activate', { login, password, token: value, csrf: csrf(await agent('activate')) })
  return response.status
}

const app = fixture()
const { sql } = app
try {
  const credentials = JSON.parse(app.php('-r', `
    require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config); startSession($config);
    startSetup($db, issueSetupToken($db)); $key=newKey();
    $codes=completeSetup($db, ['key'=>$key, 'domain'=>'park', 'templates'=>standardTemplates('park'), 'input'=>[
      'municipality'=>'架空市','department'=>'公園課','admin'=>'manager','staff'=>'editor','grant'=>'1']], $key);
    $codes['alternate']=issueActivation($db,createUser($db,'alternate',true));
    foreach ($codes as $login=>$token) activate($db,$login,$token,$passwords[$login]=newKey());
    echo json_encode($passwords,JSON_THROW_ON_ERROR);`))
  sql(`INSERT INTO departments (id,name,effective_from) VALUES (2,'兼務課','2020-04-01'),(3,'異動先','2020-04-01')`)
  const host = await app.serve()
  const second = await app.serve()
  const session = (server = host) => client().bind(null, server)
  const admin = session()
  const alternate = session(second)
  const editor = session()
  for (const [agent, name] of [[admin, 'manager'], [alternate, 'alternate'], [editor, 'editor']]) {
    assert.equal(await authenticate(agent, name, credentials[name]), 303)
  }
  const anonymous = session()
  const registration = { ...create, csrf: csrf(await admin(page)) }
  check((await anonymous(page)).status === 401 && (await anonymous(page, registration)).status === 401,
    '未認証の閲覧と発行を拒否')
  const menu = await editor('parks')
  check(!menu.body.includes('page=staff-accounts') && (await editor(page)).status === 403
    && (await editor(page, { ...create, csrf: csrf(menu) })).status === 403, '一般職員には管理入口を出さず直接の閲覧・発行も拒否')
  check((await admin(page, { ...registration, csrf: '' })).status === 403, '発行のCSRF検査')
  for (const field of ['confirm', 'verified', 'reason', 'role', 'end_condition']) {
    check((await admin(page, { ...registration, [field]: '' })).status === 422, `発行条件の欠落を拒否：${field}`)
  }
  const invalid = await admin(page, { ...registration, login: '全角文字' })
  check(invalid.status === 422 && invalid.body.includes('href="#login"') && /id="login"[^>]*aria-invalid="true"/.test(invalid.body),
    'ログイン名の文字種エラーから入力欄へ移動できる')
  check((await admin(page, { ...registration, login: 'EDITOR' })).status === 422, '大文字小文字だけが違うログイン名の重複を拒否')
  const competing = { ...create, csrf: csrf(await alternate(page)) }
  const concurrent = await Promise.all([admin(page, registration), alternate(page, competing)])
  check(concurrent.filter(r => r.status === 200).length === 1 && concurrent.some(r => r.status === 422)
    && sql(`SELECT count(*) FROM users WHERE login='${login}' AND active=1 AND is_admin=0 AND password_hash IS NULL`) === '1',
  '別管理者による同一ログイン名の同時発行は一般職員1件だけ成立')
  const first = token(concurrent.find(r => r.status === 200), '初回情報は発行時だけ提示しキャッシュしない')
  const id = sql(`SELECT id FROM users WHERE login='${login}'`)
  check(sql(`SELECT count(*) FROM credential_events WHERE user_id=${id}`) === '1', '初回発行を復元後の採番に残す')
  const detail = `${page}&user_id=${id}`
  async function form(action, fields = {}, user_id = id) {
    const response = await admin(`${page}&user_id=${user_id}`)
    assert.equal(response.status, 200)
    return { ...common, csrf: csrf(response), user_id, version: hidden(response.body, 'version'), action, ...fields }
  }
  const roles = () => sql(`SELECT group_concat(department_id||':'||domain||':'||role, ',') FROM (
    SELECT * FROM user_department_roles JOIN memberships USING(user_id,department_id)
    WHERE user_id=${id} AND active=1 ORDER BY department_id,domain)`)
  const grants = () => sql(`SELECT group_concat(department_id) FROM equipment_transfer_grants WHERE user_id=${id} AND allowed=1`)
  const selected = await admin(detail)
  check(selected.body.includes(login) && !selected.body.includes(first) && roles() === '1:park:staff'
    && await authenticate(session(), login, first) === 401, '発行先の役割を限定し、初回情報の再表示と通常ログインを拒否')
  const reissue = await form('reissue', { verified: 1 })
  const replacement = token(await admin(page, reissue), '受渡し失敗時は新しい初回情報を発行')
  check((await admin(page, reissue)).status === 409 && await activate(session(), first) === 401,
    '再発行前の要求と一時情報を拒否')
  check((await admin(page, await form('stop'))).status === 303
    && sql(`SELECT count(*) FROM users WHERE id=${id} AND active=0 AND activation_hash IS NULL`) === '1',
  '初回設定前に停止した場合も一時情報を失効')
  const initial = token(await admin(page, await form('reactivate', { verified: 1, ...assignment(1, 'staff') })),
    '初回設定待ちの職員には再有効化後も初回用を発行')
  check(await activate(session(), replacement) === 401, '停止前の初回情報は復活しない')
  const stale = await form('reissue', { verified: 1 })
  const staff = session()
  const other = session(second)
  check(await activate(staff, initial) === 303 && (await admin(page, stale)).status === 409,
    '本人の初回設定が先なら再発行で上書きしない')
  check(await authenticate(staff, login, password) === 303 && await authenticate(other, login, password) === 303,
    '設定した本人が2端末でログイン')
  const add = await form('add', assignment(2, 'viewer'))
  check((await admin(page, { ...add, user_id: 1 })).status === 403, '管理者の自己付与を拒否')
  for (const action of ['stop', 'reset']) {
    const fields = await form(action, { verified: 1 })
    check((await admin(page, { ...fields, user_id: 3 })).status === 403 && (await alternate(page)).status === 200,
      `別の管理者を対象にした${action}を拒否`)
  }
  check((await admin(page, add)).status === 303 && roles() === '1:park:staff,2:park:viewer',
    '同一職員に閲覧だけの兼務を追加し既存所属を保持')
  const fresh = await staff('new&department_id=1')
  const park = { csrf: csrf(fresh), key: hidden(fresh.body, 'key'), department_id: 1, name: '異動前公園' }
  assert.equal((await staff('new', park)).status, 303)
  const edit = await staff('edit&department_id=1&id=1')
  const update = { name: '異動後の旧画面', ...Object.fromEntries(['csrf', 'key', 'department_id', 'id', 'expected_version']
    .map(field => [field, hidden(edit.body, field)])) }
  const transfer = { old_department_id: 1, ...assignment(3, 'staff') }
  const beforeGrant = await form('transfer', transfer)
  sql(`UPDATE equipment_transfer_grants SET allowed=1,revision=lower(hex(randomblob(16))) WHERE user_id=${id} AND department_id=1`)
  check((await admin(page, beforeGrant)).status === 409 && grants() === '1', '確認後に追加された資格を失効させず再確認')
  const move = await form('transfer', transfer)
  sql(`CREATE TRIGGER fail_membership BEFORE INSERT ON audit_events WHEN NEW.action='account.membership'
    BEGIN SELECT RAISE(ABORT,'audit failure'); END`)
  check((await admin(page, move)).status === 500 && grants() === '1' && roles() === '1:park:staff,2:park:viewer',
    '異動の監査失敗で所属と追加資格をともに戻す')
  sql('DROP TRIGGER fail_membership')
  check((await admin(page, move)).status === 303 && roles() === '2:park:viewer,3:park:staff' && grants() === '',
    '異動元の追加資格を失効し、兼務を保持して異動先にはコピーしない')
  check((await staff('edit', update)).status === 404 && (await staff('new', park)).status === 403
    && sql('SELECT name FROM facilities WHERE id=1') === park.name, '旧部署の編集保存と登録再送を拒否')
  const destination = await staff('new&department_id=3')
  const newPark = { csrf: csrf(destination), key: hidden(destination.body, 'key'), name: '新所管公園' }
  check((await staff('parks&department_id=2')).status === 200
    && (await staff('new', { ...newPark, department_id: 2 })).status === 403
    && (await staff('new', { ...newPark, department_id: 3 })).status === 303, '兼務先は閲覧だけ、異動先は登録可能')
  check((await admin(page, await form('end', { old_department_id: 2 }))).status === 303 && roles() === '3:park:staff',
    '指定した兼務だけを終了')

  const reset = await form('reset', { verified: 1 })
  check((await admin(page, { ...reset, verified: '' })).status === 422 && (await other('parks&department_id=3')).status === 200,
    '本人未確認では再設定を開始しない')
  const resetToken = token(await admin(page, reset), '紛失時の本人確認後に再設定情報を発行')
  check((await staff('domains')).status === 401 && (await other('domains')).status === 401
    && await authenticate(session(), login, password) === 401, '再設定開始だけで全端末と旧パスワードを失効')
  check((await admin(page, reset)).status === 409 && !(await admin(detail)).body.includes(resetToken),
    '古い再設定要求を拒否し、一時情報を再表示しない')
  token(await admin(page, await form('reset', { verified: 1 })), '紛失時の再発行でも別の一時情報を提示')
  sql(`UPDATE equipment_transfer_grants SET allowed=1 WHERE user_id=${id} AND department_id=3`)
  const stop = await form('stop')
  check((await admin(page, stop)).status === 303 && roles() === '' && grants() === ''
    && sql(`SELECT count(*) FROM users WHERE id=${id} AND active=0 AND password_hash IS NULL AND activation_hash IS NULL`) === '1'
    && sql('SELECT created_by FROM facilities WHERE id=1') === id, '停止で再設定情報と全割当を消し、過去の入力者を保持')
  check((await admin(page, registration)).status === 422, '停止中のログイン名を再利用しない')
  const resume = await form('reactivate', { verified: 1, ...assignment(1, 'viewer') })
  check((await admin(page, { ...resume, verified: '' })).status === 422, '同一人物の確認なしで再有効化しない')
  token(await admin(page, resume), '再有効化時にも新しい一時情報を提示')
  check(roles() === '1:park:viewer' && grants() === '' && await authenticate(session(), login, password) === 401
    && sql(`SELECT reset_required FROM account_states WHERE user_id=${id}`) === '1', '同じIDに明示した役割だけを戻し、本人の再設定を要求')
  check((await admin(page, stop)).status === 409, '再有効化後に古い停止要求を受理しない')

  const stopEditor = await form('stop', {}, 2)
  sql(`CREATE TRIGGER fail_stop BEFORE INSERT ON audit_events WHEN NEW.action='account.stop'
    BEGIN SELECT RAISE(ABORT,'audit failure'); END`)
  check((await admin(page, stopEditor)).status === 500 && (await editor('parks')).status === 200,
    '停止の監査失敗では旧セッションと業務利用を維持')
  sql('DROP TRIGGER fail_stop')
  check((await admin(page, stopEditor)).status === 303 && (await editor('domains')).status === 401
    && await authenticate(session(), 'editor', credentials.editor) === 401, '利用中の職員の停止でログイン資格とセッションを失効')
  check(sql(`SELECT count(*) FROM audit_events WHERE target_id=${id} AND user_id=1
    AND action='account.membership' AND json_extract(details,'$.reason')='架空の人事発令'`) === '3',
  '成立した兼務・異動・兼務終了だけを実行者・対象職員・理由付きで記録')
  const audit = sql('SELECT group_concat(details) FROM audit_events')
  check([password, ...issued].every(secret => !audit.includes(secret)), '監査にパスワードや一時情報を残さない')
  console.log(`staff-accounts: ${checks} 件検証`)
} finally {
  await app.dispose()
}
