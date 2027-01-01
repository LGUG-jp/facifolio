import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { cpSync, mkdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { client, fixture, hidden } from './fixture.mjs'

const app = fixture()
let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}
const { env, sql, root } = app
function command(name, payload) {
  const result = spawnSync('php', ['bin/console.php', name], {
    env, input: payload ? JSON.stringify(payload) : '', encoding: 'utf8',
  })
  assert.ok(result.status === 0 || result.status === 1, '保守コマンドの終了状態')
  return result.status === 0
}

try {
  // 架空の現任管理者、編集者、退職対象者、未使用の初回情報を持つ職員を用意する。
  const secrets = JSON.parse(app.php('-r', `
    require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config); startSession($config);
    startSetup($db, issueSetupToken($db)); $key=newKey();
    $codes=completeSetup($db, ['key'=>$key, 'domain'=>'both', 'templates'=>standardTemplates('both'), 'input'=>[
      'municipality'=>'架空市','department'=>'公園課','admin'=>'manager','staff'=>'editor','grant'=>'1']], $key);
    $id=createUser($db,'retired',false); $codes['retired']=issueActivation($db,$id);
    $db->exec("INSERT INTO memberships VALUES (3,1,1)");
    $db->exec("INSERT INTO user_department_roles VALUES (3,1,'park','staff')");
    $db->exec("UPDATE equipment_transfer_grants SET allowed=1 WHERE user_id IN (2,3)");
    $db->exec("UPDATE inspection_confirmation_grants SET allowed=1 WHERE user_id IN (2,3)");
    $db->exec("INSERT INTO user_department_roles VALUES (3,1,'facility','viewer')");
    $db->exec("UPDATE facility_report_grants SET allowed=1 WHERE user_id=3");
    $passwords=[];
    foreach ($codes as $login=>$token) activate($db,$login,$token,$passwords[$login]=newKey());
    $passwords['unused']=issueActivation($db,createUser($db,'unused',false));
    echo json_encode($passwords,JSON_THROW_ON_ERROR);`))
  const changes = [
    { action: 'disable', login: 'retired' },
    { action: 'park.viewer', login: 'editor', department_id: 1 },
    { action: 'facility.viewer', login: 'editor', department_id: 1 },
  ]
  const restrict = (admin, list) => command('restore-restrict', { admin, password: secrets[admin], changes: list })
  const old = [client(), client(), client()]
  let host = await app.serve()
  const csrf = async (user, page) => hidden((await user(host, page)).body, 'csrf')
  async function login(user, login) {
    return (await user(host, 'login', { csrf: await csrf(user, 'login'), login, password: secrets[login] })).status
  }
  for (const [i, name] of ['manager', 'editor', 'retired'].entries()) assert.equal(await login(old[i], name), 303)
  const form = (await old[1](host, 'new')).body
  const park = { name: '退避時点の公園', department_id: '1', key: hidden(form, 'key'), csrf: hidden(form, 'csrf') }
  assert.equal((await old[1](host, 'new', park)).status, 303)
  const facility = { ...park, name: '架空会館' }
  assert.equal((await old[1](host, 'facility-new', facility)).status, 303)
  await app.stop(host)
  const masters = sql('SELECT count(*) FROM master_items')
  const target = root + '-restored'
  const backup = root + '-backup'
  for (const path of ['db/facifolio.sqlite', 'config', 'storage']) cpSync(join(root, path), join(backup, path), { recursive: true })
  check(!command('restore-revoke') && sql('SELECT count(*) FROM auth_sessions') === '3', 'セッション領域が残る稼働側の誤操作を拒否')
  check(restrict('manager', changes) && sql('SELECT active FROM users WHERE id=3') === '0', '退避後の無効化を確定')
  sql("UPDATE facilities SET name='退避後の別状態',version=2")
  cpSync(backup, target, { recursive: true })
  mkdirSync(join(target, 'logs'))
  const journal = join(root, 'logs/credentials.sqlite')
  env.FACIFOLIO_CREDENTIAL_SHA256 = createHash('sha256').update(readFileSync(journal)).digest('hex')
  cpSync(journal, join(target, 'logs/credentials.sqlite'))
  Object.assign(env, { FACIFOLIO_CONFIG_PATH: join(target, 'config/config.json'),
    FACIFOLIO_DB_PATH: join(target, 'db/facifolio.sqlite'), FACIFOLIO_STORAGE_PATH: join(target, 'storage'),
    FACIFOLIO_LOG_PATH: join(target, 'logs') })
  check(sql('SELECT count(*) FROM auth_sessions') === '3' && sql('SELECT active FROM users WHERE id=3') === '1'
    && sql('SELECT count(*) FROM master_items') === masters && Number(masters) > 0, '復元先の認証情報とマスタは退避時点に戻る')
  check(command('restore-revoke') && sql('SELECT count(*) FROM auth_sessions') === '0'
    && sql('SELECT count(*) FROM users WHERE activation_hash IS NOT NULL') === '0', '復元したセッションと一時情報を失効')
  check(!restrict('editor', changes) && !restrict('manager', [{ action: 'disable', login: 'manager' }]), '一般職員の操作と管理者の自己無効化を拒否')
  check(!restrict('manager', [changes[0], { ...changes[1], department_id: 2 }])
    && sql('SELECT active FROM users WHERE id=3') === '1' && sql("SELECT count(*) FROM audit_events WHERE action='restore.disable'") === '0',
  '別管理記録の適用途中で失敗したら無効化と監査を共に取り消す')
  check(sql('SELECT allowed FROM inspection_confirmation_grants WHERE user_id=3') === '1'
    && sql("SELECT count(*) FROM audit_events WHERE json_extract(details,'$.cause')='restore.disable'") === '0',
  '復元の制限を取り消すと資格と失効監査も元に戻る')
  check(restrict('manager', changes) && sql('SELECT count(*) FROM auth_sessions') === '0'
    && sql("SELECT count(*) FROM audit_events WHERE user_id=1 AND action IN ('restore.disable','restore.park.viewer')") === '2',
  '現任管理者の再認証で制限を再適用し保守セッションを終了')
  check(sql(`SELECT count(*) FROM audit_events WHERE action='facility.report_grant' AND target_id=3
    AND json_extract(details,'$.domain')='facility' AND json_extract(details,'$.cause')='restore.disable'`) === '1'
    && sql('SELECT count(*) FROM facility_report_grants WHERE user_id=3') === '0', '復元後の無効化で施設帳票の許可も失効・監査')
  for (const [target, cause] of [[2, 'restore.park.viewer'], [3, 'restore.disable']]) {
    check(sql(`SELECT count(DISTINCT action) FROM audit_events WHERE user_id=1 AND target_id=${target}
      AND action IN ('equipment.transfer_grant','inspection.confirmation_grant')
      AND json_extract(details,'$.department_id')=1 AND json_extract(details,'$.before')=1
      AND json_extract(details,'$.after')=0 AND json_extract(details,'$.cause')='${cause}'`) === '2'
      && sql(`SELECT count(*) FROM equipment_transfer_grants WHERE user_id=${target}`) === '0'
      && sql(`SELECT count(*) FROM inspection_confirmation_grants WHERE user_id=${target}`) === '0',
    `${cause}で移設と原資料確認の失効と監査を確認`)
  }
  host = await app.serve()
  for (const user of old) check((await user(host, 'parks')).status === 401, '旧セッションを個別に拒否')
  const fresh = client()
  check((await fresh(host, 'setup')).status === 404 && (await fresh(host, 'activate', {
    csrf: await csrf(fresh, 'activate'), login: 'unused', token: secrets.unused, password: secrets.editor,
  })).status === 401, '初期設定の再開と未使用コードの再利用を拒否')
  check(await login(fresh, 'retired') === 401 && await login(fresh, 'editor') === 303, '退職者は拒否、閲覧者は再ログイン可')
  const detail = await fresh(host, 'parks&department_id=1&id=1')
  check(detail.status === 200 && detail.body.includes(park.name) && sql('SELECT version FROM facilities WHERE id=1') === '1', '元の台帳ID・名称・版を復元')
  check((await fresh(host, 'edit', { ...park, id: '1', csrf: hidden(detail.body, 'csrf'), expected_version: '1', name: '不許可' })).status === 403
    && sql('SELECT name FROM facilities WHERE id=1') === park.name, '再認証後も編集失効を適用')
  const restored = await fresh(host, 'facilities&id=2')
  check(restored.body.includes(facility.name) && !restored.body.includes('facility-edit')
    && (await fresh(host, 'facility-new', { ...facility, csrf: hidden(restored.body, 'csrf') })).status === 403
    && sql("SELECT count(*) FROM audit_events WHERE action='restore.facility.viewer' AND user_id=1 AND target_id=2") === '1',
  '同じ登録キーでも領域別に保持し、復元後の施設閲覧への降格を再送にも適用')
  check(restrict('manager', [{ ...changes[2], action: 'facility.remove' }]) && (await fresh(host, 'facilities&id=2')).status === 404
    && (await fresh(host, 'parks&id=1')).status === 200, '復元時の領域単位の解除と公園閲覧の維持')
  check(sql("SELECT count(*) FROM audit_events WHERE action='restore.facility.remove' AND target_id=2 AND json_extract(details,'$.before')='viewer' AND json_extract(details,'$.after')='none'") === '1',
    '復元後に解除した領域と変更前後の権限を追跡できる')
  const log = readFileSync(join(target, 'logs/security.log'), 'utf8')
  check(log.includes('restore_revoked') && log.includes('restore_restricted')
    && Object.values(secrets).every(secret => !log.includes(secret)), '復元先の記録に一時情報とパスワードを残さない')
  console.log(`recovery: ${checks} 件検証`)
} finally {
  await app.dispose()
}
