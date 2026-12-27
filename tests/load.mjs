import { isDeepStrictEqual } from 'node:util'
import { randomBytes } from 'node:crypto'
import { setTimeout as delay } from 'node:timers/promises'
import { editFixture, hidden } from './fixture.mjs'

const quick = process.argv.includes('--quick')
const search = 'parks&department_id=1&q=' + encodeURIComponent('公園')

function timings(samples) {
  samples.sort((a, b) => a - b)
  const percentile = p => samples[Math.ceil(p * samples.length) - 1]
  return { count: samples.length, p50: percentile(.5), p95: percentile(.95), max: samples.at(-1) }
}

function rate(count, total) {
  return { count, total, percent: total ? 100 * count / total : null }
}

async function trial(users) {
  const maximum = users === 10
  const headroom = users === 20
  const seconds = quick ? 1 : maximum ? 300 : 180
  const app = await editFixture(users, 300)
  try {
    const readers = app.actors.slice(0, Math.ceil(users / 2))
    const writers = app.actors.slice(readers.length)
    const burst = writers.length > 1
    const distinct = writers.map((_, i) => i + 3)
    // 認証・CSRF 取得は事前準備。以後は成功応答から次の期待版を追跡する。
    const csrf = await Promise.all(writers.map(async actor =>
      hidden((await actor.request('edit&department_id=1&id=1')).body, 'csrf')))
    const parks = Array.from({ length: 300 }, (_, i) => [i + 1, `公園${i + 1}`, 1])
    const updates = []
    const reads = [], writes = []
    const batches = {}
    let busy = 0, readBusy = 0, system = 0, unexpected = 0, detected = 0
    let maxDelayMs = 0

    async function measure(actor, fields) {
      const start = performance.now()
      const result = await actor.request(fields ? 'edit' : search, fields).catch(error => {
        if (error.name !== 'TimeoutError' && !(error instanceof TypeError)) throw error
        return { status: 0 }
      })
      const elapsed = performance.now() - start
      if (fields) writes.push(elapsed)
      else reads.push(elapsed)
      const { status, error, body, location } = result
      if (status === 503 && error === 'DB_BUSY_RETRYABLE') {
        if (fields) busy++
        else readBusy++
      } else if ([0, 500, 502, 504].includes(status)) system++
      else if (fields && status === 409 && error === 'VERSION_CONFLICT') return 'conflict'
      else if (fields ? status === 303 && location === `/?page=parks&department_id=1&id=${fields.id}`
        : status === 200 && body.includes('公園300')) return 'ok'
      else unexpected++
      return 'failed'
    }

    async function save(kind, ids) {
      const results = await Promise.all(ids.map(async (id, i) => {
        const park = parks[id - 1]
        const name = `公園${id}改${park[2]}号${i}`
        const outcome = await measure(writers[i], {
          id, department_id: 1, csrf: csrf[i], key: randomBytes(16).toString('hex'),
          expected_version: park[2], name,
        })
        if (outcome === 'ok') {
          park[1] = name
          park[2]++
          updates.push([id, writers[i].id, name, park[2]])
        }
        return outcome
      }))
      const ok = results.filter(r => r === 'ok').length
      const conflict = results.filter(r => r === 'conflict').length
      if (kind === 'sameVersion' && ok === 1) detected = conflict
      const batch = batches[kind] ??= { ok: 0, conflict: 0, failed: 0 }
      batch.ok += ok
      batch.conflict += conflict
      batch.failed += ids.length - ok - conflict
    }

    // 毎秒の検索に合わせ、最大・余裕確認では冒頭の2秒に各1回のバーストを追加。
    // 書込群は重ねず、短縮時だけ両バーストを最初の1秒に収める。
    const start = performance.now()
    const until = ms => delay(Math.max(0, start + ms - performance.now()))
    for (let t = 0; t < seconds; t++) {
      maxDelayMs = Math.max(maxDelayMs, performance.now() - start - t * 1000)
      const requests = readers.map(actor => measure(actor))
      if (burst && t < 2) {
        if (t === 0) await save('sameVersion', writers.map(() => 2))
        if (quick) await until(300)
        if (quick || t === 1) await save('distinct', distinct)
        if (maximum) await until(t * 1000 + 600)
      }
      if (!headroom && (maximum || t % 5 === 0)) requests.push(save('single', [1]))
      await Promise.all(requests)
      await until((t + 1) * 1000)
    }
    const elapsedMs = performance.now() - start
    const actual = JSON.parse(app.sql(`SELECT json_group_array(json_array(id,name,version))
      FROM (SELECT * FROM facilities ORDER BY id)`))
    const audit = JSON.parse(app.sql(`SELECT json_group_array(json_array(target_id,user_id,
      json_extract(details,'$.after.name'),json_extract(details,'$.after.version')))
      FROM audit_events WHERE action='park.update'`))
    const receipts = Number(app.sql("SELECT count(*) FROM save_receipts WHERE operation_type='update'"))
    const integrity = isDeepStrictEqual(actual, parks) && receipts === updates.length
      && isDeepStrictEqual(audit.sort(), updates.sort())
    const searchMs = timings(reads), saveMs = timings(writes)
    const total = reads.length + writes.length
    const expected = writers.length - 1
    // 前秒の処理で次の発行枠を逃した場合、頻度不足の測定を合格にしない。
    const onSchedule = maxDelayMs < 1000 && elapsedMs < (seconds + 1) * 1000
    const passed = onSchedule && integrity && !system && !unexpected && detected === expected
      && (!burst || batches.sameVersion.ok === 1 && batches.distinct.ok + busy === writers.length)
      && (headroom || !busy && !readBusy && batches.single.ok === (maximum ? seconds : Math.ceil(seconds / 5))
        && searchMs.p95 <= (maximum ? 1000 : 500) && saveMs.p95 <= (maximum ? 3000 : 1000))
    console.log(JSON.stringify({ mode: quick ? 'quick' : 'preliminary', users, parks: parks.length,
      journal: app.sql('PRAGMA journal_mode'), busyTimeoutMs: Number(app.sql('PRAGMA busy_timeout')),
      seconds, elapsedMs, total, searchMs, saveMs, batches, conflictDetection: rate(detected, expected),
      dbBusy: rate(busy, writes.length), readBusy: rate(readBusy, reads.length), systemFailure: rate(system, total),
      unexpected, maxDelayMs, onSchedule, integrity, passed }))
    if (!passed) process.exitCode = 1
  } finally {
    await app.dispose()
  }
}

if (process.argv.includes('--headroom')) {
  await trial(20)
} else {
  await trial(3)
  await trial(10)
}
