import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { createHash, randomUUID } from 'node:crypto'
import { cpSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { editFixture, hidden } from './fixture.mjs'

// node tests/report-lock.mjs を変更前後のルートで実行。計測用コピーだけで時刻を応答ヘッダーに載せる。
// BEGIN が失敗した試行には保持時間を付けない。COMMIT の待ち時間も保持時間に含める。
function instrument() {
  const index = 'public/index.php'
  writeFileSync(index, readFileSync(index, 'utf8').replace('declare(strict_types=1);',
    "declare(strict_types=1); header('X-Test-Start: ' . hrtime(true));"))
  const path = 'src/database.php'
  let code = readFileSync(path, 'utf8')
  function replace(from, to) {
    assert.equal(code.split(from).length, 2, 'トランザクションの計測箇所を確認してください')
    code = code.replace(from, () => to)
  }
  replace("$db->exec('BEGIN IMMEDIATE');", `$start = hrtime(true);
    try {
      $db->exec('BEGIN IMMEDIATE');
      $held = hrtime(true);
    } catch (Throwable $e) {
      if (PHP_SAPI === 'cli-server') header('X-Test-Lock: busy,' . (hrtime(true) - $start) . ',,' . hrtime(true));
      throw $e;
    }`)
  for (const end of ['COMMIT', 'ROLLBACK']) {
    const call = "$db->exec('" + end + "');"
    replace(call, call + `
      $done = hrtime(true);
      if (PHP_SAPI === 'cli-server') header('X-Test-Lock: ${end},' . ($held - $start) . ',' . ($done - $held) . ',' . $done);`)
  }
  writeFileSync(path, code)
}

function summary(values) {
  values.sort((a, b) => a - b)
  const at = p => values.length ? +values[Math.ceil(p * values.length) - 1].toFixed(3) : null
  return { n: values.length, median: at(.5), p95: at(.95), max: at(1) }
}

const runs = 20
const ids = Array.from({ length: 50 }, (_, i) => i + 1)
const mapping = Object.fromEntries(['id', 'version', 'management_no', 'name', 'field_1'].map(key =>
  ['column_' + createHash('sha256').update(key).digest('hex'), key]))
async function trial(kind, mixed) {
  const app = await editFixture(2, 300)
  const [a, b] = app.actors
  const facility = kind === 'facility-report'
  try {
    app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
      BEGIN;
      INSERT INTO template_applications VALUES ('park',3,'2026-01-01','setup',0,'fixture');
      UPDATE park_csv_grants SET allowed=1 WHERE user_id=1;
      INSERT INTO master_items(domain,template_key,category,name) VALUES ('park','park.etype.bench','equipment_type','ベンチ');
      WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<3000)
        INSERT INTO equipments(facility_id,name,type_master_id,quantity,registration_kind,created_by,created_at)
        SELECT (i-1)/10+1,'設備'||i,1,1,'new',1,'2025-01-01' FROM n;
      WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<20)
        INSERT INTO custom_field_definitions(id,template_key,target_entity,label,data_type)
        SELECT i,'test.'||i,'facility','項目'||i,'text' FROM n;
      INSERT INTO custom_field_values(field_id,facility_id,value_state,value_raw)
        SELECT d.id,f.id,'entered','値'||f.id FROM custom_field_definitions d CROSS JOIN facilities f;
      COMMIT;`)
    if (facility) {
      app.php('-r', 'require "src/bootstrap.php"; connectDb(loadConfig())->exec($argv[1]);', '--', `
        BEGIN;
        INSERT INTO template_applications VALUES ('facility',1,'2026-01-01','setup',0,'fixture');
        INSERT INTO user_department_roles VALUES (1,1,'facility','staff');
        INSERT INTO facilities(id,domain,department_id,name,search_name,created_by,created_at)
          SELECT id+300,'facility',1,'施設'||id,'施設'||id,1,'2025-01-01' FROM facilities WHERE domain='park';
        INSERT INTO custom_field_definitions(id,domain,template_key,target_entity,label,data_type)
          SELECT id+20,'facility','facility.'||id,'facility',label,'text' FROM custom_field_definitions WHERE domain='park';
        INSERT INTO custom_field_values(field_id,facility_id,value_state,value_raw)
          SELECT d.id,f.id,'entered','値'||f.id FROM custom_field_definitions d CROSS JOIN facilities f
          WHERE d.domain='facility' AND f.domain='facility';
        COMMIT;`)
    }
    for (const actor of [a, b]) actor.csrf = hidden((await actor.request('edit&department_id=1&id=300')).body, 'csrf')
    const records = []
    async function measure(actor, page, input) {
      const start = performance.now()
      const response = await actor.request(page, input)
      const end = performance.now()
      const entered = Number(response.headers.get('x-test-start'))
      assert.ok(entered > 0)
      const timing = response.headers.get('x-test-lock')
      const busy = response.status === 503 && response.error === 'DB_BUSY_RETRYABLE'
      // 認証・先行読取でのロック超過は BEGIN の待ち時間を持たない。
      if (busy && !timing) {
        const sample = { entered, page, start, end, busy, outcome: 'beforeBegin' }
        records.push(sample)
        return sample
      }
      assert.ok(timing, 'ロックの計測値なし')
      const [outcome, wait, held, done] = timing.split(',')
      assert.ok(busy || (outcome === 'COMMIT' && response.status === (page === 'edit' ? 303 : 200)), page + ' ' + response.status)
      if (!busy && page.endsWith('-report')) {
        const [head, ...rows] = response.body.split('\r\n')
        assert.equal(head, ['ID', ...Array.from({ length: 20 }, (_, i) => '項目' + (i + 1))].join(','))
        assert.equal(rows.pop(), '')
        const expected = new Set(Array.from({ length: 300 }, (_, i) => String(i + (facility ? 301 : 1))))
        for (const row of rows) {
          const id = row.split(',', 1)[0]
          assert.ok(expected.delete(id))
          assert.equal(row, id + (',値' + id).repeat(20))
        }
        assert.equal(expected.size, 0)
      }
      if (!busy && page === 'park-csv') assert.ok(response.body.includes('50件の更新'))
      const sample = { entered, done: Number(done), page, start, end, busy, outcome, wait: wait / 1e6, held: held / 1e6 }
      assert.ok(sample.done >= entered && Number.isFinite(sample.wait) && (outcome === 'busy' || Number.isFinite(sample.held)))
      records.push(sample)
      return sample
    }
    let version = 1, other = 1, overlaps = 0
    for (let i = 0; i < runs; i++) {
      const input = { department_id: '1', csrf: a.csrf }
      if (kind.endsWith('-report')) {
        Object.assign(input, { action: 'export', scope: 'all', purpose: '試験', order_id: '1', heading_id: 'ID' })
        for (let j = 1; j <= 20; j++) {
          input['order_field_' + (facility ? j + 20 : j)] = String(j + 1)
          input['heading_field_' + (facility ? j + 20 : j)] = '項目' + j
        }
      } else if (kind === 'park-csv') {
        const csv = ['id,version,management_no,name,field_1', ...ids.map(id => [id, version, '', '公園' + id, '更新' + i].join(','))].join('\n')
        Object.assign(input, mapping, { csv, action: 'preview' })
        const preview = await a.request('park-csv', input)
        assert.equal(preview.status, 200)
        Object.assign(input, { action: 'save', key: hidden(preview.body, 'key') })
      }
      // 同じ初期データで、別の職員が取込対象外の台帳を保存する。
      const [left, right] = await Promise.all([
        kind !== 'edit' && measure(a, kind, input),
        (mixed || kind === 'edit') && measure(b, 'edit', { department_id: '1', csrf: b.csrf, id: '300',
          expected_version: other, key: randomUUID().replaceAll('-', ''), name: '別件' + i }),
      ])
      if (mixed && left.entered < right.done && right.entered < left.done) overlaps++
      if (left && !left.busy) version++
      if (right && !right.busy) other++
    }
    for (const page of new Set(records.map(r => r.page))) {
      const rows = records.filter(r => r.page === page)
      assert.equal(rows.length, runs)
      console.log(JSON.stringify({ kind, mixed, page, overlaps, busy503: rows.filter(r => r.busy).length,
        beforeBegin503: rows.filter(r => r.outcome === 'beforeBegin').length,
        failedBeginMs: summary(rows.filter(r => r.outcome === 'busy').map(r => r.wait)),
        waitMs: summary(rows.filter(r => ['COMMIT', 'ROLLBACK'].includes(r.outcome)).map(r => r.wait)),
        heldMs: summary(rows.filter(r => ['COMMIT', 'ROLLBACK'].includes(r.outcome)).map(r => r.held)),
        totalMs: summary(rows.map(r => r.end - r.start)) }))
      if (rows.some(r => r.busy)) process.exitCode = 1
    }
    if (mixed && overlaps !== runs) process.exitCode = 1
    if (kind === 'edit') {
      const fields = { department_id: '1', csrf: b.csrf, id: '300', expected_version: other,
        key: randomUUID().replaceAll('-', ''), name: '待機超過' }
      const failure = await app.withLock('EXCLUSIVE', () => measure(b, 'edit', fields))
      assert.equal(failure.outcome, 'beforeBegin')
      console.log(JSON.stringify({ faultInjection: 'beforeBegin', busy503: 1 }))
    }
    const action = facility ? 'facility.report_export' : kind === 'park-report' ? 'park.report_export' : 'park.csv_update'
    if (kind !== 'edit') assert.equal(Number(app.sql("SELECT count(*) FROM audit_events WHERE action='" + action + "'")), version - 1)
    assert.equal(Number(app.sql('SELECT version FROM facilities WHERE id=300')), other)
    if (kind === 'park-csv') assert.equal(app.sql('SELECT count(*) FROM facilities WHERE id<=50 AND version=' + version), '50')
    // 通常の集計と分け、50 行の最終行だけを別職員が先に更新する。
    if (kind === 'park-csv' && mixed && version === runs + 1) {
      const csv = ['id,version,management_no,name,field_1', ...ids.map(id => [id, version, '', '公園' + id, '競合'].join(','))].join('\n')
      const input = { department_id: '1', csrf: a.csrf, csv, ...mapping }
      const preview = await a.request('park-csv', { ...input, action: 'preview' })
      assert.equal(preview.status, 200)
      const edit = await b.request('edit', { department_id: '1', csrf: b.csrf, id: '50',
        expected_version: version, key: randomUUID().replaceAll('-', ''), name: '先行更新' })
      assert.equal(edit.status, 303)
      const rejected = await a.request('park-csv', { ...input, action: 'save', key: hidden(preview.body, 'key') })
      assert.equal(rejected.status, 409)
      assert.equal(rejected.error, 'VERSION_CONFLICT')
      assert.equal(app.sql('SELECT count(*) FROM facilities WHERE id<50 AND version=' + version), '49')
      assert.equal(app.sql("SELECT name FROM facilities WHERE id=50"), '先行更新')
      assert.equal(app.sql("SELECT count(*) FROM custom_field_values WHERE value_raw='競合'"), '0')
      assert.equal(Number(app.sql('SELECT count(*) FROM park_csv_updates')), runs)
      assert.equal(Number(app.sql("SELECT count(*) FROM audit_events WHERE action='fields.update'")), runs * 50)
      console.log(JSON.stringify({ conflictRows: 1, cancelledRows: 50 }))
    }
    console.log(JSON.stringify({ kind, mixed, facilities: facility ? 300 : 0, additionalValues: facility ? 6000 : 0,
      journal: app.sql('PRAGMA journal_mode'), timeoutMs: Number(app.sql('PRAGMA busy_timeout')) }))
  } finally {
    await app.dispose()
  }
}

const cwd = process.cwd()
const dir = mkdtempSync(join(tmpdir(), 'facifolio-lock-'))
try {
  console.log(JSON.stringify({ head: execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim(),
    dirty: !!execFileSync('git', ['status', '--porcelain'], { encoding: 'utf8' }).trim(),
    parks: 300, equipment: 3000, values: 6000, csvRows: 50, users: 2, runs,
    node: process.version, php: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }) }))
  for (const name of ['src', 'public', 'templates', 'migrations', 'bin', 'data-templates']) cpSync(name, join(dir, name), { recursive: true })
  process.chdir(dir)
  instrument()
  await trial('edit', false)
  for (const kind of ['park-report', 'facility-report', 'park-csv']) for (const mixed of [false, true]) await trial(kind, mixed)
} finally {
  process.chdir(cwd)
  rmSync(dir, { recursive: true, force: true })
}
