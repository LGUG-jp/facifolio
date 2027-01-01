import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { createHash, randomBytes } from 'node:crypto'
import { release } from 'node:os'
import { setTimeout as delay } from 'node:timers/promises'
import { isDeepStrictEqual, parseArgs } from 'node:util'
import { hidden } from './fixture.mjs'
import { mixedFixture } from './mixed-data.mjs'
import { complete, lastStartDelay, outcome, overlap, summarize } from './mixed-metrics.mjs'

const { values: { quick, representative, headroom } } = parseArgs({
  options: { quick: { type: 'boolean' }, representative: { type: 'boolean' }, headroom: { type: 'boolean' } },
})
assert.ok(!(quick && representative), '短縮と代表測定は別に実行してください')
const git = (...args) => execFileSync('git', args, { encoding: 'utf8' }).trim()
const environment = {
  mode: quick ? 'procedure-only' : representative ? 'representative' : 'preliminary',
  command: ['node', 'tests/mixed-load.mjs', ...process.argv.slice(2)].join(' '),
  commit: git('rev-parse', 'HEAD'), dirty: !!git('status', '--porcelain'),
  os: [process.platform, release(), process.arch].join(' '), node: process.version,
}
const page = 'parks&department_id=1'
const key = () => randomBytes(16).toString('hex')
const columns = { 台帳ID: 'id', 出力時の版: 'version', 管理番号: 'management_no', 公園名: 'name', 項目1: 'field_1' }
const mapping = Object.fromEntries(Object.entries(columns).map(([label, name]) =>
  ['column_' + createHash('sha256').update(label).digest('hex'), name]))

function csvInput(actor, version) {
  const lines = Array.from({ length: 50 }, (_, i) => {
    const id = i + 101
    return [id, version, '', '公園' + id, '更新' + version].join(',')
  })
  return { csrf: actor.csrf, department_id: 1, csv: [Object.keys(columns).join(','), ...lines].join('\n'), ...mapping }
}

function reportInput(actor, fields) {
  const input = { csrf: actor.csrf, department_id: 1, scope: 'all', purpose: '架空帳票', action: 'export',
    order_id: 1, heading_id: '台帳ID' }
  for (let i = 1; i <= fields; i++) {
    input['order_field_' + i] = i + 1
    input['heading_field_' + i] = '項目' + i
  }
  return input
}

function inspectionInput(actor, body, targets) {
  const rows = targets.map(id => ({
    target: String(id), revision: body.match(new RegExp('data-target="' + id + '"[^>]*data-revision="([0-9-]+)"'))?.[1],
    result: 'normal', finding: '', action: '', minutes: '', playground: '', source: 'unknown',
  }))
  assert.ok(rows.every(row => row.revision), '点検対象の版が見つかりません')
  return { csrf: actor.csrf, department_id: 1, id: 1, key: hidden(body, 'key'), type: 2, person: 'm1',
    inspected_on: '2026-03-31', rows: JSON.stringify(rows) }
}

const sheet = 'inspections&department_id=1&id=1'
const batch = [1, 2, 3]

// 競合と応答破棄は通常の測定が終わってから注入する。
async function recovery(app) {
  const [first, second] = app.actors
  async function preview(actor, targets) {
    const input = inspectionInput(actor, (await actor.request(sheet)).body, targets)
    const result = await actor.request('inspections', { ...input, action: 'preview' })
    assert.equal(result.status, 200)
    return { ...input, action: 'save' }
  }
  const state = () => JSON.parse(app.sql(`SELECT json_array(
    (SELECT count(*) FROM inspection_batches), (SELECT count(*) FROM inspections),
    (SELECT count(*) FROM audit_events WHERE action='inspection.create'),
    (SELECT count(*) FROM inspections WHERE equipment_id=2))`))
  const stale = await preview(second, batch)
  const data = await preview(first, [2])
  const before = state()
  await first.request('inspections', data) // HTTP 応答を呼び出し側で捨て、DB で確定を確認
  const saved = state()
  assert.deepEqual(saved, before.map(n => n + 1))
  const rejected = await second.request('inspections', stale)
  assert.equal(rejected.status, 409)
  assert.equal(rejected.error, 'VERSION_CONFLICT')
  assert.deepEqual(state(), saved)
  const replay = await first.request('inspections', data)
  assert.equal(replay.status, 200)
  assert.equal(JSON.parse(replay.body).saved, 1)
  assert.deepEqual(state(), saved)
  return { discarded: 1, conflict: 1, replay: 1, inserted: 1 }
}

