// すべての要求を分母に残す。本文、入力、セッション情報を標本に含めない。
export function outcome(result, accepted) {
  if (!result) return 'network'
  if (result.status === 409 && ['VERSION_CONFLICT', 'DELETED_CONFLICT'].includes(result.error)) return 'conflict'
  if (result.status === 503 && result.error === 'DB_BUSY_RETRYABLE') return 'busy'
  if (result.status >= 500) return 'system'
  return accepted(result) ? 'ok' : 'unexpected'
}

export function summarize(samples) {
  const groups = Object.groupBy(samples, s => s.kind)
  return Object.fromEntries(Object.entries(groups).map(([kind, group]) => {
    const times = group.map(s => s.end - s.start).sort((a, b) => a - b)
    const values = { count: times.length, ok: 0, conflict: 0, busy: 0, network: 0, system: 0, unexpected: 0 }
    for (const sample of group) values[sample.result]++
    const percentile = p => times[Math.ceil(p * times.length) - 1]
    return [kind, { ...values, p50: percentile(.5), p95: percentile(.95), max: times.at(-1) }]
  }))
}

// 同時に発行予定でも、実際の HTTP 区間が重ならなければ対象外。
export function overlap(samples) {
  const from = Math.max(...samples.map(s => s.start))
  const to = Math.min(...samples.map(s => s.end))
  if (samples.length < 2 || from >= to || new Set(samples.map(s => s.user)).size !== samples.length) return null
  return { from, to, kinds: samples.map(s => s.kind) }
}

export function complete(groups, expected) {
  const plan = Object.entries(expected)
  return plan.length > 0 && plan.length === Object.keys(groups).length && plan.every(([name, count]) => {
    const group = groups[name]
    const conflicts = name === 'sameVersion' ? count - 1 : 0
    return count > 0 && group?.count === count && group.ok === count - conflicts && group.conflict === conflicts
  })
}

// プレビューなどに時間がかかって同じ秒に発行するはずの後続要求が遅れた場合も検出する。
export function lastStartDelay(samples, due) {
  return samples.length ? Math.max(...samples.map(s => s.start)) - due : Infinity
}
