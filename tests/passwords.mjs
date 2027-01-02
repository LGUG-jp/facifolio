import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { client, fixture, hidden } from './fixture.mjs'
import { verifySetupForm } from './setup-form.mjs'

let checks = 0
function check(ok, label) {
  assert.ok(ok, label)
  checks++
}

verifySetupForm(check)

const change = 'change-password'
const reset = 'reset-password'
const login = 'editor'
const secrets = new Set()
const fresh = () => randomBytes(16).toString('hex')
const pair = password => ({ password, confirmation: password })
const csrf = async (agent, page) => hidden((await agent(page)).body, 'csrf')
async function signIn(agent, password) {
  return (await agent('login', { csrf: await csrf(agent, 'login'), login, password })).status
}
function device(host) {
  const send = client()
  return async (page, fields) => {
    for (const name of ['password', 'confirmation', 'current_password', 'token']) {
      if (fields?.[name]) secrets.add(fields[name])
    }
    const response = await send(host, page, fields)
    const cookie = response.headers.get('set-cookie')?.split(';')[0].split('=')[1]
    if (cookie) secrets.add(cookie)
    for (const value of secrets) {
      assert.ok(!response.body.includes(value) && !response.location?.includes(value), `${page} の応答や遷移先に秘密を含めない`)
    }
    return response
  }
}

