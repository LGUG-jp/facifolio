import { verifySaveRetry } from './save-retry.mjs'
import { isDeepStrictEqual } from 'node:util'
import { client, editFixture, hidden } from './fixture.mjs'

let checks = 0
function check(value, reason) {
  if (!value) throw Error(reason)
  checks++
}

await verifySaveRetry(check)

const edit = id => `edit&department_id=1&id=${id}`
const detail = id => `parks&department_id=1&id=${id}`
const saved = (r, id) => r.status === 303 && r.location === `/?page=${detail(id)}`
const error = (r, status, code) => r.status === status && r.error === code
const fields = ['csrf', 'key', 'department_id', 'id', 'expected_version']
function form(body, name) {
  return { ...Object.fromEntries(fields.map(k => [k, hidden(body, k)])), name }
}
function inName(body, escaped) {
  return [...body.matchAll(/<input\b[^>]*>/g)].some(([tag]) =>
    tag.includes('name="name"') && tag.includes(`value="${escaped}"`))
}
async function open(actor, id, name) {
  const r = await actor.request(edit(id))
  if (r.status !== 200) throw Error('編集画面を開けません')
  const input = form(r.body, name)
  if (input.id !== String(id) || input.department_id !== '1') throw Error('編集対象が違います')
  return input
}

// ケースごとに対象を分け、失敗時も別接続から台帳・監査・完了記録を一緒に確認する。
const app = await editFixture(2, 7)
const { sql, actors: [a, b] } = app
function state(id, name = `公園${id}`, version = 1) {
  const row = sql(`SELECT json_array(department_id, name, version,
    (SELECT count(*) FROM audit_events WHERE action='park.update' AND target_id=f.id),
    (SELECT count(*) FROM save_receipts WHERE operation_type='update' AND facility_id=f.id))
    FROM facilities f WHERE id=${id}`)
  return row && isDeepStrictEqual(JSON.parse(row), [1, name, version, version - 1, version - 1])
}