function integrity(app, changes, inspections, transfers, reports, conflicts, browsers) {
  const read = sql => JSON.parse(app.sql(sql))
  const parks = Array.from({ length: 300 }, (_, i) => [i + 1, '公園' + (i + 1), 1])
  for (const [id, , name, version] of changes) parks[id - 1] = [id, name, version]
  for (const row of parks.slice(100, 150)) row[2] += transfers
  const saved = read(`SELECT json_group_array(json_array(id,name,version))
    FROM (SELECT * FROM facilities ORDER BY id)`)
  const audit = read(`SELECT json_group_array(json_array(target_id,user_id,
    json_extract(details,'$.after.name'),json_extract(details,'$.after.version')))
    FROM audit_events WHERE action='park.update'`)
  const receipts = read(`SELECT json_group_array(json_array(facility_id,created_by))
    FROM save_receipts WHERE operation_type='update'`)
  const recent = read(`SELECT json_group_array(json_array(user_id,department_id,facility_id))
    FROM (SELECT * FROM ledger_preferences WHERE recent_at IS NOT NULL
      ORDER BY user_id, recent_at DESC, facility_id DESC)`)
  const actual = read(`SELECT json_object(
    'conflicts',(SELECT count(*) FROM audit_events WHERE action='park.conflict'),
    'inspections',(SELECT count(*) FROM inspections)-${app.counts.history},
    'batches',(SELECT count(*) FROM inspection_batches)-${app.counts.history},
    'checkedRows',(SELECT count(*) FROM inspections i JOIN inspection_batches b ON b.id=i.batch_id
      WHERE i.batch_id>${app.counts.history} AND i.facility_id=1 AND i.equipment_id IN (1,2,3) AND i.result_code='normal'
        AND i.version=1 AND i.inspected_on='2026-03-31' AND i.created_by=2 AND b.created_by=2),
    'inspectionAudit',(SELECT count(*) FROM audit_events WHERE action='inspection.create'),
    'csvReceipts',(SELECT count(*) FROM park_csv_updates WHERE updated=50 AND created_by=3),
    'csvTotal',(SELECT count(*) FROM park_csv_updates),
    'csvValues',(SELECT count(*) FROM custom_field_values WHERE facility_id BETWEEN 101 AND 150
      AND field_id=1 AND value_raw='更新${transfers}'),
    'csvAudit',(SELECT count(*) FROM audit_events WHERE action='park.csv_update'),
    'fieldAudit',(SELECT count(*) FROM audit_events WHERE action='fields.update'),
    'reports',(SELECT count(*) FROM audit_events WHERE action='park.report_export' AND json_extract(details,'$.count')=300))`)
  return {
    parks: isDeepStrictEqual(saved, parks),
    recent: isDeepStrictEqual(recent, browsers.flatMap(actor => [[actor.id, 1, 21], [actor.id, 1, 22]])),
    audit: isDeepStrictEqual(audit.sort(), changes.slice().sort()),
    receipts: isDeepStrictEqual(receipts.sort(), changes.map(([id, actor]) => [id, actor]).sort()),
    actual, counts: isDeepStrictEqual(actual, { conflicts, inspections: inspections * 3, batches: inspections,
      checkedRows: inspections * 3, inspectionAudit: inspections * 3, csvReceipts: transfers, csvTotal: transfers,
      csvValues: 50, csvAudit: transfers, fieldAudit: transfers * 50, reports }),
  }
}

