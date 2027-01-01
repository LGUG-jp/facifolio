import assert from 'node:assert/strict'
import test from 'node:test'
import { complete, lastStartDelay, outcome, overlap, summarize } from './mixed-metrics.mjs'

const burst = Array.from({ length: 5 }, (_, user) =>
  ({ user, kind: 'sameVersion', start: user, end: 10, result: user ? 'conflict' : 'ok' }))

test('件数不足、未実施、想定外の競合は不合格', () => {
  const groups = summarize(burst)
  assert.ok(complete(groups, { sameVersion: 5 }))
  assert.ok(!complete(groups, { sameVersion: 6 }))
  assert.ok(!complete({}, {}))
  assert.ok(!complete(groups, { sameVersion: 5, distinct: 0 }))
  assert.ok(!complete({ distinct: groups.sameVersion }, { distinct: 5 }))
  assert.ok(!complete(summarize(burst.map(s => ({ ...s, result: 'ok' }))), { sameVersion: 5 }))
})

test('別職員の要求が実際に重なった期間だけを返す', () => {
  assert.equal(overlap(burst).from, 4)
  assert.equal(overlap([...burst, { user: 5, start: 10, end: 12 }]), null)
  assert.equal(overlap([burst[0], burst[0]]), null)
})

test('通信断とロック超過を分母に残し、競合・一般障害と重複させない', () => {
  const responses = [null, { status: 503, error: 'DB_BUSY_RETRYABLE' }, { status: 500 },
    { status: 409, error: 'VERSION_CONFLICT' }, { status: 409, error: 'IDEMPOTENCY_CONFLICT' }]
  const samples = burst.map((s, i) => ({ ...s, result: outcome(responses[i], () => false) }))
  assert.deepEqual(summarize(samples).sameVersion, { count: 5, ok: 0, busy: 1, conflict: 1,
    network: 1, system: 1, unexpected: 1, p50: 8, p95: 10, max: 10 })
})

test('最初の要求が予定どおりでも同じ秒の後続要求の遅れを検出する', () => {
  assert.equal(lastStartDelay([{ start: 2000 }, { start: 3100 }], 2000), 1100)
  assert.equal(lastStartDelay([], 2000), Infinity)
})