const app = fixture()
const { sql } = app
try {
  const { original, initial, id } = JSON.parse(app.php('-r', `
    require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config); startSession($config);
    startSetup($db, issueSetupToken($db)); $key=newKey();
    $codes=completeSetup($db, ['key'=>$key, 'domain'=>'park', 'templates'=>standardTemplates('park'), 'input'=>[
      'municipality'=>'架空市','department'=>'公園課','admin'=>'manager','staff'=>'editor','grant'=>'1']], $key);
    activate($db,'editor',$codes['editor'],$original=newKey());
    echo json_encode(['original'=>$original,'initial'=>$codes['manager'],
      'id'=>$db->query("SELECT id FROM users WHERE login='editor'")->fetchColumn()],JSON_THROW_ON_ERROR);`))
  check(app.php('-r', `require 'src/bootstrap.php';
    $sample=newKey().'AbC';
    $list=hash('sha256',strtolower($sample))."\\n";
    echo (int) (listedPassword(strtoupper($sample),$list) && !listedPassword($sample.' ',$list)
      && substr_count(passwordBlocklist(),"\\n")===3000);`) === '1', '同梱件数、英字の大小、空白を含む全体一致')
  check(app.php('-r', `require 'src/bootstrap.php';
    $db=connectDb(loadConfig());
    $db->beginTransaction();
    $name=str_repeat("架",14)."市";
    $db->prepare('UPDATE app_settings SET municipality_name=?')->execute([$name]);
    $login=newKey();
    $rejected=0;
    foreach ([$name,strtoupper($login)] as $value) {
      try { validatePassword($db,$login,$value); }
      catch (HttpError $e) { if ($e->status===422) ++$rejected; }
    }
    validatePassword($db,$login,$name."別");
    $db->rollBack();
    echo $rejected;`) === '2', '自治体名とログイン名は全体が一致した場合だけ拒否')
  const host = await app.serve()
  const devices = [device(host), device(await app.serve())]
  const [first, second] = devices
  const guest = device(host)
  const entry = await guest('login')
  check(entry.body.includes('page=activate') && entry.body.includes(`page=${reset}`)
    && (await guest(change)).status === 401 && (await guest(change, { csrf: hidden(entry.body, 'csrf') })).status === 401,
  '未認証では初回・再設定を区別して案内し本人変更を拒否')
  const activation = { csrf: await csrf(guest, 'activate'), login: 'manager', token: initial }
  for (const password of [fresh().slice(0, 14), '架'.repeat(13) + '市', 'FACIFOLIOmanager', '字'.repeat(24) + 'a']) {
    const refused = await guest('activate', { ...activation, password })
    check(refused.status === 422 && refused.body.includes('id="error-password"'), '初回設定で長さと名称を検査')
  }
  const weak = await guest('activate', { ...activation, password: '字'.repeat(24) })
  check(weak.status === 422 && weak.body.includes('id="error-password"')
    && sql("SELECT activation_hash IS NOT NULL FROM users WHERE login='manager'") === '1',
  '初回設定で同一文字だけの72バイトを拒否し一時情報を維持')
  const pending = []
  for (const agent of devices) {
    assert.equal(await signIn(agent, original), 303)
    const form = await agent('new&department_id=1')
    pending.push({ csrf: hidden(form.body, 'csrf'), key: hidden(form.body, 'key'), department_id: 1, name: '変更前の入力' })
  }
  check((await first('parks')).body.includes(`page=${change}`), '本人メニューから変更に進める')
  const currentHash = () => sql(`SELECT password_hash FROM users WHERE id=${id}`)
  const oldHash = currentHash()
  secrets.add(oldHash)
  const fields = { csrf: await csrf(first, change), current_password: original, ...pair(fresh()) }
  async function invalid(agent, page, valid) {
    check((await agent(page, { ...valid, csrf: '' })).status === 403, `${page} のCSRF拒否`)
    for (const [input, field] of [[pair(fresh().slice(0, 14)), 'password'], [pair('字'.repeat(25)), 'password'],
      ...['x'.repeat(15), '890123456789012', '210987654321098', 'AbCdEfGhIjKlMnO', 'ZYXWVUTSRQPONML', 'FaciFolioeditor']
        .map(value => [pair(value), 'password']),
      [{ confirmation: fresh() }, 'confirmation']]) {
      const result = await agent(page, { ...valid, ...input })
      check(result.status === 422 && result.body.includes(`id="error-${field}"`), `${page} の長さ・反復・連番・確認欄を検査し誤りを示す：${field}`)
    }
  }
  await invalid(first, change, fields)
  check((await first(change, { ...fields, ...pair(original) })).status === 422, '新旧同一の変更を拒否')
  const denied = await first(change, { ...fields, current_password: fresh() })
  check(denied.status === 401 && denied.body.includes('id="error-current_password"'), '現在値を照合し入力欄に誤りを示す')
  const attempt = { csrf: await csrf(guest, reset), login, token: fresh(), ...pair(fresh()) }
  check(await signIn(guest, fresh()) === 401 && (await guest(reset, attempt)).status === 401
    && (await second(change, { ...fields, csrf: await csrf(second, change), current_password: fresh() })).status === 401
    && (await guest(reset, attempt)).status === 429, '2端末の本人変更・ログイン・再設定を合算し5回目から制限')
  const until = sql('SELECT blocked_until FROM login_limits')
  check((await first(change, fields)).status === 429 && await signIn(guest, original) === 429
    && until && sql('SELECT blocked_until FROM login_limits') === until, '正しい資格でも制限中は拒否し期限を延ばさない')
  sql('UPDATE login_limits SET blocked_until=unixepoch()')

  async function failAudit(page, action, input) {
    sql(`CREATE TRIGGER reject_password BEFORE INSERT ON audit_events WHEN NEW.action='${action}'
      BEGIN SELECT RAISE(ABORT,'audit failure'); END`)
    check((await first(page, input)).status === 500, `${action} の監査失敗で確定しない`)
    sql('DROP TRIGGER reject_password')
  }
  await failAudit(change, 'password.change', fields)
  check(currentHash() === oldHash && (await first('parks')).status === 200 && (await second('parks')).status === 200,
    '入力誤り・試行制限・監査失敗で旧パスワードと両端末を維持')

  async function compete(page, input) {
    const requests = await Promise.all(devices.map(async agent => ({ ...input, ...pair(fresh()), csrf: await csrf(agent, page) })))
    const results = await Promise.all(devices.map((agent, i) => agent(page, requests[i])))
    const winner = results.findIndex(r => r.status === 303 && r.location?.endsWith('?page=login'))
    check(winner >= 0 && [401, 409].includes(results[1 - winner].status), `${page} は先に確定した1件だけログイン画面へ移動`)
    for (const agent of devices) assert.equal((await agent('domains')).status, 401)
    check(await signIn(guest, requests[1 - winner].password) === 401, `${page} の競合で負けたパスワードは無効`)
    secrets.add(currentHash())
    return requests[winner].password
  }
  const changed = await compete(change, { current_password: original, login: 'manager', user_id: 1 })
  for (const [i, agent] of devices.entries()) {
    check([401, 403].includes((await agent('new', pending[i])).status), `変更前の端末${i + 1}で保存を拒否`)
  }
  check(sql('SELECT count(*) FROM facilities') === '0' && await signIn(guest, original) === 401
    && await signIn(first, changed) === 303 && await signIn(second, changed) === 303,
  '対象の差替えを許さず本人だけ新パスワードで再ログイン')
  const stale = { csrf: await csrf(first, change), current_password: changed, ...pair(fresh()) }
  function issue() {
    return app.php('-r', `require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config);
      transaction($db,function() use ($db) {
        $db->exec('UPDATE account_states SET reset_required=1 WHERE user_id=${id}');
        echo issueActivation($db,${id});
      });`)
  }
  const expired = issue()
  check((await first(change, stale)).status === 401 && (await second('domains')).status === 401
    && await signIn(guest, changed) === 401, '再設定開始が先なら変更要求・別端末・旧パスワードを拒否')
  const request = { login, csrf: await csrf(first, reset), token: expired, ...pair(fresh()) }
  const initialUse = await first(reset, { ...request, login: 'manager', token: initial })
  const otherUse = await first(reset, { ...request, login: 'manager' })
  const unknown = await first(reset, { ...request, login: 'unregistered' })
  const errors = [initialUse, otherUse, unknown].map(r => {
    assert.equal(r.status, 401)
    return r.body.match(/id="error-token">([^<]+)/)?.[1]
  })
  check(errors[0] && new Set(errors).size === 1, '初回用・別人用・未登録を同じ案内で拒否')
  assert.throws(() => app.php('bin/console.php', 'activate', login), '再設定待ちの職員を初回発行CLIの対象にしない')
  check((await first('activate', { ...request, csrf: await csrf(first, 'activate') })).status === 401, '再設定用を初回設定に転用できない')
  sql(`UPDATE users SET activation_expires_at=unixepoch() WHERE id=${id}`)
  check((await first(reset, request)).status === 401, '期限到達後は再設定を拒否')
  // HTTP 往復で秒が替わっても等号の誤りを検出できるよう、消費時のDB時刻を期限に固定する。
  check(app.php('-r', `require 'src/bootstrap.php'; $config=loadConfig(); $db=connectDb($config);
    $db->beginTransaction();
    $token=issueActivation($db,${id});
    $expiry=$db->query('SELECT activation_expires_at FROM users WHERE id=${id}')->fetchColumn();
    $db->createFunction('unixepoch',fn()=>$expiry,0);
    $hash=password_hash(newKey(),PASSWORD_DEFAULT);
    $denied=consumeActivation($db,'editor',$token,$hash,true)===false;
    $db->createFunction('unixepoch',fn()=>$expiry-1,0);
    echo (int)($denied && consumeActivation($db,'editor',$token,$hash,true)===${id});
    $db->rollBack();`) === '1', '期限と同時なら無効、1秒前なら有効')
  const previous = issue()
  const replacement = issue()
  check((await first(reset, { ...request, token: previous })).status === 401, '再発行で期限内の旧情報も無効')
  const valid = { ...request, token: replacement }
  const tokenHash = sql(`SELECT activation_hash FROM users WHERE id=${id}`)
  secrets.add(tokenHash)
  await invalid(first, reset, valid)
  check((await first(reset, { ...valid, token: fresh() })).status === 401
    && (await guest(reset, attempt)).status === 429 && (await first(reset, valid)).status === 429,
  '再設定でも5回目の失敗から正しい情報の利用を制限')
  sql('UPDATE login_limits SET blocked_until=unixepoch()')
  await failAudit(reset, 'password.reset', valid)
  check(sql(`SELECT activation_hash FROM users JOIN account_states ON user_id=id WHERE id=${id}
    AND reset_required=1 AND password_hash IS NULL`) === tokenHash, '監査失敗時に再設定情報を消費しない')
  sql(`UPDATE users SET activation_expires_at=unixepoch()+10 WHERE id=${id}`)
  const restored = await compete(reset, { login, token: replacement })
  check((await first(reset, { ...valid, csrf: await csrf(first, reset) })).status === 401
    && sql(`SELECT count(*) FROM users JOIN account_states ON user_id=id WHERE id=${id}
      AND activation_hash IS NULL AND activation_expires_at IS NULL AND reset_required=0`) === '1', '再設定済み情報の再利用を拒否')
  check(await signIn(guest, changed) === 401 && await signIn(first, restored) === 303,
    '再設定後は新パスワードでの通常ログインが必要')
  for (const action of ['password.change', 'password.reset']) {
    check(sql(`SELECT count(*) FROM audit_events WHERE action='${action}' AND user_id=${id} AND target_id=${id}`) === '1',
      `${action} の成功だけを本人・対象付きで1件監査`)
  }
  check((await guest('activate', { ...activation, csrf: await csrf(guest, 'activate'),
    password: '字'.repeat(23) + '別' })).status === 303, '一部だけ反復する72バイトを許可')
  // 旧規則で登録済みの職員は、ログイン後に新しい条件で変更できる。
  app.php('-r', `require 'src/bootstrap.php'; $db=connectDb(loadConfig());
    $db->prepare('UPDATE users SET password_hash=? WHERE id=?')
      ->execute([password_hash(str_repeat("x",12),PASSWORD_DEFAULT),${id}]);`)
  const legacy = device(host)
  const current = 'x'.repeat(12)
  check(await signIn(legacy, current) === 303, '既存のパスワードは新規設定条件で拒否しない')
  check((await legacy(change, { csrf: await csrf(legacy, change), current_password: current,
    ...pair('庭'.repeat(14) + '園') })).status === 303, '現在値を照合し、文字種の混在なしで日本語15文字へ変更')
  const audit = sql('SELECT group_concat(details) FROM audit_events')
  const security = readFileSync(join(app.root, 'logs', 'security.log'), 'utf8')
  const journal = readFileSync(join(app.root, 'logs', 'credentials.sqlite'))
  check([...secrets].every(value => !audit.includes(value) && !security.includes(value) && !journal.includes(value)),
    '監査・セキュリティログ・復元用記録に秘密とハッシュ、セッションIDを残さない')
  console.log(`passwords: ${checks} 件検証`)
} finally {
  await app.dispose()
}