async function trial(users, mixed) {
  const seconds = quick ? 4 : representative ? 8 : users === 10 ? 300 : 180
  const app = await mixedFixture(users, quick)
  const [reader, inspector, transfer, editor] = app.actors
  const readers = users === 3 ? [reader] : [reader, ...app.actors.slice(4, 3 + users / 2)]
  const browsers = users === 3 ? [reader] : app.actors.slice(3 + users / 2)
  const searches = users === 3 ? 2 : users / 2
  const width = users === 3 ? 0 : users / 2
  const samples = [], changes = [], windows = []
  const start = performance.now()
  const now = () => performance.now() - start
  const ok = r => r.status === 200
  async function measure(kind, actor, url, fields, accepted = ok) {
    const begin = now()
    const response = await actor.request(url, fields).catch(error => {
      if (error.name !== 'TimeoutError' && !(error instanceof TypeError)) throw error
      return null
    })
    const end = now()
    const result = outcome(response, accepted)
    samples.push({ kind, start: begin, end, user: actor.id, result })
    return result === 'ok' ? response : null
  }
  async function edit(kind, actor, id, version) {
    const name = '公園' + id + '改' + version + '号' + actor.id
    const saved = await measure(kind, actor, 'edit', { csrf: actor.csrf, department_id: 1, id,
      key: key(), name, expected_version: version },
    r => r.status === 303 && r.location === '/?page=parks&department_id=1&id=' + id)
    if (saved) changes.push([id, actor.id, name, version + 1])
  }
  try {
    const settings = { php: app.php('-r', 'echo PHP_VERSION;'), sqlite: app.sql('SELECT sqlite_version()'),
      journal: app.sql('PRAGMA journal_mode'), busyTimeoutMs: Number(app.sql('PRAGMA busy_timeout')) }
    const report = reportInput(transfer, app.fields)
    const period = users === 3 && !quick && !representative ? 5 : 1
    let maxDelayMs = 0, imports = 0, singles = 0
    const clock = now()
    for (let t = 0; t < seconds; t++) {
      const due = clock + t * 1000
      await delay(Math.max(0, due - now()))
      const first = samples.length
      // 4 秒ごとに単独の 50 行、全件帳票、50 行ずつの連続 2 回を実行する。
      const kind = ['csv', 'report', 'csvFirst', 'csvSecond'][t % 4]
      let csv
      if (kind !== 'report') {
        const input = csvInput(transfer, ++imports)
        const preview = await measure('csvPreview', transfer, 'park-csv', { ...input, action: 'preview' })
        if (preview) csv = { ...input, action: 'save', key: hidden(preview.body, 'key') }
      }
      let inspection
      const form = await measure('sheet', inspector, sheet)
      if (form) {
        const input = inspectionInput(inspector, form.body, batch)
        const preview = await measure('inspectionPreview', inspector, 'inspections', { ...input, action: 'preview' },
          r => ok(r) && JSON.parse(r.body).checked === batch.length)
        if (preview) inspection = { ...input, action: 'save' }
      }
      const id = [21, 21, 22, 21][t % 4]
      const search = actor => measure('search', actor, page + '&q=' + encodeURIComponent('公園'), undefined,
        r => ok(r) && r.body.includes('公園300'))
      const displayed = new Set()
      const detail = async actor => {
        const response = await measure('detail', actor, page + '&id=' + id, undefined,
          r => ok(r) && r.body.includes('<span>台帳ID ' + id + '</span>'))
        if (response) displayed.add(actor)
      }
      const recent = actor => displayed.has(actor) && measure('recent', actor, 'ledger-preference',
        { csrf: actor.csrf, department_id: 1, domain: 'park', id, action: 'recent' }, r => r.status === 204)
      const save = () => edit('single', editor ?? reader, 20, ++singles)
      const jobs = [
        () => inspection && measure('inspection', inspector, 'inspections', inspection,
          r => ok(r) && JSON.parse(r.body).saved === batch.length),
        () => kind === 'report' ? measure(kind, transfer, 'park-report', report,
          r => ok(r) && r.body.startsWith('台帳ID,') && r.body.split('\r\n').length === 302)
          : csv && measure(kind, transfer, 'park-csv', csv, r => ok(r) && r.body.includes('50件の更新')),
      ]
      // 同じセッションの操作は重ねず、各職員から 1 要求ずつ発行する。
      const after = []
      const lookup = t % 2 === 0 ? recent : detail
      if (lookup === recent) {
        for (const actor of browsers) await detail(actor)
      }
      if (editor) {
        jobs.push(save, ...readers.map(actor => () => search(actor)), ...browsers.map(actor => () => lookup(actor)))
      } else {
        // 3 人時は台帳担当が検索、詳細、保存を兼ねる。
        const operations = [() => lookup(reader), () => search(reader), () => search(reader)]
        if (t % period === 0) operations.push(save)
        jobs.push(...operations.splice(t % operations.length, 1))
        after.push(...operations)
      }
      if (lookup === detail) after.push(...browsers.map(actor => () => recent(actor)))
      const offset = samples.length
      if (mixed) await Promise.all(jobs.map(job => job()))
      else for (const job of jobs) await job()
      const set = samples.slice(offset)
      const window = overlap(set)
      if (set.length === users && window) windows.push(window)
      for (const job of after) await job()
      maxDelayMs = Math.max(maxDelayMs, lastStartDelay(samples.slice(first), due))
    }
    await delay(Math.max(0, clock + seconds * 1000 - now()))
    const elapsedMs = now() - clock
    const bursts = []
    // 同版と別 ID の並列更新は単独・混在の双方で同じように独立して検証する。
    if (width) {
      for (const kind of ['sameVersion', 'distinct']) {
        const offset = samples.length
        await Promise.all(app.actors.slice(-width).map((actor, i) =>
          edit(kind, actor, kind === 'sameVersion' ? 2 : 3 + i, 1)))
        bursts.push(overlap(samples.slice(offset)))
      }
    }
    const groups = summarize(samples)
    const cycles = Math.floor(seconds / 4)
    const expected = { search: searches * seconds, detail: browsers.length * seconds, recent: browsers.length * seconds,
      single: Math.ceil(seconds / period),
      sheet: seconds, inspectionPreview: seconds, inspection: seconds, csvPreview: seconds - cycles,
      csv: cycles, report: cycles, csvFirst: cycles, csvSecond: cycles,
      ...(width ? { sameVersion: width, distinct: width } : {}) }
    const db = integrity(app, changes, seconds, seconds - cycles, cycles, Math.max(0, width - 1), browsers)
    const onSchedule = maxDelayMs < 1000 && elapsedMs < (seconds + 1) * 1000
    const valid = complete(groups, expected) && db.parks && db.recent && db.audit && db.receipts && db.counts && onSchedule
      && windows.length === (mixed ? seconds : 0) && bursts.every(Boolean)
    const performanceTarget = quick || headroom ? null :
      groups.search?.p95 <= (users === 3 ? 500 : 1000) && groups.single?.p95 <= (users === 3 ? 1000 : 3000)
    console.log(JSON.stringify({ ...environment, ...settings, users, mixed, seconds, counts: app.counts,
      expected, groups, maxDelayMs, elapsedMs, onSchedule, overlaps: windows.length,
      examples: windows.slice(0, 4), bursts, db, valid, performanceTarget }))
    if (!valid || performanceTarget === false) process.exitCode = 1
    if (mixed) console.log(JSON.stringify({ users, faultInjection: await recovery(app) }))
  } finally {
    await app.dispose()
  }
}

for (const users of headroom ? [20] : [3, 10]) {
  await trial(users, false)
  await trial(users, true)
}
