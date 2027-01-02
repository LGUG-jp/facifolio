import { spawnSync } from 'node:child_process'
import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { randomBytes } from 'node:crypto'
import { client, fixture, hidden } from './fixture.mjs'

const app = fixture()
let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}
const { sql } = app
const password = () => randomBytes(16).toString('hex')
const staffPassword = password()
const adminPassword = password()
const csrf = r => hidden(r.body, 'csrf')
const wizard = { municipality: '架空市', department: '公園課', admin: 'manager', staff: 'member', grant: '1' }

try {
  const missing = join(app.root, 'db', 'missing.sqlite')
  const migrate = spawnSync('php', ['bin/console.php', 'migrate'], { env: { ...app.env, FACIFOLIO_DB_PATH: missing } })
  check(migrate.status === 1 && !existsSync(missing), '移行時に欠落した DB を作成しない')
  const warning = '閉域 HTTP の例外設定'
  app.env.FACIFOLIO_SESSION_COOKIE_SECURE = 'true'
  const secureHost = await app.serve()
  const secure = await client()(secureHost, 'setup', null, { 'X-Forwarded-Proto': 'http' })
  const cookie = secure.headers.get('set-cookie')
  check(/^__Host-FaciFolio[a-f0-9]{16}=/.test(cookie) && /; secure(;|$)/i.test(cookie)
    && /; path=\/(;|$)/i.test(cookie) && !/; domain=/i.test(cookie) && !secure.body.includes(warning),
  'HTTPS では転送ヘッダに依存せずホスト限定 Cookie を使う')
  await app.stop(secureHost)
  delete app.env.FACIFOLIO_SESSION_COOKIE_SECURE
  const localHost = await app.serve()
  const local = await client()(localHost, 'setup')
  check(local.status === 200 && !local.body.includes(warning), 'ローカル検証は閉域の運用例外と区別')
  await app.stop(localHost)
  app.env.FACIFOLIO_ALLOW_CLOSED_HTTP = 'true'
  let host = await app.serve()
  const second = await app.serve()
  const setup = client()
  const anonymous = client()
  const first = await setup(host, 'setup')
  const plain = first.headers.get('set-cookie')
  check(first.body.includes(warning) && /^FaciFolio/.test(plain) && !/; secure(;|$)/i.test(plain),
    '閉域 HTTP の初期設定で警告')
  check((await anonymous(host, 'organization')).status === 401, '未認証開始')
  check((await anonymous(host, 'parks')).status === 401, '設定前の台帳')
  check((await setup(host, 'setup', { token: app.token })).status === 403, '開始時の CSRF')
  const token = app.php('bin/console.php', 'setup-token')
  check((await setup(host, 'setup', { csrf: csrf(first), token: app.token })).status === 401, '再発行前の開始資格')
  check((await setup(host, 'setup', { csrf: csrf(first), token })).status === 303, '開始認証')
  const other = await anonymous(second, 'setup')
  check((await anonymous(second, 'setup', { csrf: csrf(other), token })).status === 401, '開始資格の使い回し')
  const org = await setup(host, 'organization')
  check((await setup(host, 'organization', { ...wizard, grant: '', csrf: csrf(org) })).status === 422, '付与確認なし')
  check((await setup(host, 'organization', { ...wizard, csrf: csrf(org) })).status === 303, '職員を指定')
  check(sql('SELECT count(*) FROM users') === '0', '未確定のアカウント')
  const standard = await setup(second, 'standard')
  check(standard.body.includes('街区公園') && standard.body.includes('指定管理') && standard.body.includes('外灯・照明'), '標準設定のプレビュー')
  check((await setup(second, 'standard', { csrf: csrf(standard), domain: 'park' })).status === 303, '中断から再開')
  const confirm = await setup(host, 'confirm')
  const commit = { csrf: csrf(confirm), key: hidden(confirm.body, 'key') }
  sql(`CREATE TRIGGER audit_error BEFORE INSERT ON audit_events WHEN NEW.action='setup.complete'
    BEGIN SELECT RAISE(ABORT, 'audit failure'); END`)
  check((await setup(host, 'confirm', commit)).status === 500, '初期設定の監査失敗')
  check(sql('SELECT (SELECT count(*) FROM users)+(SELECT count(*) FROM master_items)+(SELECT count(*) FROM app_settings)') === '0', '設定の一括取消')
  sql('DROP TRIGGER audit_error')
  const pair = await Promise.all([setup(host, 'confirm', commit), setup(second, 'confirm', commit)])
  check(pair.filter(r => r.status === 200).length === 1 && pair.some(r => r.status === 404), '同時確定で1回だけ成功')
  const codes = [...pair.find(r => r.status === 200).body.matchAll(/<code>([a-f0-9]+)<\/code>/g)].map(m => m[1])
  check(codes.length === 2 && codes[0] !== codes[1], '個別の認証情報')
  const closed = await setup(host, 'setup')
  check((await setup(host, 'confirm', commit)).status === 404 && closed.status === 404 && !closed.body.includes('name="token"'), '完了後の再送と経路閉鎖')
  check(sql('SELECT count(*) FROM users') === '2'
    && sql('SELECT count(*) = (SELECT sum(item_count) FROM template_applications) FROM master_items') === '1'
    && sql("SELECT name FROM master_items WHERE domain='park' AND category='equipment_type' AND semantic_role='playground_target' AND transfer_rule IS NULL") === '遊具',
  'プレビューした標準設定が一組だけ残り、移設元記録の既定値を推測しない')
  const staff = client()
  const admin = client()
  for (const [agent, login, pwd, code] of [[admin, 'manager', adminPassword, codes[0]], [staff, 'member', staffPassword, codes[1]]]) {
    const form = await agent(host, 'activate')
    const input = { csrf: csrf(form), login, token: code, password: pwd }
    check((await agent(host, 'activate', input)).status === 303, '本人による初回設定')
    const reused = await agent(host, 'activate', input)
    check(reused.status === 401 && !reused.body.includes(code) && !reused.body.includes(pwd)
      && reused.body.includes('href="/?page=login"'), '再利用を拒否し、秘密を表示せずログインへ案内')
    const formLogin = await agent(host, 'login')
    check((await agent(host, 'login', { csrf: csrf(formLogin), login, password: pwd })).status === 303, '個人別ログイン')
  }
  check((await admin(host, 'change-password')).body.includes(warning)
    && !(await anonymous(host, 'login')).body.includes(warning), '管理者にだけ運用上の警告を表示')
  const fresh = await staff(host, 'new')
  check(fresh.status === 200 && !fresh.body.includes(warning), '一般職員には運用設定を表示しない')
  const registration = { name: 'ＡＢＣ はなみずき公園', department_id: '1', key: hidden(fresh.body, 'key'), csrf: csrf(fresh) }
  const unauthenticated = await anonymous(host, 'new', registration)
  check(unauthenticated.status === 401 && unauthenticated.body.includes('開始画面から認証し直す')
    && !unauthenticated.body.includes(registration.name) && !unauthenticated.body.includes('同じ内容で再試行'),
  '未認証で送信元を確認できなければ入力を返さず、再認証を案内')
  check((await staff(host, 'new', { ...registration, csrf: '' })).status === 403, '登録時の CSRF')
  check((await staff(host, 'new', { ...registration, department_id: '2' })).status === 403, '別所管への登録')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-1740 WHERE user_id=2')
  for (const name of ['　 ', '園'.repeat(101), '公\n園']) {
    check((await staff(host, 'new', { ...registration, name })).status === 422, '公園名の検証')
  }
  check(sql('SELECT unixepoch()-last_seen_at < 60 FROM auth_sessions WHERE user_id=2') === '1', '入力失敗も利用者操作として記録')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-10 WHERE user_id=2')
  const seen = () => sql('SELECT last_seen_at FROM auth_sessions WHERE user_id=2')
  const initialSeen = seen()
  const browsing = await app.withLock('IMMEDIATE', () => Promise.all([
    staff(host, 'parks&department_id=1&suggest=1'), staff(second, 'ledger-search&q=abc'),
  ]))
  check(browsing.every(r => r.status === 200) && seen() === initialSeen,
    '同一セッションの別タブから連続照会するときは書込ロックを取らない')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-60 WHERE user_id=2')
  const locked = await app.withLock('IMMEDIATE', () => staff(host, 'parks'))
  check(locked.status === 503, '利用時刻更新のロック超過')
  check((await staff(second, 'parks')).status === 200 && Number(seen()) > Number(initialSeen),
    'ロック解放後の照会で必要な利用時刻を記録')
  // 一時 DB 上の認証行と、同じ利用者の PHP セッションの時刻を一緒に過去へずらす。
  // SQLite が UPDATE 条件を評価する時刻だけ進め、ロック待機中の期限到達を再現する。
  const timing = JSON.parse(app.php('-r', `
    require 'src/bootstrap.php';
    $config = loadConfig();
    $db = connectDb($config);
    $db->beginTransaction();
    $_SESSION['auth'] = newKey();
    $key = hash('sha256', $_SESSION['auth']);
    $now = time();
    $db->prepare('INSERT INTO auth_sessions VALUES (?, 2, ?, ?)')->execute([$key, $now - 2400, $now - 20]);
    currentUser($db, true, true);
    $record = $_SESSION['ledger_activity'];
    $shift = $db->prepare('UPDATE auth_sessions SET started_at = ?, last_seen_at = ? WHERE session_hash = ?');
    $results = [];
    foreach ([[1790, 2400, 0], [1800, 2400, 0], [1790, 2400, 10], [60, 28790, 0], [60, 28800, 0], [60, 28790, 10]]
        as [$idle, $age, $wait]) {
      $offset = $record['at'] - $now + $idle;
      $shift->execute([$now - $age, $now - 20 - $offset, $key]);
      $_SESSION['ledger_activity'] = ['base' => $record['base'] - $offset, 'at' => $record['at'] - $offset];
      $db->createFunction('unixepoch', fn() => $now + $wait, 0);
      try {
        currentUser($db, true, true);
        $results[] = 200;
      } catch (HttpError $error) {
        $results[] = $error->status;
      }
    }
    $db->rollBack();
    echo json_encode($results);
  `))
  check(timing.join() === '200,401,401,200,401,401', '実操作から30分・認証から8時間の直前まで利用でき、到達・待機中の失効を拒否')
  const busy = await app.withLock('IMMEDIATE', () => staff(host, 'new', registration))
  check(busy.status === 503 && hidden(busy.body, 'key') === registration.key && busy.body.includes(registration.name)
    && busy.body.includes('value="1" selected'), '登録時のロック超過でも同じ入力・所管・キーで再試行')
  const exclusive = await app.withLock('EXCLUSIVE', () => staff(host, 'new', { ...registration, back_type: '5', back_show: 'recent' }))
  check(exclusive.status === 503 && exclusive.body.includes(`name="name" value="${registration.name}"`)
    && ['department_id', 'key'].every(k => hidden(exclusive.body, k) === registration[k])
    && hidden(exclusive.body, 'back_type') === '5' && exclusive.body.includes('name="back_show" value="recent"')
    && !exclusive.body.includes('公園課'), '初回読取不能でも同じ内容で再試行でき、所管名は開示しない')
  check(/同じ内容で再試行[\s\S]*<h2>入力控え<\/h2>[\s\S]*入力した公園名/.test(exclusive.body),
    '長い控えの前に再試行を提示')
  check(exclusive.body.includes('href="/?page=parks&amp;department_id=1" target="_blank" rel="noopener"'),
    '再試行の結果が不明な場合は、入力を残したまま登録先の一覧を確認できる')
  const invalid = await staff(host, 'parks&q=' + 'q'.repeat(101))
  check(invalid.status === 422 && !invalid.body.includes('（0件）') && !invalid.body.includes('該当する公園がありません'), '検索失敗を空結果と区別')
  sql(`CREATE TRIGGER audit_error BEFORE INSERT ON audit_events WHEN NEW.action='park.create'
    BEGIN SELECT RAISE(ABORT, 'audit failure'); END`)
  const failed = await staff(host, 'new', registration)
  check(failed.status === 500 && failed.body.includes(registration.name) && !failed.body.includes('audit failure'), '失敗時の入力保持と内部情報保護')
  check(sql('SELECT (SELECT count(*) FROM facilities)+(SELECT count(*) FROM save_receipts)') === '0', '登録と再送結果を一緒に取り消す')
  sql('DROP TRIGGER audit_error')
  const saved = await staff(host, 'new', registration)
  check(saved.status === 303 && saved.location === '/?page=parks&department_id=1&id=1', '新規登録')
  const origin = { back_department: '1', back_id: '1', q: 'ABC', layout: '11-130-utility-work' }
  const fromList = await staff(host, 'new&department_id=1&' + new URLSearchParams(origin))
  const correction = await staff(host, 'new', { ...origin, ...registration, name: '', key: hidden(fromList.body, 'key') })
  check(correction.status === 422 && [fromList, correction].every(r => r.body.includes(
    '/?page=parks&amp;department_id=1&amp;id=1&amp;q=ABC&amp;layout=11-130-utility-work#detail">キャンセル'))
    && correction.body.includes('href="#name"') && correction.body.includes('aria-invalid="true"')
    && correction.body.includes('元の検索条件と選択（台帳ID 1）') && correction.body.includes('公園を登録'),
  '登録失敗時は該当欄と登録対象を示し、破棄時に元の検索語・対象・一覧位置・詳細タブに戻る')
  const replay = await staff(host, 'new', { ...registration, ...origin })
  check(replay.location === '/?page=parks&department_id=1&id=1&q=ABC&layout=11-130-utility',
    '登録完了先には検索語・一覧位置・業務分類を残し、元の詳細タブは持ち越さない')
  check((await staff(second, 'new', registration)).location === saved.location, '応答消失後の再送')
  check((await staff(host, 'new', { ...registration, name: '別の公園' })).status === 409, '異内容の再送')
  check(sql('SELECT count(*) FROM facilities') === '1' && sql("SELECT count(*) FROM audit_events WHERE action='park.create'") === '1', '台帳と監査が各1件')
  const noAccess = await admin(host, 'parks')
  check(!noAccess.body.includes(registration.name) && !noAccess.body.includes('1件'), '管理者単独に候補・件数なし')
  check((await admin(host, 'new', { ...registration, csrf: csrf(noAccess) })).status === 403, '管理者単独の登録')
  check((await admin(host, 'parks&id=1')).status === 404, '管理者単独の詳細')
  const settings = await admin(host, 'domain-settings')
  const role = { action: 'role', domain: 'park', department_id: '1', user_id: '2', role: 'viewer',
    reason: '兼務の終了', end_condition: '異動時', confirm: '1', csrf: csrf(settings), revision: hidden(settings.body, 'revision') }
  const lockedRole = await app.withLock('EXCLUSIVE', () => admin(host, 'domain-settings', role))
  check(lockedRole.status === 503 && lockedRole.body.includes('同じ内容で再試行')
    && Object.entries(role).every(([key, value]) => lockedRole.body.includes(`name="${key}" value="${value}"`))
    && !lockedRole.body.includes('公園課'), '設定読取不能でも職員名や所管名を取得せず変更内容と旧版で再試行')
  check((await anonymous(host, 'parks&id=1')).status === 401, '未認証の詳細')
  await app.stop(host)
  await app.stop(second)
  app.php('bin/console.php', 'migrate')
  host = await app.serve()
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-1810 WHERE user_id=2')
  const again = client()
  const signIn = await again(host, 'login')
  check((await again(host, 'login', { csrf: csrf(signIn), login: 'member', password: staffPassword })).status === 303, '再起動後のログイン')
  check(sql('SELECT count(*) FROM auth_sessions WHERE user_id=2') === '2' && (await staff(host, 'parks')).status === 401,
    '別ログインで未同期の可能性がある行を削除せず、実操作の記録がなければ期限を延長しない')
  const list = await again(host, 'parks&q=' + encodeURIComponent('abc ﾊﾅﾐｽﾞｷ'))
  check(list.body.includes(registration.name) && list.body.includes('id=1'), 'かなと幅を正規化して同じ ID を検索')
  check((await again(host, 'parks&id=1')).body.includes(registration.name), '詳細の原文を保持')
  check(!(await again(host, 'parks&q=%25')).body.includes(registration.name), '部分一致にワイルドカードを使わない')
  sql("INSERT INTO departments (name, effective_from) VALUES ('維持課','2020-04-01')")
  sql('INSERT INTO memberships VALUES (2,2,1)')
  sql("INSERT INTO user_department_roles VALUES (2,2,'park','staff')")
  const otherPark = await again(host, 'new', { ...registration, csrf: csrf(list), department_id: '2', name: '別所管の公園' })
  check(otherPark.status === 303 && (await again(host, otherPark.location.slice('/?page='.length))).body.includes('別所管の公園'), '兼務先への登録後の遷移')
  const otherList = await again(host, 'parks&department_id=2&q=' + encodeURIComponent('公園'))
  check(otherList.body.includes('別所管の公園') && !otherList.body.includes(registration.name)
    && otherList.body.includes('department_id=2&amp;q='), '兼務先を選んで再検索・詳細へ')
  sql('UPDATE memberships SET active=0 WHERE department_id=1')
  const denied = await again(host, 'parks&id=1')
  check(denied.status === 404 && denied.body === (await again(host, 'parks&id=999')).body, '他部署と不存在を同じ応答にする')
  check(!(await again(host, 'parks')).body.includes(registration.name), '他部署の一覧には表示しない')
  const revoked = await again(host, 'new', { ...registration, csrf: csrf(list), name: '<別の公園>' })
  check(revoked.status === 403 && revoked.body.includes('&lt;別の公園&gt;') && !revoked.body.includes('公園課')
    && !revoked.body.includes('name="key"') && !revoked.body.includes('認証し直す')
    && !revoked.body.includes('同じ内容で再試行'), '権限失効後の送信値だけを保持し再認証・再試行は促さない')
  check((await again(host, 'new', { ...registration, csrf: csrf(list) })).status === 403, '権限失効後の再送')
  sql('UPDATE memberships SET active=1 WHERE department_id=1')
  check((await again(host, 'parks&department_id=1&id=1')).status === 404
    && (await again(host, 'parks&department_id=2&id=2')).status === 200, '再所属で旧権限を復活させず、兼務先を維持')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-1800 WHERE user_id=2')
  check((await again(host, 'parks')).status === 401, '無操作期限')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch(), started_at=unixepoch()-28800 WHERE user_id=1')
  check((await admin(host, 'parks')).status === 401, '絶対期限')
  for (let i = 1; i <= 5; i++) {
    const attempt = client()
    const csrfCode = csrf(await attempt(host, 'login'))
    if (i === 5) {
      const aborted = await app.withLock('DEFERRED', () => attempt(host, 'login', { login: 'member', password: password(), csrf: csrfCode }))
      const log = readFileSync(join(app.root, 'logs', 'security.log'), 'utf8')
      check(aborted.status === 503 && !log.includes('login_limit_applied') && sql('SELECT COUNT(*) FROM login_limits') === '0',
        '確定失敗した制限を適用済みと記録しない')
    }
    const r = await attempt(host, 'login', { login: 'member', password: password(), csrf: csrfCode })
    check(r.status === (i === 5 ? 429 : 401), 'セッションをまたぐ連続失敗の制限')
  }
  const blocked = sql('SELECT blocked_until FROM login_limits')
  const retry = { login: 'member', password: staffPassword, csrf: csrf(await again(host, 'login')) }
  check((await again(host, 'login', retry)).status === 429 && sql('SELECT blocked_until FROM login_limits') === blocked, '制限を延長しない')
  sql('UPDATE login_limits SET blocked_until=unixepoch()')
  check((await again(host, 'login', retry)).status === 303, '試行制限の解除')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-10 WHERE user_id=2')
  const beforeLogout = await again(host, 'parks')
  check((await again(host, 'logout', { csrf: csrf(beforeLogout) })).status === 303
    && (await again(host, 'parks')).status === 401, '未同期の閲覧記録があってもログアウトで失効')
  check((await again(host, 'login', { ...retry, csrf: csrf(await again(host, 'login')) })).status === 303,
    'セッション再生成後に再認証できる')
  sql('UPDATE auth_sessions SET last_seen_at=unixepoch()-10 WHERE user_id=2')
  check((await again(host, 'parks')).status === 200, '職員無効化前に台帳を照会')
  sql('UPDATE users SET active=0 WHERE id=2')
  sql('UPDATE users SET active=1 WHERE id=2')
  check((await again(host, 'parks')).status === 401, '再有効化で旧セッションを復活させない')
} finally {
  await app.dispose()
}
console.log(`registration: ${checks} 件検証`)