try {
  const anonymous = client()
  const input = await open(a, 1, '南の広場')
  check((await anonymous(a.host, edit(1))).status === 401 && (await anonymous(a.host, 'edit', input)).status === 401,
    '未認証の編集画面と直接送信を拒否')
  check((await a.request('edit', { ...input, csrf: '' })).status === 403 && state(1), 'CSRF 不備では更新しない')
  for (const name of ['　 ', '園'.repeat(101), '公\n園']) {
    const r = await a.request('edit', { ...input, name })
    check(error(r, 422, 'VALIDATION_ERROR') && hidden(r.body, 'expected_version') === '1'
      && hidden(r.body, 'id') === '1', '不正な公園名を拒否し、同じ対象・版で修正可能')
  }
  check((await a.request('edit', { ...input, key: '' })).status === 422 && state(1), '操作キー欠落時に保存しない')
  const withoutVersion = { ...input }
  delete withoutVersion.expected_version
  for (const invalid of [withoutVersion, { ...input, expected_version: '0' }]) {
    check(error(await a.request('edit', invalid), 422, 'VALIDATION_ERROR') && state(1),
      '版の欠落・不正値を競合と区別し、現在版を補って保存しない')
  }
  sql("INSERT INTO departments (id, name, effective_from) VALUES (2, '別所管', '2020-04-01')")
  sql(`INSERT INTO facilities (id, domain, department_id, name, search_name, created_by, created_at)
    VALUES (8, 'park', 2, '所管外公園', '所管外公園', ${b.id}, '2020-04-01')`)
  for (const department_id of ['1', '2']) {
    const direct = await a.request(`edit&department_id=${department_id}&id=8`)
    const write = await a.request('edit', { ...input, department_id, id: '8' })
    check([direct, write].every(r => error(r, 404, 'NOT_FOUND') && !r.body.includes('所管外公園'))
      && sql("SELECT count(*) FROM facilities WHERE id=8 AND department_id=2 AND name='所管外公園' AND version=1") === '1',
      '所管外の ID は自部署と実際の所管のどちらを指定しても閲覧・更新不可')
  }
  const wrongScope = await a.request('edit', { ...input, department_id: '2' })
  check(error(wrongScope, 404, 'NOT_FOUND') && !wrongScope.body.includes('公園1') && state(1), '所管の差し替えを拒否')

  // 先着を固定せず、両者が同じ版を取得してから別サーバーに同時送信する。
  const actors = [a, b]
  const drafts = await Promise.all([open(a, 1, '東<広場>'), open(b, 1, '西<広場>')])
  // 競合の記録から再表示までの間に兼務解除が反映される状況を、待ち時間に頼らず作る。
  sql("INSERT INTO departments(id,name,effective_from) VALUES (91,'兼務先','2020-01-01')")
  sql('INSERT INTO memberships VALUES (1,91,1),(2,91,1)')
  sql("INSERT INTO user_department_roles VALUES (1,91,'park','viewer'),(2,91,'park','viewer')")
  sql(`CREATE TRIGGER revoke_secondary_on_conflict AFTER INSERT ON audit_events
    WHEN NEW.action='park.conflict' AND NEW.target_id=1
    BEGIN UPDATE memberships SET active=0 WHERE department_id=91; END`)
  check((await a.request(edit(1))).body.includes('兼務先'), '編集時に利用可能な兼務先を表示')
  const responses = await Promise.all(actors.map((actor, i) => actor.request('edit', drafts[i])))
  const first = responses.findIndex(r => saved(r, 1))
  const last = 1 - first
  check(first >= 0 && error(responses[last], 409, 'VERSION_CONFLICT') && state(1, drafts[first].name, 2),
    '同一版からの保存は一方だけ確定し、他方は版競合')
  const account = responses[last].body.match(/<form id="account-options"[^]*?<\/form>/)?.[0]
  check(account?.includes('公園課') && !account.includes('兼務先'), '競合後の所属に解除済みの兼務先を残さない')
  const audit = JSON.parse(sql("SELECT details FROM audit_events WHERE action='park.update' AND target_id=1"))
  check(isDeepStrictEqual(audit, { department_id: 1, before: { name: '公園1', version: 1 },
    after: { name: drafts[first].name, version: 2 } })
    && sql(`SELECT user_id FROM audit_events WHERE action='park.update' AND target_id=1`) === String(actors[first].id)
    && sql(`SELECT count(*) FROM audit_events WHERE action='park.conflict' AND target_id=1 AND user_id=${actors[last].id}`) === '1',
    '変更前後と保存者、競合した利用者を区別して記録')
  const conflict = responses[last].body
  const escaped = i => drafts[i].name.replace('<広場>', '&lt;広場&gt;')
  const retry = form(conflict, 'ＡＢＣ みどり公園')
  const comparison = conflict.match(/<section class="comparison"[^]*?<\/section>/)?.[0]
  check(inName(conflict, escaped(last)) && conflict.includes(escaped(first)) && drafts.every(d => !conflict.includes(d.name))
    && retry.expected_version === '2' && retry.key !== drafts[last].key
    && comparison?.includes('href="#name"') && comparison.includes('<td>' + escaped(first) + '</td>')
    && comparison.includes('<td>' + escaped(last) + '</td>') && conflict.includes('class="unsaved" role="status">未保存'),
  '競合時に保存済みと入力の名称を対比し、未保存表示・修正リンク・新しい版とキーを提示')
  check(saved(await actors[last].request('edit', retry), 1) && state(1, retry.name, 3), '最新値を確認して再編集できる')
  const list = await a.request('parks&q=' + encodeURIComponent('abc ﾐﾄﾞﾘ'))
  const selected = await b.request(detail(1) + '&q=nomatch')
  check(list.status === 200 && list.body.includes(retry.name) && selected.status === 200 && selected.body.includes(retry.name),
    '訂正後の名前で正規化検索でき、検索結果に含まれなくても同じ ID の詳細を読める')
  check(saved(await actors[first].request('edit', drafts[first]), 1) && state(1, retry.name, 3),
    '先行保存の応答を受け取れず後から再送しても後続の訂正を消さない')

  const duplicate = await open(a, 2, '北の公園')
  const pair = await Promise.all([a.request('edit', duplicate), a.request('edit', duplicate, b.host)])
  check(pair.every(r => saved(r, 2)) && state(2, duplicate.name, 2), '二重送信は同じ詳細へ戻り、台帳・監査・完了記録は一回分')
  for (const change of [{ name: '別名' }, { id: '3' }, { expected_version: '2' }]) {
    check(error(await a.request('edit', { ...duplicate, ...change }), 409, 'IDEMPOTENCY_CONFLICT'),
      '同一キーで名前・対象・版のいずれかを変えた再送を拒否')
  }
  check(state(2, duplicate.name, 2) && state(3), '異内容の再送で元の公園も別の公園も変更しない')
  const east = await open(a, 3, '東の公園')
  const west = await open(b, 4, '西の公園')
  const [left, right] = await Promise.all([a.request('edit', east), b.request('edit', west)])
  check(saved(left, 3) && saved(right, 4) && state(3, east.name, 2) && state(4, west.name, 2),
    '別レコードの同時保存は両方とも確定')

  const locked = await open(a, 5, '川沿いの公園')
  const busy = await app.withLock('IMMEDIATE', async () => {
    check(state(5), '他接続の書込予約中にも確定済みの台帳・監査・完了記録を読める')
    return a.request('edit', locked)
  })
  check(error(busy, 503, 'DB_BUSY_RETRYABLE') && inName(busy.body, locked.name)
    && fields.every(k => hidden(busy.body, k) === locked[k]) && state(5), 'ロック超過時は未確定で同じ入力・版・キーを保持')
  check(saved(await a.request('edit', form(busy.body, locked.name)), 5) && state(5, locked.name, 2), 'ロック解放後に再試行')

  const failed = await open(b, 6, '森の公園')
  sql(`CREATE TRIGGER audit_error BEFORE INSERT ON audit_events WHEN NEW.action='park.update'
    BEGIN SELECT RAISE(ABORT, 'audit failure'); END`)
  const failure = await b.request('edit', failed)
  sql('DROP TRIGGER audit_error')
  check(error(failure, 500, 'INTERNAL_ERROR') && failure.body.includes(failed.name)
    && !/audit failure|SQLSTATE|audit_events/.test(failure.body) && state(6), '監査失敗で全体を取り消し、入力だけを保持し内部情報を伏せる')
  check(saved(await b.request('edit', failed), 6) && state(6, failed.name, 2), '監査復旧後に同一キーで保存可能')

  const current = await open(a, 6, '権限失効後の入力')
  const stale = await open(a, 7, '<訂正案>')
  const latest = await open(b, 7, '非開示の新名称')
  check(saved(await b.request('edit', latest), 7), '失効前に開いた版を別の職員が更新')
  sql(`UPDATE user_department_roles SET role='viewer' WHERE user_id=${a.id} AND department_id=1 AND domain='park'`)
  for (const [status, code] of [[403, 'FORBIDDEN'], [404, 'NOT_FOUND']]) {
    if (status === 404) sql(`UPDATE memberships SET active=0 WHERE department_id=1 AND user_id=${a.id}`)
    const denied = await a.request('edit', stale)
    check(error(denied, status, code) && denied.body.includes('&lt;訂正案&gt;') && !denied.body.includes('<訂正案>')
      && !denied.body.includes(latest.name) && !denied.body.includes('name="key"') && state(7, latest.name, 2),
      `${status} では版競合より権限判定を優先し、入力だけを保持`)
    check(error(await a.request('edit', current), status, code) && state(6, failed.name, 2),
      `版が一致しても権限失効後の変更を拒否（${status}）`)
    const direct = await a.request(edit(7))
    const read = await a.request(detail(7))
    check(error(direct, status, code) && !direct.body.includes(latest.name)
      && read.status === (status === 403 ? 200 : 404) && read.body.includes(latest.name) === (status === 403),
      `編集 URL の直接指定を拒否し、詳細閲覧は現在の権限に従う（${status}）`)
    check(error(await a.request('edit', duplicate), status, code) && state(2, duplicate.name, 2),
      `完了済みの再送でも再認可（${status}）`)
  }
  const expired = await open(b, 7, '期限後の入力')
  sql(`UPDATE auth_sessions SET last_seen_at=unixepoch()-1800 WHERE user_id=${b.id}`)
  const unauthenticated = await b.request('edit', expired)
  const forged = await b.request('edit', { ...expired, csrf: '' })
  check(unauthenticated.status === 401 && !unauthenticated.body.includes(latest.name)
    && unauthenticated.body.includes(expired.name) && !unauthenticated.body.includes('name="key"')
    && !forged.body.includes(expired.name) && state(7, latest.name, 2),
    '期限切れでは正しいCSRFの元の入力だけを表示し、最新値と再送手段を渡さない')
} finally {
  await app.dispose()
}
console.log(`edit: ${checks} 件検証`)
